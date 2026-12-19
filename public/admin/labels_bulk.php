<?php
declare(strict_types=1);

/**
 * Zbiorczy druk etykiet przewozowych z listy zamówień (przycisk „Drukuj etykiety” na pasku akcji).
 * GET ids=1,2,3 -> JSON: które przesyłki zaznaczonych zamówień mają etykietę do druku, które były już
 * drukowane (Services\LabelPrints) i które zamówienia etykiety nie mają. Sam druk idzie potem po kolei
 * przez label_download.php?agent=1 - ten sam licznik, ostrzeżenie (again=1) i kolejka agenta co na karcie.
 */

use Pase\Repository\IntegrationAccountRepository;
use Pase\Repository\SettingsRepository;
use Pase\Services\LabelPrints;
use Pase\Services\OrderMerge;

require __DIR__ . '/auth.php';
requireRole(['admin', 'editor']);
/** @var PDO $pdo */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))))));
$ids = array_slice($ids, 0, 500);
if ($ids === []) {
    echo json_encode(['ok' => false, 'error' => 'Zaznacz zamówienia.'], JSON_UNESCAPED_UNICODE);
    return;
}

// Format jak domyślny na karcie zamówienia: ustawienia druku, potem integracja BLPaczka, na końcu A4.
$printCfg = (new SettingsRepository($pdo))->all();
$blInteg = (new IntegrationAccountRepository($pdo))->firstActive('blpaczka');
$format = strtoupper((string) ($printCfg['PRINT_LABEL_FORMAT'] ?? ($blInteg['config']['label_format'] ?? 'A4')));
if (!in_array($format, ['A4', 'LBL', 'ZPL', 'EPL'], true)) {
    $format = 'A4';
}

$in = implode(',', array_fill(0, count($ids), '?'));
$st = $pdo->prepare("SELECT * FROM woo_orders WHERE woo_order_id IN ($in)");
$st->execute($ids);
$orders = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
    $orders[(int) $o['woo_order_id']] = $o;
}

// Zamówienie scalone jedzie w paczce zamówienia głównego - jego etykieta jest tam.
$merge = new OrderMerge($pdo);
$shipOwner = [];   // zamówienie zaznaczone => zamówienie, którego przesyłki drukujemy
foreach ($ids as $id) {
    if (!isset($orders[$id])) {
        continue;
    }
    $target = !empty($orders[$id]['merged_into']) ? $merge->targetOf($id) : null;
    $shipOwner[$id] = $target ? (int) $target['woo_order_id'] : $id;
    if ($target) {
        $orders[(int) $target['woo_order_id']] ??= $target;
    }
}

$owners = array_values(array_unique($shipOwner));
$byOrder = [];
if ($owners !== []) {
    $st = $pdo->prepare('SELECT * FROM shipments WHERE woo_order_id IN (' . implode(',', array_fill(0, count($owners), '?')) . ') ORDER BY id');
    $st->execute($owners);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $sh) {
        // Tak samo jak menu „Etykieta” na karcie: bez anulowanych, błędnych, oczekujących i bez numeru u przewoźnika.
        $status = (string) ($sh['status'] ?? 'created');
        $ext = trim((string) ($sh['bl_order_id'] ?? ''));
        if (in_array($status, ['cancelled', 'error', 'pending'], true) || $ext === '' || $ext === '0') {
            continue;
        }
        $byOrder[(int) $sh['woo_order_id']][] = $sh;
    }
}

$prints = (new LabelPrints($pdo))->forShipments(array_merge([], ...array_map(
    static fn(array $list): array => array_column($list, 'id'), array_values($byOrder))));

$shipments = [];
$missing = [];
$seen = [];
foreach ($ids as $id) {
    if (!isset($shipOwner[$id])) {
        continue;
    }
    $owner = $shipOwner[$id];
    if (empty($byOrder[$owner])) {
        $missing[] = ['order_id' => $id, 'order' => OrderMerge::label($orders[$id])];
        continue;
    }
    foreach ($byOrder[$owner] as $sh) {
        $sid = (int) $sh['id'];
        if (isset($seen[$sid])) {
            continue;   // zamówienie główne i scalone zaznaczone razem - jedna etykieta
        }
        $seen[$sid] = true;
        $p = $prints[$sid] ?? null;
        $shipments[] = [
            'id' => $sid,
            'order_id' => $owner,
            'order' => OrderMerge::label($orders[$owner]),
            'customer' => (string) ($orders[$owner]['customer_name'] ?? ''),
            'courier' => (string) ($sh['courier_code'] ?? ''),
            'waybill' => (string) ($sh['waybill_no'] ?? ''),
            'prints' => $p['count'] ?? 0,
            'warning' => $p ? LabelPrints::warning($p) : '',
        ];
    }
}

echo json_encode(['ok' => true, 'format' => $format, 'shipments' => $shipments, 'missing' => $missing], JSON_UNESCAPED_UNICODE);
