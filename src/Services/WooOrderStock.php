<?php
declare(strict_types=1);

namespace Pase\Services;

use PDO;
use Pase\Queue\Queue;
use Pase\Repository\SettingsRepository;
use Pase\Support\Logger;

/**
 * Sprzedaż w sklepie WooCommerce a stan CRM (products.pase_stock).
 *
 * Sklep sam obniża swój stan, ale CRM jest źródłem stanów: bez odjęcia sprzedaży także tutaj kolejny
 * wypych przywracał w sklepie stan sprzed sprzedaży, a Allegro w ogóle o niej nie wiedziało.
 *
 * Stan zdejmujemy, gdy zdejmuje go sklep (w realizacji, wstrzymane, zrealizowane i statusy własne), raz na
 * zamówienie (tabela woo_order_stock). Anulowane, nieudane i cofnięte do „oczekuje na płatność” oddaje dokładnie
 * to, co zdjęło. „Zwrócone” (refunded) nie oddaje nic: towar przyjmuje się na stan w Zwrotach (OrderReturns::restock).
 *
 * Pomijamy: zamówienia złożone przed uruchomieniem tej funkcji (SINCE_SETTING - ich sprzedaż jest już w stanach
 * wyrównanych ręcznie), produkty bez stanu w CRM (NULL) i sklepy, w których to sklep jest źródłem stanów.
 */
final class WooOrderStock
{
    /** Od kiedy (UTC) zamówienia zdejmują stan; ustawiane raz, przy migracji. */
    public const SINCE_SETTING = 'WOO_ORDER_STOCK_SINCE';

    /** Statusy, przy których zamówienie nie trzyma towaru - zdjęty stan wraca. */
    private const RELEASED = ['pending', 'cancelled', 'failed', 'trash', 'checkout-draft', 'auto-draft'];

    public function __construct(private readonly PDO $pdo, private readonly ?Queue $queue = null) {}

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS woo_order_stock (
            ref VARCHAR(80) NOT NULL PRIMARY KEY,
            state VARCHAR(12) NOT NULL,
            lines_json TEXT NOT NULL,
            order_modified VARCHAR(19) NOT NULL,
            updated_at DATETIME NOT NULL
        )');
        $settings = new SettingsRepository($pdo);
        if ((string) $settings->get(self::SINCE_SETTING, '') === '') {
            $settings->setMany([self::SINCE_SETTING => gmdate('Y-m-d H:i:s')]);
        }
    }

    /**
     * Import albo aktualizacja zamówienia ze sklepu.
     * @return list<int> produkty, których stan w CRM się zmienił (wypych do sklepu i na Allegro już w kolejce)
     */
    public function apply(int $integrationId, int $wooOrderId, array $payload): array
    {
        $status = (string) ($payload['status'] ?? '');
        if ($status === '' || $status === 'refunded' || !$this->crmIsMaster($integrationId)) {
            return [];
        }
        $created = self::date($payload['date_created_gmt'] ?? $payload['date_created'] ?? null);
        $since = (string) (new SettingsRepository($this->pdo))->get(self::SINCE_SETTING, '');
        if ($since === '' || $created === '' || $created < $since) {
            return [];
        }
        $modified = self::date($payload['date_modified_gmt'] ?? null) ?: $created;
        $ref = 'woo:' . $integrationId . ':' . $wooOrderId;
        $release = in_array($status, self::RELEASED, true);

        $changed = $this->atomic(function () use ($ref, $release, $modified, $payload): array {
            $st = $this->pdo->prepare('SELECT state, lines_json, order_modified FROM woo_order_stock WHERE ref = ?' . $this->lock());
            $st->execute([$ref]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($row !== null && $modified < (string) $row['order_modified']) {
                return [];   // spóźnione zadanie ze starszą wersją zamówienia
            }
            $taken = $row !== null && $row['state'] === 'taken';
            if ($release === !$taken) {
                return [];   // nic do zmiany: już zdjęte albo nie ma czego oddać
            }
            // Znacznik najpierw: przy równoległym imporcie INSERT z tym samym kluczem się nie uda i nic nie odejmiemy drugi raz.
            if ($row === null) {
                $this->pdo->prepare("INSERT INTO woo_order_stock (ref, state, lines_json, order_modified, updated_at) VALUES (?, 'taken', '{}', ?, ?)")
                    ->execute([$ref, $modified, gmdate('Y-m-d H:i:s')]);
            }
            $lines = $release ? $this->giveBack(json_decode((string) $row['lines_json'], true) ?: []) : $this->take($payload);
            $this->pdo->prepare('UPDATE woo_order_stock SET state = ?, lines_json = ?, order_modified = ?, updated_at = ? WHERE ref = ?')
                ->execute([$release ? 'returned' : 'taken', json_encode((object) $lines), $modified, gmdate('Y-m-d H:i:s'), $ref]);
            return array_map('intval', array_keys($lines));
        });

        if ($changed !== []) {
            Logger::info("Stan CRM: zamówienie Woo #{$wooOrderId} ({$status}) - " . ($release ? 'oddano ' : 'zdjęto ') . count($changed) . ' poz.');
        }
        foreach ($changed as $pid) {
            try {
                // Klucz losowy: anulowanie i ponowne przyjęcie tego samego zamówienia to osobne wysyłki.
                $this->queue?->enqueue('woo.stock.push', ['product_id' => $pid, 'what' => 'stock'],
                    'woo.stock.push:' . $pid . ':woo:' . $wooOrderId . ':' . bin2hex(random_bytes(4)));
            } catch (\Throwable $e) {
                Logger::warn("Zamówienie Woo #{$wooOrderId}: nie zakolejkowano stanu produktu {$pid}: " . $e->getMessage());
            }
        }
        return $changed;
    }

    /** @return array<int,int> id produktu => ile sztuk faktycznie zdjęto (stan nie schodzi poniżej zera) */
    private function take(array $payload): array
    {
        $want = [];
        foreach ($payload['line_items'] ?? [] as $li) {
            $qty = is_array($li) ? (int) ($li['quantity'] ?? 0) : 0;
            if ($qty > 0 && ($p = OrderItemProducts::match($this->pdo, $li, false)) !== null) {
                $want[$p['id']] = ($want[$p['id']] ?? 0) + $qty;
            }
        }
        ksort($want);   // stała kolejność blokad
        $sel = $this->pdo->prepare('SELECT pase_stock FROM products WHERE id = ?' . $this->lock());
        $upd = $this->pdo->prepare('UPDATE products SET pase_stock = ? WHERE id = ?');
        $lines = [];
        foreach ($want as $pid => $qty) {
            $sel->execute([$pid]);
            $stock = $sel->fetchColumn();
            $sel->closeCursor();
            if ($stock === false || $stock === null) {
                continue;   // stan niepilnowany w CRM
            }
            $lines[$pid] = min($qty, max(0, (int) $stock));
            $upd->execute([max(0, (int) $stock) - $lines[$pid], $pid]);
        }
        return $lines;
    }

    /** @param array<int|string,int> $lines @return array<int|string,int> */
    private function giveBack(array $lines): array
    {
        $upd = $this->pdo->prepare('UPDATE products SET pase_stock = pase_stock + ? WHERE id = ? AND pase_stock IS NOT NULL');
        foreach ($lines as $pid => $qty) {
            $upd->execute([(int) $qty, (int) $pid]);
        }
        return $lines;
    }

    private function crmIsMaster(int $integrationId): bool
    {
        $st = $this->pdo->prepare('SELECT config FROM integration_accounts WHERE id = ?');
        $st->execute([$integrationId]);
        $config = $st->fetchColumn();
        if ($config === false) {
            return false;
        }
        return ((json_decode((string) $config, true) ?: [])['stock_master'] ?? 'pase') === 'pase';
    }

    private function lock(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    private static function date(mixed $raw): string
    {
        return is_string($raw) ? str_replace('T', ' ', substr($raw, 0, 19)) : '';
    }

    private function atomic(callable $fn): array
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $r = $fn();
            $this->pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
