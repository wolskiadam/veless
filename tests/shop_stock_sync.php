<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Cykliczna synchronizacja stanów CRM -> sklep wysyła tylko różnice, porcjami i po potwierdzeniu - SQLite, udawany sklep.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pase\\')) { require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php'; }
});
use Pase\Queue\Queue;
use Pase\Repository\SettingsRepository;
use Pase\Services\Scheduler;
use Pase\Services\ShopStockSync;

$checks = 0;
function check(bool $ok, string $label): void { global $checks; if (!$ok) { throw new RuntimeException('FAIL: ' . $label); } ++$checks; echo "OK: $label\n"; }

// Repozytoria piszą składnią MySQL.
$pdo = new class('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public function prepare(string $q, array $o = []): PDOStatement|false
    {
        $q = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $q);
        return parent::prepare(preg_replace('/ON DUPLICATE KEY UPDATE.*$/s', 'ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value', $q), $o);
    }
};
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn(): string => gmdate('Y-m-d H:i:s'));
$pdo->exec('CREATE TABLE settings (setting_key VARCHAR(64) PRIMARY KEY, setting_value TEXT NULL)');
$pdo->exec('CREATE TABLE integration_accounts (id INTEGER PRIMARY KEY, type TEXT, name TEXT, is_active INT, config TEXT, webhook_secret TEXT)');
$pdo->exec("INSERT INTO integration_accounts VALUES (1,'woocommerce','A',1,'{}',NULL),(2,'woocommerce','B',1,'{\"stock_master\":\"shop\"}',NULL)");
$pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT, pase_stock INT NULL, source_integration_id INT, woo_product_id INT NULL, woo_variation_id INT NULL)');
$pdo->exec('CREATE TABLE job_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, job_type TEXT, payload TEXT, dedup_key TEXT UNIQUE, status TEXT, max_attempts INT, available_at TEXT)');

$shop = new class {
    public array $stock = [];      // "produkt:wariant" => stan (null = sklep nie pilnuje)
    public int $calls = 0;
    public bool $down = false;
    public int $gone = 5003;       // produkt usunięty w sklepie
    private function item(int $id, ?int $s): array { return ['id' => $id, 'manage_stock' => $s !== null, 'stock_quantity' => $s]; }
    public function fetchProductsByIds(array $ids): array
    {
        $this->calls++;
        if ($this->down) { throw new RuntimeException('HTTP 503'); }
        $out = [];
        foreach ($ids as $id) { if (array_key_exists("$id:0", $this->stock)) { $out[] = $this->item($id, $this->stock["$id:0"]); } }
        return $out;
    }
    public function fetchVariations(int $pid, int $page, int $per): array
    {
        $this->calls++;
        if ($pid === $this->gone) { throw new RuntimeException('WooCommerce zwróciło HTTP 404 przy pobieraniu wariantów.'); }
        $out = [];
        foreach ($this->stock as $k => $s) { [$p, $v] = array_map('intval', explode(':', $k)); if ($p === $pid && $v > 0) { $out[] = $this->item($v, $s); } }
        return ['variations' => $out];
    }
};
// 250 prostych i 25 rodziców po 2 warianty; wszystko zgodne po 10 szt.
$ins = $pdo->prepare('INSERT INTO products VALUES (?,?,?,?,?,?)');
for ($i = 1; $i <= 250; $i++) { $ins->execute([$i, "S$i", 10, 1, 1000 + $i, null]); $shop->stock[(1000 + $i) . ':0'] = 10; }
for ($i = 1; $i <= 50; $i++) { $p = 5000 + intdiv($i - 1, 2); $ins->execute([300 + $i, "V$i", 10, 1, $p, 9000 + $i]); $shop->stock["$p:" . (9000 + $i)] = 10; }
$ins->execute([900, 'OBCY', 10, 2, 7000, null]);
$shop->stock['7000:0'] = 1;       // sklep jest źródłem stanów - nie ruszamy
$shop->stock['1003:0'] = 7;       // trwała różnica
$shop->stock['1004:0'] = 9;       // świeża sprzedaż, zamówienie zaraz dotrze do CRM
$shop->stock['1005:0'] = null;    // sklep nie pilnuje stanu
$shop->stock['5024:9050'] = 2;    // różnica w ostatnim wariancie

$settings = new SettingsRepository($pdo);
$queue = new Queue($pdo);
$sync = new ShopStockSync($pdo, $settings, $queue, static fn(array $a): object => $shop);
$jobs = static fn(): array => array_map(static fn(string $j): int => json_decode($j, true)['product_id'], $pdo->query("SELECT payload FROM job_queue WHERE status = 'pending' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

check(!$sync->active(), 'nothing to do before a round starts');
$sync->start();
$t = 1000000;
$sync->tick($t);
check($shop->calls <= 11 && $jobs() === [], 'one step makes a few requests and queues nothing yet');
$max = 0;
for ($m = 1; $m <= 4; $m++) { $c = $shop->calls; $sync->tick($t + 60 * $m); $max = max($max, $shop->calls - $c); }
check($max <= 11 && $jobs() === [], 'whole catalogue walked in portions; fresh differences only noted');
$pdo->exec('UPDATE products SET pase_stock = 9 WHERE id = 4');   // zamówienie ze sklepu dotarło
$sync->tick($t + 301);
check($jobs() === [3], 'confirmed difference is sent; sale that reached the CRM meanwhile is not overwritten');
for ($m = 6; $m <= 12; $m++) { $sync->tick($t + 60 * $m); }
check($jobs() === [3, 350] && !$sync->active(), 'variation difference sent too, unmanaged and shop-master products skipped, round ends');
check(json_decode((string) $pdo->query('SELECT payload FROM job_queue LIMIT 1')->fetchColumn(), true) === ['product_id' => 3, 'what' => 'stock', 'allegro' => false], 'only the stock, without Allegro');

// Sklep nie odpowiada: nic nie ginie, następna próba bierze tę samą porcję.
$sync->start();
$before = $settings->get(ShopStockSync::STATE_KEY);
$shop->down = true;
$err = null;
try { $sync->tick($t + 9000); } catch (RuntimeException $e) { $err = $e->getMessage(); }
check($err === 'HTTP 503' && $settings->get(ShopStockSync::STATE_KEY) === $before, 'shop down: the step is repeated later');
$shop->down = false;

// Produkt skasowany między wykryciem a potwierdzeniem nie blokuje obchodu.
$settings->setMany([ShopStockSync::STATE_KEY => json_encode(['todo' => new stdClass(), 'suspects' => ['77777' => $t]])]);
$sync->tick($t + 9000);
check(!$sync->active(), 'deleted product is dropped from the list');

// Interwał 1 min: nowy obchód i tak najczęściej co 15 minut.
$pdo->exec('UPDATE integration_accounts SET is_active = 0');
$run = static function (int $ago) use ($pdo, $settings, $queue): bool {
    $at = (string) (time() - $ago);
    $settings->setMany(['SYNC_STOCK_EVERY' => '1', 'SYNC_STOCK_AT' => $at, 'SYNC_ORDERS_EVERY' => '0', 'SYNC_TRACKING_EVERY' => '0']);
    (new Scheduler($pdo, $settings, $queue, []))->run();
    return $settings->get('SYNC_STOCK_AT') !== $at;
};
check(!$run(600) && $run(901), 'one-minute interval starts a new round at most every 15 minutes');

echo "\nshop_stock_sync: {$checks} checks passed\n";
