<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Sprzedaż w sklepie Woo zdejmuje stan CRM (raz), anulowanie oddaje - SQLite, bez sieci.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pase\\')) { require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php'; }
});
use Pase\Services\WooOrderStock;

$checks = 0;
function check(bool $ok, string $label): void { global $checks; if (!$ok) { throw new RuntimeException('FAIL: ' . $label); } ++$checks; echo "OK: $label\n"; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings (setting_key VARCHAR(64) PRIMARY KEY, setting_value TEXT NULL)');
$pdo->exec('CREATE TABLE integration_accounts (id INTEGER PRIMARY KEY, type TEXT, config TEXT)');
$pdo->exec("INSERT INTO integration_accounts VALUES (7,'woocommerce','{\"stock_master\":\"pase\"}'),(8,'woocommerce','{\"stock_master\":\"shop\"}'),(9,'woocommerce','{}')");
$pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT, pase_stock INT NULL, woo_product_id INT NULL, woo_variation_id INT NULL)');
$pdo->exec("INSERT INTO products VALUES (1,'A',10,100,NULL),(2,'B',5,200,201),(3,'C',NULL,300,NULL),(4,'D',1,400,NULL)");
$pdo->exec("INSERT INTO settings VALUES ('WOO_ORDER_STOCK_SINCE','2026-12-25 12:00:00')");
WooOrderStock::migrate($pdo);
WooOrderStock::migrate($pdo);
check($pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'WOO_ORDER_STOCK_SINCE'")->fetchColumn() === '2026-12-25 12:00:00', 'start date is set once and kept');

$stock = static fn(int $id): ?int => ($v = $pdo->query("SELECT pase_stock FROM products WHERE id = {$id}")->fetchColumn()) === null ? null : (int) $v;
$svc = new WooOrderStock($pdo);
$o = static fn(string $status, string $mod = '10', array $items = [['sku' => 'A', 'quantity' => 2]], string $created = '2026-12-26T10:00:00'): array =>
    ['status' => $status, 'date_created_gmt' => $created, 'date_modified_gmt' => "2026-12-26T{$mod}:00:00", 'line_items' => $items];

check($svc->apply(7, 1, $o('processing')) === [1] && $stock(1) === 8, 'shop sale lowers CRM stock');
check($svc->apply(7, 1, $o('completed', '11')) === [] && $stock(1) === 8, 'later status of the same order does not subtract again');
check($svc->apply(7, 1, $o('refunded', '12')) === [] && $stock(1) === 8, 'refund returns nothing (goods come back through Returns)');
check($svc->apply(7, 1, $o('cancelled', '13')) === [1] && $stock(1) === 10, 'cancelled order gives the units back');
check($svc->apply(7, 1, $o('cancelled', '13')) === [] && $stock(1) === 10, 'second cancel changes nothing');
check($svc->apply(7, 1, $o('processing', '10')) === [] && $stock(1) === 10, 'late job with an older version of the order is ignored');
check($svc->apply(7, 1, $o('processing', '14')) === [1] && $stock(1) === 8, 'reopened order subtracts again, as the shop does');
check($svc->apply(9, 1, $o('on-hold')) === [1] && $stock(1) === 6, 'same number in another shop is another order; missing stock_master means CRM');

check($svc->apply(7, 2, $o('pending')) === [] && $stock(1) === 6, 'unpaid (pending) order takes nothing yet');
check($svc->apply(7, 2, $o('processing', '11')) === [1] && $stock(1) === 4, 'once paid it does');
check($svc->apply(7, 3, $o('processing', '10', [['sku' => 'A', 'quantity' => 1]], '2026-12-25T11:59:59')) === [] && $stock(1) === 4, 'order placed before the start date is skipped');
check($svc->apply(8, 4, $o('processing')) === [] && $stock(1) === 4, 'shop is the stock source: CRM stock untouched');
check($svc->apply(99, 4, $o('processing')) === [] && $stock(1) === 4, 'unknown shop: CRM stock untouched');

$items = [['sku' => '', 'product_id' => 200, 'variation_id' => 201, 'quantity' => 1], ['sku' => 'B', 'quantity' => 2], ['sku' => 'C', 'quantity' => 1], ['sku' => 'NOPE', 'quantity' => 1]];
check($svc->apply(7, 5, $o('processing', '10', $items)) === [2] && $stock(2) === 2 && $stock(3) === null, 'variant matched by shop id, lines summed; product without stock and unknown SKU skipped');
$svc->apply(7, 6, $o('processing', '10', [['sku' => 'D', 'quantity' => 3]]));
check($stock(4) === 0, 'stock does not go below zero');
$svc->apply(7, 6, $o('cancelled', '11'));
check($stock(4) === 1, 'cancel returns only what was really taken');

echo "\nwoo_order_stock: {$checks} checks passed\n";
