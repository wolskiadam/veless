<?php
declare(strict_types=1);

/**
 * API dla programów i agentów AI (np. Muse, Claude): REST /api/v1/... i serwer MCP /api/mcp.
 * Domyślnie wyłączone - włącza administrator w System → Klucze API. Opis: API.md, /api/v1/openapi.json.
 * Uwierzytelnianie kluczem (Authorization: Bearer …), nie sesją panelu - bez ciasteczek i CSRF.
 */

$config = require dirname(__DIR__, 2) . '/config/config.php';
\Pase\Support\Logger::toFile(PASE_ROOT . '/storage/app.log');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

try {
    $pdo = (require PASE_ROOT . '/config/database.php')($config['db']);
} catch (\Throwable $e) {
    http_response_code(503);
    echo json_encode(['error' => 'unavailable', 'message' => 'Baza danych jest niedostępna.']);
    return;
}

// Praca przeniesiona na drugą instalację (System → Przeniesienie) - tu nic nie zmieniamy.
try {
    $away = (new \Pase\Services\Handover($pdo, new \Pase\Repository\SettingsRepository($pdo), PASE_ROOT))->away();
} catch (\Throwable) {
    $away = null;
}
if ($away !== null) {
    http_response_code(503);
    echo json_encode(['error' => 'moved', 'message' => 'Ta instalacja została przeniesiona - użyj nowego adresu.']);
    return;
}

$raw = (string) file_get_contents('php://input', false, null, 0, 65537);
$res = (new \Pase\Api\Http($pdo, PASE_ROOT . '/storage/security', $config['allegro'] ?? []))->handle($_SERVER, $_GET, $raw);
http_response_code($res['status']);
foreach ($res['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
if ($res['body'] === '') {
    header_remove('Content-Type');
}
echo $res['body'];
