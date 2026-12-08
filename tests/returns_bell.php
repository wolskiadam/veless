<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Dzwoneczek: „Zwroty do obsłużenia” da się odczytać („odczytane” / „Odczytaj wszystkie”) - SQLite, bez sieci.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pase\\')) { require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php'; }
});
use Pase\Services\Notifications;
use Pase\Services\OrderReturns;

$checks = 0;
function check(bool $ok, string $label): void { global $checks; if (!$ok) { throw new RuntimeException('FAIL: ' . $label); } ++$checks; echo "OK: $label\n"; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings (setting_key VARCHAR(64) PRIMARY KEY, setting_value TEXT NULL)');
OrderReturns::migrate($pdo);
$add = static function (int $id, string $buyer) use ($pdo): void {
    $pdo->prepare("INSERT INTO order_returns (id, source, remote_id, status, buyer, items, created_at, updated_at)
                   VALUES (?, 'manual', ?, 'CREATED', ?, '[]', '2026-12-01 10:00:00', '2026-12-01 10:00:00')")
        ->execute([$id, 'm' . $id, $buyer]);
};
$add(1, 'Eliza');
$add(2, 'Jan');

$notif = new Notifications($pdo);
$notif->savePrefs(1, ['returns' => '1']);
$notif->savePrefs(2, ['returns' => '1']);
$group = static fn(int $u) => array_column($notif->collect($u, static fn() => null)['items'], null, 'key')['returns'] ?? null;

check(($group(1)['count'] ?? 0) === 2, 'two open returns in the bell');
$notif->markRead(1, 'all', static fn() => null);
check($group(1) === null, '"Odczytaj wszystkie" hides the open returns');
check(($group(2)['count'] ?? 0) === 2, 'reading is per user');
check((new OrderReturns($pdo))->count('open') === 2, 'returns stay open on the Returns page');

$add(3, 'Ola');
$g = $group(1);
check($g !== null && $g['count'] === 1 && str_contains($g['details'][0]['text'], 'Ola'), 'a new return shows up after reading');
$notif->markRead(1, 'returns', static fn() => null);
check($group(1) === null, 'group button "odczytane" hides returns too');

// Zwrot zakończony wypada z odczytanych; otwarty ponownie wraca do dzwoneczka.
$pdo->exec("UPDATE order_returns SET handling_status = 'finished' WHERE id = 1");
$group(1);
$pdo->exec('UPDATE order_returns SET handling_status = NULL WHERE id = 1');
$g = $group(1);
check($g !== null && $g['count'] === 1 && str_contains($g['details'][0]['text'], 'Eliza'), 'a reopened return shows up again');

echo "\n{$checks} checks passed\n";
