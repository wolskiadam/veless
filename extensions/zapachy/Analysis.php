<?php
declare(strict_types=1);

namespace PaseExt\Zapachy;

use Pase\Services\OrderMerge;
use Pase\Support\AllegroOrderMapper;

/**
 * Analiza olejków: stan każdego zapachu (Produkcja albo własne pole) zestawiony ze sprzedażą świec z tym zapachem.
 *
 * Sprzedaż: pozycje zamówień z ostatnich N dni (bez koszyka, anulowanych i zwróconych), zapach pozycji tak jak przy
 * pakowaniu (Store::resolve: przypisany do produktu → wariant → receptura → nazwa; „tylko przypisane” wyłącza zgadywanie).
 * Zużycie olejku na dzień:
 *  - ze sprzedaży: sprzedane sztuki × gramy olejku na sztukę z receptury wyrobu Produkcji o tym SKU (gdy tylko część
 *    sprzedanych SKU ma recepturę, średnia z nich liczy się dla wszystkich),
 *  - inaczej z partii: olejek zdjęty w partiach Produkcji w tym okresie.
 * „Wystarczy na” = stan / zużycie na dzień.
 */
final class Analysis
{
    public const PERIODS = [30, 60, 90, 180, 365];

    public function __construct(private readonly Store $s, private readonly bool $guess = true) {}

    /**
     * @return list<array{f:array<string,mixed>,stock:?float,min:?float,sold:int,per_day:?float,source:string,days_left:?float,level:string}>
     */
    public function rows(int $days): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 30;
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $mats = $this->s->productionScents();
        $recipe = $this->recipeGrams();
        $sold = [];      // fid => sztuki
        $known = [];     // fid => [sztuki z recepturą, gramy]
        foreach ($this->orderLines($since) as $it) {
            $qty = (int) ($it['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $sku = (string) ($it['sku'] ?? '');
            foreach ($this->fragsOf($it) as $f) {
                $fid = (string) $f['id'];
                $sold[$fid] = ($sold[$fid] ?? 0) + $qty;
                $g = $recipe[mb_strtolower(trim($sku))][(string) $f['material_id']] ?? null;
                if ($g !== null && $g > 0) {
                    $known[$fid][0] = ($known[$fid][0] ?? 0) + $qty;
                    $known[$fid][1] = ($known[$fid][1] ?? 0) + $qty * $g;
                }
            }
        }
        $batch = $this->batchUse($since);

        $out = [];
        foreach ($this->s->allFragrances() as $f) {
            $fid = (string) $f['id'];
            $m = $mats[(string) $f['material_id']] ?? null;
            $stock = $this->s->oilStock($f, $mats);
            $n = $sold[$fid] ?? 0;
            $perDay = null;
            $source = '';
            if (isset($known[$fid]) && $known[$fid][0] > 0) {
                $perDay = $known[$fid][1] / $known[$fid][0] * $n / $days;
                $source = 'sprzedaż × receptura (' . Ui::n($known[$fid][1] / $known[$fid][0]) . ' g/szt.)';
            } elseif (($batch[(string) $f['material_id']] ?? 0) > 0) {
                $perDay = $batch[(string) $f['material_id']] / $days;
                $source = 'partie w Produkcji';
            }
            $daysLeft = $stock !== null && $perDay !== null && $perDay > 0 ? max(0.0, $stock / $perDay) : null;
            $min = $m['min_stock'] ?? null;
            $level = match (true) {
                $stock === null => 'unknown',
                $stock <= 0 => 'empty',
                ($daysLeft !== null && $daysLeft < 14) || ($min !== null && $stock <= $min) => 'low',
                $daysLeft !== null && $daysLeft < 30 => 'soon',
                default => 'ok',
            };
            $out[] = ['f' => $f, 'stock' => $stock, 'min' => $min, 'sold' => $n, 'per_day' => $perDay, 'source' => $source,
                'days_left' => $daysLeft, 'level' => $level];
        }
        $rank = ['empty' => 0, 'low' => 1, 'soon' => 2, 'ok' => 3, 'unknown' => 4];
        usort($out, static fn(array $a, array $b): int => [$rank[$a['level']], $a['days_left'] ?? INF, -$a['sold']]
            <=> [$rank[$b['level']], $b['days_left'] ?? INF, -$b['sold']]);
        return $out;
    }

    /** @var array<string,list<array<string,mixed>>> */
    private array $memo = [];

    /** Zapachy pozycji zamówienia (jak przy pakowaniu). @return list<array<string,mixed>> */
    private function fragsOf(array $it): array
    {
        $sku = (string) ($it['sku'] ?? '');
        $attrs = Pages::lineAttrs($it);
        $key = $sku . "\x1f" . json_encode($attrs) . "\x1f" . ($it['name'] ?? '') . "\x1f" . (int) ($it['product_id'] ?? 0);
        // Ta sama pozycja powtarza się w wielu zamówieniach - zapach liczymy raz (rok sprzedaży = tysiące pozycji).
        if (!isset($this->memo[$key])) {
            $frags = $this->s->resolve($sku, $attrs, (string) ($it['name'] ?? ''), (int) ($it['product_id'] ?? 0) ?: null);
            $this->memo[$key] = $this->guess ? $frags : array_values(array_filter($frags, static fn(array $f) => $f['how'] === 'product'));
        }
        return $this->memo[$key];
    }

    /**
     * Sprzedaż po miesiącach (sezonowość): ostatnie $months miesięcy łącznie z bieżącym.
     * @return array{months:list<string>,rows:list<array{f:array<string,mixed>,by:array<string,int>,total:int}>}
     */
    public function monthly(int $months = 12): array
    {
        $months = max(1, min(24, $months));
        $first = new \DateTimeImmutable(gmdate('Y-m-01'));
        $first = $first->modify('-' . ($months - 1) . ' months');
        $list = [];
        for ($i = 0; $i < $months; $i++) {
            $list[] = $first->modify('+' . $i . ' months')->format('Y-m');
        }
        $by = [];
        foreach ($this->orderLines($first->format('Y-m-d 00:00:00')) as $it) {
            $qty = (int) ($it['quantity'] ?? 0);
            $mo = (string) ($it['_month'] ?? '');
            if ($qty <= 0 || !in_array($mo, $list, true)) {
                continue;
            }
            foreach ($this->fragsOf($it) as $f) {
                $by[(string) $f['id']][$mo] = ($by[(string) $f['id']][$mo] ?? 0) + $qty;
            }
        }
        $rows = [];
        foreach ($this->s->allFragrances() as $f) {
            $b = $by[(string) $f['id']] ?? [];
            $rows[] = ['f' => $f, 'by' => $b, 'total' => array_sum($b)];
        }
        usort($rows, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);
        return ['months' => $list, 'rows' => $rows];
    }

    /** Pozycje zamówień od $since (bez koszyka, anulowanych i zwróconych). @return list<array<string,mixed>> */
    private function orderLines(string $since): array
    {
        try {
            $rows = $this->s->all("SELECT payload, local_items, date_created FROM woo_orders WHERE date_created >= ? AND lifecycle <> 'trashed'
                AND (pase_status IS NULL OR pase_status NOT IN ('cancelled', 'refunded'))", [$since]);
        } catch (\PDOException) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            if (($r['local_items'] ?? null) === null || $r['local_items'] === '') {
                $p = json_decode((string) $r['payload'], true);
                if (is_array($p) && isset($p['lineItems']) && !isset($p['line_items'])) {
                    $r['payload'] = json_encode(AllegroOrderMapper::withWooFields($p));
                }
            }
            foreach (OrderMerge::items($r) as $it) {
                $out[] = $it + ['_month' => substr((string) $r['date_created'], 0, 7)];
            }
        }
        return $out;
    }

    /** Gramy olejku na sztukę z receptur Produkcji: sku (małe litery) => material_id => g. @return array<string,array<string,float>> */
    private function recipeGrams(): array
    {
        if (!$this->s->hasProduction()) {
            return [];
        }
        $out = [];
        try {
            foreach ($this->s->all("SELECT w.sku, r.material_id, r.qty FROM ext_prod_products w JOIN ext_prod_recipe r ON r.product_id = w.id
                JOIN ext_prod_materials m ON m.id = r.material_id WHERE w.archived = 0 AND m.category = 'zapach' AND w.sku <> ''") as $r) {
                $out[mb_strtolower(trim((string) $r['sku']))][(string) $r['material_id']] = (float) $r['qty'];
            }
        } catch (\PDOException) {
            return [];
        }
        return $out;
    }

    /** Olejek zdjęty w partiach od $since: material_id => g. @return array<string,float> */
    private function batchUse(string $since): array
    {
        if (!$this->s->hasProduction()) {
            return [];
        }
        $out = [];
        try {
            foreach ($this->s->all("SELECT material_id, SUM(qty) AS q FROM ext_prod_moves WHERE kind = 'partia' AND created_at >= ? GROUP BY material_id", [$since]) as $r) {
                $out[(string) $r['material_id']] = -(float) $r['q'];
            }
        } catch (\PDOException) {
            return [];
        }
        return $out;
    }
}
