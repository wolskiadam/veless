<?php
declare(strict_types=1);

namespace Pase\Services;

use PDO;
use Pase\Queue\Queue;
use Pase\Repository\IntegrationAccountRepository;
use Pase\Repository\SettingsRepository;
use Pase\Support\Logger;

/**
 * Cykliczna synchronizacja stanów CRM -> sklep WooCommerce (SYNC_STOCK_EVERY): porównuje stany i wysyła TYLKO różnice.
 *
 * Każda zmiana stanu w CRM i tak idzie do sklepu od razu; ten przebieg wyłapuje to, co się rozjechało (np. ręczna zmiana
 * w sklepie). Wcześniej kolejkował wszystkie produkty naraz i przy krótkim interwale kolejka nigdy się nie opróżniała.
 *
 * Obchód katalogu idzie porcjami (co minutę), a nowy zaczyna się najczęściej co MIN_EVERY minut, choćby interwał był krótszy.
 * Różnica musi się utrzymać CONFIRM_AFTER sekund: świeża bywa zamówieniem ze sklepu, które jeszcze nie dotarło do CRM,
 * i jej wysłanie przywróciłoby w sklepie stan sprzed sprzedaży.
 */
final class ShopStockSync
{
    public const MIN_EVERY = 15;
    public const STATE_KEY = 'SYNC_STOCK_ROUND';
    private const CONFIRM_AFTER = 300;
    private const SIMPLE_PER_TICK = 100;   // jedno zapytanie do sklepu
    private const PARENTS_PER_TICK = 10;   // zapytanie na każdy produkt z wariantami
    private const TIME_BUDGET = 20.0;

    /** @param (\Closure(array<string,mixed>): object)|null $client klient sklepu dla konta integracji */
    public function __construct(
        private readonly PDO $pdo,
        private readonly SettingsRepository $settings,
        private readonly Queue $queue,
        private readonly ?\Closure $client = null
    ) {}

    /** Czy trwa obchód albo czekają różnice do potwierdzenia. */
    public function active(): bool
    {
        $s = $this->state();
        return $s['todo'] !== [] || $s['suspects'] !== [];
    }

    /** Zaczyna obchód wszystkich sklepów, dla których CRM jest źródłem stanów (trwającego nie przerywa). */
    public function start(): void
    {
        $s = $this->state();
        if ($s['todo'] !== []) {
            return;
        }
        foreach ($this->accounts() as $id => $_acc) {
            $s['todo'][$id] = 0;
        }
        $this->save($s);
    }

    /** Porcja pracy. @return int ile produktów poszło do kolejki */
    public function tick(int $now): int
    {
        $s = $this->state();
        $accounts = $this->accounts();
        $t0 = microtime(true);
        $sent = 0;

        // 1. Różnice, które miały czas się wyjaśnić: porównaj jeszcze raz i wyślij, jeśli zostały.
        $due = array_slice(array_keys(array_filter($s['suspects'], static fn(int $at): bool => $at + self::CONFIRM_AFTER <= $now)), 0, 50);
        foreach ($accounts as $accId => $acc) {
            $rows = $due === [] ? [] : $this->rows($accId, 'id IN (' . implode(',', array_map('intval', $due)) . ')');
            if ($rows === []) {
                continue;
            }
            [$rows] = $this->portion($rows);
            $diff = $this->differing($acc, $rows);
            foreach ($rows as $r) {
                unset($s['suspects'][(int) $r['id']]);
            }
            foreach ($diff as $pid) {
                // Bez Allegro, jak dotąd: Allegro dostaje stan przy każdej zmianie w CRM (AllegroStockPushHandler).
                $sent += $this->queue->enqueueRecurring('woo.stock.push', ['product_id' => $pid, 'what' => 'stock', 'allegro' => false], "woo.stock.push:stock:{$pid}") ? 1 : 0;
            }
            $this->save($s);
        }
        // Produkt usunięty albo sklep wyłączony w międzyczasie.
        $known = $this->existing($due, array_keys($accounts));
        foreach ($due as $pid) {
            if (!isset($known[$pid])) {
                unset($s['suspects'][$pid]);
            }
        }

        // 2. Kolejna porcja katalogu.
        foreach ($s['todo'] as $accId => $cursor) {
            if (!isset($accounts[$accId])) {
                unset($s['todo'][$accId]);
                continue;
            }
            if (microtime(true) - $t0 > self::TIME_BUDGET) {
                break;
            }
            $rows = $this->rows($accId, 'id > ' . (int) $cursor);
            if ($rows === []) {
                unset($s['todo'][$accId]);
                continue;
            }
            [$part, $last, $end] = $this->portion($rows);
            foreach ($this->differing($accounts[$accId], $part) as $pid) {
                $s['suspects'][$pid] ??= $now;
            }
            if ($end) {
                unset($s['todo'][$accId]);
            } else {
                $s['todo'][$accId] = $last;
            }
            break;   // jeden sklep na przebieg
        }
        $this->save($s);
        return $sent;
    }

    /**
     * Najwyżej SIMPLE_PER_TICK produktów prostych i PARENTS_PER_TICK rodziców wariantów z początku listy.
     * @return array{0:list<array<string,mixed>>,1:int,2:bool} porcja, ostatnie id, czy to koniec listy
     */
    private function portion(array $rows): array
    {
        $part = [];
        $parents = [];
        $simple = 0;
        foreach ($rows as $r) {
            $variant = (int) ($r['woo_variation_id'] ?? 0) > 0;
            $new = $variant && !isset($parents[(int) $r['woo_product_id']]);
            if (($new && count($parents) >= self::PARENTS_PER_TICK) || (!$variant && $simple >= self::SIMPLE_PER_TICK)) {
                return [$part, (int) end($part)['id'], false];
            }
            if ($variant) {
                $parents[(int) $r['woo_product_id']] = true;
            } else {
                $simple++;
            }
            $part[] = $r;
        }
        return [$part, $part === [] ? 0 : (int) end($part)['id'], true];
    }

    /** @return list<int> produkty, które mają w sklepie inny stan niż w CRM */
    private function differing(array $acc, array $rows): array
    {
        $client = $this->client !== null ? ($this->client)($acc)
            : \Pase\Plugin\PluginRegistry::forAccount($acc['type'], $acc['config'] ?? [])->client();
        $simple = [];
        $parents = [];
        foreach ($rows as $r) {
            if ((int) ($r['woo_variation_id'] ?? 0) > 0) {
                $parents[(int) $r['woo_product_id']] = true;
            } else {
                $simple[(int) $r['woo_product_id']] = true;
            }
        }
        $remote = [];
        $read = static function (array $p) : ?int {   // null = sklep nie pilnuje stanu tego produktu
            return ($p['manage_stock'] ?? false) === true && isset($p['stock_quantity']) ? (int) $p['stock_quantity'] : null;
        };
        foreach (array_chunk(array_keys($simple), 100) as $ids) {
            foreach ($client->fetchProductsByIds($ids) as $p) {
                $remote[(int) $p['id'] . ':0'] = $read($p);
            }
        }
        foreach (array_keys($parents) as $pid) {
            for ($page = 1; $page <= 3; $page++) {
                try {
                    $list = $client->fetchVariations($pid, $page, 100)['variations'] ?? [];
                } catch (\RuntimeException $e) {
                    if (!str_contains($e->getMessage(), 'HTTP 404')) {
                        throw $e;
                    }
                    break;   // produkt usunięty w sklepie - nie może zatrzymać obchodu na zawsze
                }
                foreach ($list as $v) {
                    $remote[$pid . ':' . (int) $v['id']] = $read($v);
                }
                if (count($list) < 100) {
                    break;
                }
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $there = $remote[(int) $r['woo_product_id'] . ':' . (int) ($r['woo_variation_id'] ?? 0)] ?? null;
            // Ujemny stan w sklepie (zamówienia oczekujące) przy zerze w CRM to nie różnica.
            if ($there !== null && max(0, $there) !== max(0, (int) $r['pase_stock'])) {
                $out[] = (int) $r['id'];
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $accId, string $where): array
    {
        $st = $this->pdo->prepare("SELECT id, pase_stock, woo_product_id, woo_variation_id FROM products
            WHERE source_integration_id = ? AND woo_product_id > 0 AND pase_stock IS NOT NULL AND {$where} ORDER BY id LIMIT 1000");
        $st->execute([$accId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int,true> produkty z listy, które nadal da się porównać */
    private function existing(array $ids, array $accIds): array
    {
        if ($ids === [] || $accIds === []) {
            return [];
        }
        $in = static fn(array $a): string => implode(',', array_map('intval', $a));
        $rows = $this->pdo->query('SELECT id FROM products WHERE woo_product_id > 0 AND pase_stock IS NOT NULL
            AND id IN (' . $in($ids) . ') AND source_integration_id IN (' . $in($accIds) . ')')->fetchAll(PDO::FETCH_COLUMN);
        return array_fill_keys(array_map('intval', $rows), true);
    }

    /** @return array<int,array<string,mixed>> aktywne sklepy, dla których CRM jest źródłem stanów */
    private function accounts(): array
    {
        $out = [];
        foreach ((new IntegrationAccountRepository($this->pdo))->activeByType('woocommerce') as $a) {
            if (($a['config']['stock_master'] ?? 'pase') === 'pase') {
                $out[(int) $a['id']] = $a;
            }
        }
        return $out;
    }

    /** @return array{todo:array<int,int>,suspects:array<int,int>} */
    private function state(): array
    {
        $s = json_decode((string) ($this->settings->get(self::STATE_KEY, '') ?? ''), true);
        return ['todo' => array_map('intval', (array) ($s['todo'] ?? [])), 'suspects' => array_map('intval', (array) ($s['suspects'] ?? []))];
    }

    private function save(array $s): void
    {
        $this->settings->setMany([self::STATE_KEY => (string) json_encode(['todo' => (object) $s['todo'], 'suspects' => (object) $s['suspects']])]);
    }
}
