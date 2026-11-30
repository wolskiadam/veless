<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Skracanie dzienników (cron.log/app.log) i sprzątanie resztek w storage/agent-builds.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Pase\\')) { require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php'; }
});
use Pase\Services\AgentBuilds;
use Pase\Support\LogTrim;

$checks = 0;
function check(bool $ok, string $label): void { global $checks; if (!$ok) { throw new RuntimeException('FAIL: ' . $label); } ++$checks; echo "OK: $label\n"; }

$root = sys_get_temp_dir() . '/crm-logtrim-' . bin2hex(random_bytes(4));
mkdir($root . '/storage/agent-builds', 0777, true);
$log = $root . '/storage/cron.log';

file_put_contents($log, str_repeat("[2026-01-01] INFO stara linia\n", 10));
check(LogTrim::trim($log, 1000, 200) === 0, 'Small log is left alone');

$lines = '';
for ($i = 0; $i < 2000; $i++) { $lines .= "[2026-01-01] INFO linia $i\n"; }
file_put_contents($log, $lines);
// Pisarz z O_APPEND (jak „>> cron.log”) otwarty przed skróceniem.
$writer = fopen($log, 'a');
$before = filesize($log);
$freed = LogTrim::trim($log, 10000, 500);
fwrite($writer, "[2026-01-02] INFO po skróceniu\n");
fclose($writer);
clearstatcache();
$after = (string) file_get_contents($log);
check($freed > 0 && filesize($log) < 1000, 'Big log trimmed to its tail');
check(str_contains($after, 'linia 1999') && !str_contains($after, "linia 0\n"), 'Newest lines kept, oldest dropped');
check(str_contains($after, 'dziennik skrócony'), 'Trim note written');
foreach (explode("\n", trim($after)) as $line) {
    check(str_starts_with($line, '['), 'No cut line: ' . substr($line, 0, 40));
}
check(str_ends_with($after, "po skróceniu\n") && !str_contains($after, "\0"), 'Appending writer continues at the end, no hole');
check(LogTrim::clear($log) > 0 && (clearstatcache() || true) && filesize($log) === 0, 'Clear empties the log');
check(LogTrim::trim($root . '/storage/missing.log') === 0, 'Missing log is fine');

// agent-builds: zostaje to, co wskazuje manifest; resztki starsze niż doba znikają.
$dir = $root . '/storage/agent-builds';
$builds = new AgentBuilds($root);
file_put_contents($dir . '/old.part', 'X');
touch($dir . '/old.part', time() - 90000);
check($builds->cleanup() === 0 && is_file($dir . '/old.part'), 'Without manifest nothing is removed');
file_put_contents($dir . '/manifest.json', json_encode(['version' => '2', 'files' => ['windows' => ['file' => 'Veless-windows.exe'], 'macos' => ['file' => 'Veless-macos.zip']]]));
foreach (['Veless-windows.exe', 'Veless-macos.zip'] as $f) { file_put_contents($dir . '/' . $f, 'BIN'); touch($dir . '/' . $f, time() - 90000); }
file_put_contents($dir . '/Veless-macos.zip.part', 'NEW');   // właśnie wgrywany
file_put_contents($dir . '/Veless-windows.exe.part', 'OLDPART');
touch($dir . '/Veless-windows.exe.part', time() - 90000);
check($builds->cleanup() === 8, 'Stale leftovers removed (old.part + old .exe.part)');
check(is_file($dir . '/Veless-windows.exe') && is_file($dir . '/Veless-macos.zip') && is_file($dir . '/manifest.json'), 'Current program files kept');
check(is_file($dir . '/Veless-macos.zip.part'), 'Fresh upload in progress kept');

echo "\nAll $checks checks passed.\n";
