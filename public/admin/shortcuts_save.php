<?php
declare(strict_types=1);

/**
 * Zapis skrótów z ekranu głównego (AJAX z panelu „Skróty” na liście zamówień).
 * POST JSON: { items: [{href, label}, ...] } - cała lista w nowej kolejności; nagłówek X-CSRF.
 * Skróty są prywatne dla konta, więc może je ustawić też konto tylko do odczytu.
 */

require __DIR__ . '/auth.php';
/** @var PDO $pdo */

use Pase\Support\Shortcuts;

header('Content-Type: application/json');

$token = $_SERVER['HTTP_X_CSRF'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
    http_response_code(419);
    echo json_encode(['error' => 'csrf']);
    return;
}

$data = json_decode(file_get_contents('php://input') ?: '', true);
$userId = currentUserId();
if ($userId === null || !is_array($data) || !is_array($data['items'] ?? null)) {
    http_response_code(400);
    echo json_encode(['error' => 'bad_request']);
    return;
}

try {
    $items = Shortcuts::save($pdo, $userId, $data['items']);
} catch (\Throwable) {
    http_response_code(500);
    echo json_encode(['error' => 'save_failed']);
    return;
}

echo json_encode(['ok' => true, 'items' => Shortcuts::withIcons($items)], JSON_UNESCAPED_UNICODE);
