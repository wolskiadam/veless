<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Zamówienie ze sklepu -> stan CRM i kolejka wypychu; cykliczna wysyłka stanów powtarza się po wykonaniu (prawdziwy MySQL).
// Jak local_mode_mysql.php: tylko loopback, losowa nowa baza, bez .env aplikacji.
if (getenv('CRM_TEST_MYSQL') !== '1') {
    fwrite(STDERR, "NOT RUN: set CRM_TEST_MYSQL=1 and dedicated local test MySQL credentials.\n");
    exit(2);
}
if (!defined('PASE_ROOT')) { define('PASE_ROOT', dirname(__DIR__)); } // słowniki lang/ dla komunikatów
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pase\\')) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php';
    }
});
use Pase\Queue\JobRunner;
use Pase\Queue\Queue;
use Pase\Repository\SettingsRepository;
use Pase\Services\Scheduler;
use Pase\Support\Migrator;

$checks = 0;
function check(bool $ok, string $label): void {
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    ++$checks; echo "OK: $label\n";
}
$port = (int) (getenv('CRM_TEST_MYSQL_PORT') ?: 3306);
if ($port < 1 || $port > 65535) { throw new RuntimeException('Invalid test port'); }
$pdo = new PDO('mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4',
    getenv('CRM_TEST_MYSQL_USER') ?: 'root', getenv('CRM_TEST_MYSQL_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$database = 'crm_test_' . bin2hex(random_bytes(12));
$pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
try {
    $pdo->exec("USE `$database`");
    (new Migrator($pdo))->migrate();
    $settings = new SettingsRepository($pdo);
    $queue = new Queue($pdo);
    $status = static fn(string $key): string => (string) $pdo->query('SELECT status FROM job_queue WHERE dedup_key = ' . $pdo->quote($key))->fetchColumn();

    $pdo->exec("INSERT INTO integration_accounts (type, name, is_active, config) VALUES ('woocommerce', 'Sklep', 0, '{}')");
    $shop = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO products (sku, name, pase_stock, woo_product_id, source_integration_id) VALUES ('SW-1', 'Świeca', 10, 55, {$shop})");
    $pid = (int) $pdo->lastInsertId();
    $stock = static fn(): int => (int) $pdo->query("SELECT pase_stock FROM products WHERE id = {$pid}")->fetchColumn();
    $pushes = static fn(string $like): int => (int) $pdo->query("SELECT COUNT(*) FROM job_queue WHERE job_type = 'woo.stock.push' AND dedup_key LIKE " . $pdo->quote($like))->fetchColumn();
    $order = static fn(string $s, int $sec): array => ['id' => 501, 'number' => '501', 'status' => $s, 'currency' => 'PLN', 'total' => '49.90',
        'date_created_gmt' => gmdate('Y-m-d\TH:i:s', time() + 5), 'date_modified_gmt' => gmdate('Y-m-d\TH:i:s', time() + $sec),
        'billing' => ['first_name' => 'Anna', 'last_name' => 'Kowalska', 'email' => 'anna@example.com'],
        'line_items' => [['sku' => 'SW-1', 'name' => 'Świeca', 'quantity' => 2]], '__integration_id' => $shop];

    $jobs = new JobRunner($pdo, []);
    $jobs->handle('woo.order.import', $order('processing', 10));
    $jobs->handle('woo.order.import', $order('completed', 20));
    check($stock() === 8 && $pushes("woo.stock.push:{$pid}:woo:501:%") === 1, 'Shop order lowers CRM stock once and queues one push to the shop and Allegro');
    $jobs->handle('woo.order.import', $order('cancelled', 30));
    check($stock() === 10 && $pushes("woo.stock.push:{$pid}:woo:501:%") === 2, 'Cancelled order gives the stock back and queues another push');

    $key = "woo.stock.push:stock:{$pid}";
    $tick = static function () use ($pdo, $settings, $queue): void {
        $settings->setMany(['SYNC_STOCK_EVERY' => '15', 'SYNC_STOCK_AT' => '0']);
        (new Scheduler($pdo, $settings, $queue, []))->run();
    };
    $tick();
    $first = (int) $pdo->query("SELECT id FROM job_queue WHERE dedup_key = '{$key}'")->fetchColumn();
    $tick();
    check($first > 0 && $first === (int) $pdo->query("SELECT id FROM job_queue WHERE dedup_key = '{$key}'")->fetchColumn(), 'Recurring stock push still waiting is not doubled');
    $queue->complete($first, 'ok');
    $tick();
    $row = $pdo->query("SELECT id, status FROM job_queue WHERE dedup_key = '{$key}'")->fetchAll();
    check(count($row) === 1 && (int) $row[0]['id'] > $first && $row[0]['status'] === 'pending', 'After it is done the next interval sends the stock again');
} finally {
    $pdo->exec("DROP DATABASE `$database`");
}
echo "\nAll {$checks} shop order stock checks passed.\n";
