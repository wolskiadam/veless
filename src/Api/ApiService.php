<?php
declare(strict_types=1);

namespace Pase\Api;

use PDO;
use Pase\Queue\Queue;
use Pase\Repository\IntegrationAccountRepository;
use Pase\Repository\OrderStatusRepository;
use Pase\Services\OrderChannelIcons;
use Pase\Services\OrderIndicators;
use Pase\Services\OrderMerge;
use Pase\Services\OrderStatusService;
use Pase\Services\PlannedShipDate;
use Pase\Support\PickupPoint;

/**
 * Operacje API (wspólne dla REST /api/v1 i serwera MCP /api/mcp).
 *
 * Każda metoda sprawdza zakres klucza sama, więc żadna droga wejścia nie ominie uprawnień.
 * Zapis idzie tymi samymi usługami co panel (zmiana statusu = OrderStatusService z automatyzacjami
 * i synchronizacją do kanału; stan = wypych do sklepów i Allegro przez kolejkę).
 */
final class ApiService
{
    public const MAX_LIMIT = 100;
    private const LIFECYCLES = ['active', 'archived', 'trashed', 'all'];

    /** Opis ostatniej zmiany do dziennika wywołań (bez danych klientów). */
    public ?string $summary = null;

    /** @param array<string,mixed> $key wiersz klucza z ApiKeys::authenticate() */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $key,
        private readonly array $allegroConfig = [],
        private readonly ?\Closure $writeGate = null
    ) {}

    public function can(string $scope): bool
    {
        return in_array($scope, (array) ($this->key['scopes'] ?? []), true);
    }

    public function require(string $scope): void
    {
        if (!$this->can($scope)) {
            throw new ApiError(403, 'insufficient_scope', 'Ten klucz nie ma zakresu „' . $scope . '”. Administrator może go dodać w System → Klucze API (nowy klucz).');
        }
        // Zapis ma osobny, niższy limit zapytań.
        if ($this->writeGate !== null && str_ends_with($scope, ':write')) {
            ($this->writeGate)();
        }
    }

    /** @return array<string,mixed> */
    public function me(): array
    {
        return [
            'key' => ['id' => (int) $this->key['id'], 'name' => (string) $this->key['name'],
                'scopes' => array_values((array) $this->key['scopes']), 'expires_at' => $this->key['expires_at'] ?? null],
            'acts_as' => (string) ($this->key['username'] ?? ''),
            'app' => \Pase\Support\AppVersion::brand(),
            'version' => (string) (\Pase\Support\AppVersion::current()['label'] ?? ''),
        ];
    }

    /** @return list<array{key:string,label:string}> */
    public function statuses(): array
    {
        $this->require('orders:read');
        return array_map(static fn(array $s): array => ['key' => (string) $s['status_key'], 'label' => (string) $s['label']],
            (new OrderStatusRepository($this->pdo))->all());
    }

    // ------------------------------------------------------------------ zamówienia

    /**
     * @param array<string,mixed> $q status, lifecycle, created_from, created_to, updated_since, search, limit, page
     * @return array<string,mixed>
     */
    public function listOrders(array $q): array
    {
        $this->require('orders:read');
        $q = array_filter($q, 'is_scalar');   // ?status[]=… i obiekty z MCP nie przechodzą jako tekst
        [$limit, $page] = self::paging($q);
        $where = [];
        $params = [];
        $lifecycle = (string) ($q['lifecycle'] ?? 'active');
        if (!in_array($lifecycle, self::LIFECYCLES, true)) {
            throw new ApiError(400, 'invalid_parameter', 'lifecycle: active, archived, trashed albo all.');
        }
        if ($lifecycle !== 'all') {
            $where[] = 'lifecycle = ?';
            $params[] = $lifecycle;
        }
        if (($status = trim((string) ($q['status'] ?? ''))) !== '') {
            $keys = array_values(array_filter(array_map('trim', explode(',', $status))));
            $where[] = 'pase_status IN (' . implode(',', array_fill(0, count($keys), '?')) . ')';
            array_push($params, ...$keys);
        }
        foreach (['created_from' => 'date_created >= ?', 'created_to' => 'date_created <= ?', 'updated_since' => 'updated_at >= ?'] as $p => $sql) {
            if (($v = trim((string) ($q[$p] ?? ''))) !== '') {
                $where[] = $sql;
                $params[] = self::dateTime($v, $p, $p === 'created_to');
            }
        }
        if (($s = trim((string) ($q['search'] ?? ''))) !== '') {
            $s = mb_substr($s, 0, 100);
            $num = ltrim($s, '#');
            $or = ['order_number LIKE ?'];
            $params[] = '%' . self::like($num) . '%';
            if (ctype_digit($num)) {
                $or[] = 'pase_number = ?';
                $or[] = 'woo_order_id = ?';
                $params[] = (int) $num;
                $params[] = (int) $num;
            }
            if ($this->can('customers:read')) {
                $or[] = 'customer_name LIKE ?';
                $or[] = 'customer_email LIKE ?';
                $params[] = '%' . self::like($s) . '%';
                $params[] = '%' . self::like($s) . '%';
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        $w = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM woo_orders$w");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $st = $this->pdo->prepare("SELECT * FROM woo_orders$w ORDER BY date_created DESC, woo_order_id DESC LIMIT $limit OFFSET " . (($page - 1) * $limit));
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['data' => array_map(fn(array $r): array => $this->orderSummary($r), $rows),
            'page' => $page, 'limit' => $limit, 'total' => $total, 'has_more' => $page * $limit < $total];
    }

    /** @return array<string,mixed> */
    public function getOrder(int $id): array
    {
        $this->require('orders:read');
        $row = $this->orderRow($id);
        $payload = self::payload($row);
        $out = $this->orderSummary($row);
        $out['items'] = array_map(static fn(array $it): array => [
            'name' => trim((string) ($it['name'] ?? '')),
            'sku' => trim((string) ($it['sku'] ?? '')),
            'quantity' => (float) ($it['quantity'] ?? 0) + 0,
            'price' => isset($it['price']) ? round((float) $it['price'], 2) : null,
            'total' => isset($it['total']) ? round((float) $it['total'], 2) : null,
        ], OrderMerge::items($row));
        $out['shipments'] = $this->shipments($id);
        $override = json_decode((string) ($row['local_pickup_point'] ?? ''), true);
        $point = PickupPoint::fromOrder($payload, is_array($override) ? $override : null);
        $out['delivery'] = [
            'method' => OrderChannelIcons::deliveryMethod($payload),
            'carrier' => (string) (OrderChannelIcons::delivery($payload, array_map(static fn(array $s): array =>
                ['courier_code' => $s['courier_code'], 'status' => $s['status']], $out['shipments']))['name'] ?? ''),
            'pickup_point' => $point !== null ? trim($point['id'] . ($point['line'] !== '' ? ' · ' . $point['line'] : ''), ' ·') : null,
            'no_shipping' => !empty($row['no_shipping']),
        ];
        $out['payment_method'] = (string) ($payload['payment_method_title'] ?? '');
        $merged = [];
        foreach ((new OrderMerge($this->pdo))->absorbed($id) as $ab) {
            $merged[] = ['id' => (int) $ab['woo_order_id'], 'number' => OrderMerge::label($ab)];
        }
        $out['merged_orders'] = $merged;
        if ($this->can('customers:read')) {
            $out['customer'] = [
                'name' => (string) ($row['customer_name'] ?? ''),
                'email' => (string) (($row['local_billing_email'] ?? '') !== '' ? $row['local_billing_email'] : ($payload['billing']['email'] ?? $row['customer_email'] ?? '')),
                'phone' => (string) (($row['local_billing_phone'] ?? '') !== '' ? $row['local_billing_phone'] : ($payload['billing']['phone'] ?? '')),
                'billing' => self::address($payload['billing'] ?? null),
                'shipping' => self::address($payload['shipping'] ?? null),
                'note' => OrderIndicators::customerNote($payload),
            ];
        }
        $out['panel_url'] = 'admin/order_view.php?id=' . $id;
        return $out;
    }

    /** @return array<string,mixed> */
    public function setOrderStatus(int $id, string $status): array
    {
        $this->require('orders:write');
        $row = $this->orderRow($id);
        $status = trim($status);
        if (!(new OrderStatusRepository($this->pdo))->keyExists($status)) {
            throw new ApiError(422, 'invalid_status', 'Nieznany status „' . $status . '”. Dostępne: GET /v1/statuses.');
        }
        $before = (string) ($row['pase_status'] ?? '');
        $message = $before === $status ? 'Zamówienie ma już ten status.'
            : (new OrderStatusService($this->pdo, new IntegrationAccountRepository($this->pdo), new OrderStatusRepository($this->pdo), $this->allegroConfig))
                ->change($id, $status);
        $this->summary = "zamówienie {$id}: status {$before} → {$status}";
        return ['order' => $this->orderSummary($this->orderRow($id)), 'message' => $message];
    }

    /** @return array<string,mixed> */
    public function setPlannedShipDate(int $id, ?string $date): array
    {
        $this->require('orders:write');
        $this->orderRow($id);
        try {
            $date = $date === null ? null : PlannedShipDate::parse($date);
        } catch (\InvalidArgumentException) {
            throw new ApiError(422, 'invalid_date', 'Data w formacie RRRR-MM-DD albo null (usuń datę).');
        }
        $changed = (new PlannedShipDate($this->pdo))->set($id, $date);
        $this->summary = "zamówienie {$id}: planowana data nadania " . ($date ?? 'usunięta');
        return ['order' => $this->orderSummary($this->orderRow($id)), 'changed' => $changed];
    }

    // ------------------------------------------------------------------ produkty

    /** @return array<string,mixed> */
    public function listProducts(array $q): array
    {
        $this->require('products:read');
        $q = array_filter($q, 'is_scalar');
        [$limit, $page] = self::paging($q);
        $where = [];
        $params = [];
        if (($s = trim((string) ($q['search'] ?? ''))) !== '') {
            $where[] = '(sku LIKE ? OR name LIKE ?)';
            $params[] = '%' . self::like(mb_substr($s, 0, 100)) . '%';
            $params[] = '%' . self::like(mb_substr($s, 0, 100)) . '%';
        }
        if (($sku = trim((string) ($q['sku'] ?? ''))) !== '') {
            $where[] = 'sku = ?';
            $params[] = $sku;
        }
        if (!empty($q['low_stock']) && self::hasColumn($this->pdo, 'products', 'min_stock')) {
            // Ten sam próg co Magazyn → Niskie stany (własne minimum produktu albo próg domyślny).
            $low = new \Pase\Services\LowStock($this->pdo);
            $where[] = \Pase\Services\LowStock::condition($low->defaultThreshold(), $params, $low->usesActualStock());
        }
        $w = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM products$w");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $st = $this->pdo->prepare("SELECT * FROM products$w ORDER BY name, sku LIMIT $limit OFFSET " . (($page - 1) * $limit));
        $st->execute($params);
        return ['data' => array_map([self::class, 'product'], $st->fetchAll(PDO::FETCH_ASSOC)),
            'page' => $page, 'limit' => $limit, 'total' => $total, 'has_more' => $page * $limit < $total];
    }

    /** @return array<string,mixed> */
    public function getProduct(int $id): array
    {
        $this->require('products:read');
        return self::product($this->productRow($id));
    }

    /**
     * Zmiana stanu (stock = ustaw, stock_delta = dolicz/odejmij) i/lub ceny. Stan nie schodzi poniżej zera.
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function updateProduct(int $id, array $in): array
    {
        $this->require('products:write');
        $row = $this->productRow($id);
        $sets = [];
        $params = [];
        $changes = [];
        if (array_key_exists('stock', $in) && array_key_exists('stock_delta', $in)) {
            throw new ApiError(422, 'invalid_parameter', 'Podaj stock albo stock_delta, nie oba naraz.');
        }
        $oldStock = $row['pase_stock'] === null ? null : (int) $row['pase_stock'];
        if (array_key_exists('stock', $in) || array_key_exists('stock_delta', $in)) {
            $raw = $in['stock'] ?? $in['stock_delta'];
            if (!is_int($raw) && !(is_string($raw) && preg_match('/^-?\d+$/', $raw))) {
                throw new ApiError(422, 'invalid_parameter', 'Stan musi być liczbą całkowitą.');
            }
            $value = (int) $raw;
            if (abs($value) > 1000000) {
                throw new ApiError(422, 'invalid_parameter', 'Stan poza zakresem.');
            }
            $new = array_key_exists('stock', $in) ? max(0, $value) : max(0, ($oldStock ?? 0) + $value);
            $sets[] = 'pase_stock = ?';
            $params[] = $new;
            $changes[] = 'stan ' . ($oldStock ?? '—') . ' → ' . $new;
        }
        if (array_key_exists('price', $in)) {
            $p = $in['price'];
            if ($p !== null && (!is_numeric($p) || (float) $p < 0 || (float) $p > 10000000)) {
                throw new ApiError(422, 'invalid_parameter', 'Cena musi być liczbą nieujemną albo null.');
            }
            $sets[] = 'pase_price = ?';
            $params[] = $p === null ? null : round((float) $p, 2);
            $changes[] = 'cena ' . ($row['pase_price'] ?? '—') . ' → ' . ($p === null ? '—' : number_format((float) $p, 2, '.', ''));
        }
        if ($sets === []) {
            throw new ApiError(422, 'nothing_to_change', 'Podaj stock, stock_delta albo price.');
        }
        $params[] = $id;
        $this->pdo->prepare('UPDATE products SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        // Wypych do sklepów i ofert Allegro - jak przy zapisie w panelu (handler sam sprawdzi, czy CRM jest źródłem stanu).
        try {
            (new Queue($this->pdo))->enqueue('woo.stock.push', ['product_id' => $id], 'woo.stock.push:' . $id . ':api' . substr((string) microtime(true), -8));
        } catch (\Throwable) {
            // brak kolejki (np. test) - zmiana w CRM i tak zapisana
        }
        $this->summary = 'produkt ' . $row['sku'] . ': ' . implode(', ', $changes);
        return self::product($this->productRow($id));
    }

    // ------------------------------------------------------------------ pomocnicze

    /** @return array<string,mixed> */
    private function orderSummary(array $row): array
    {
        static $statusLabels = null, $accounts = [];
        $statusLabels ??= array_column((new OrderStatusRepository($this->pdo))->all(), 'label', 'status_key');
        $payload = self::payload($row);
        $intId = (int) ($row['integration_id'] ?? 0);
        if ($intId > 0 && !array_key_exists($intId, $accounts)) {
            $st = $this->pdo->prepare('SELECT id, type, name FROM integration_accounts WHERE id = ?');
            $st->execute([$intId]);
            $accounts[$intId] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $acc = $intId > 0 ? $accounts[$intId] : null;
        $status = (string) ($row['pase_status'] ?? '');
        $out = [
            'id' => (int) $row['woo_order_id'],
            'number' => OrderMerge::label($row),
            'shop_number' => (string) ($row['order_number'] ?? ''),
            'status' => $status,
            'status_label' => (string) ($statusLabels[$status] ?? $status),
            'lifecycle' => (string) ($row['lifecycle'] ?? 'active'),
            'channel' => $acc ? ['id' => (int) $acc['id'], 'type' => (string) $acc['type'], 'name' => (string) $acc['name']] : null,
            'created_at' => $row['date_created'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'total' => round(OrderMerge::orderTotal($row), 2),
            'currency' => (string) ($row['currency'] ?? ''),
            'items_count' => count(OrderMerge::items($row)),
            'delivery_method' => OrderChannelIcons::deliveryMethod($payload),
            'planned_ship_date' => isset($row['planned_ship_date']) && $row['planned_ship_date'] !== '' ? substr((string) $row['planned_ship_date'], 0, 10) : null,
            'merged_into' => !empty($row['merged_into']) ? (int) $row['merged_into'] : null,
        ];
        if ($this->can('customers:read')) {
            $out['customer_name'] = (string) ($row['customer_name'] ?? '');
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function shipments(int $orderId): array
    {
        try {
            $st = $this->pdo->prepare('SELECT * FROM shipments WHERE woo_order_id = ? ORDER BY id');
            $st->execute([$orderId]);
        } catch (\Throwable) {
            return [];
        }
        return array_map(static fn(array $s): array => [
            'id' => (int) $s['id'],
            'courier_code' => (string) ($s['courier_code'] ?? ''),
            'tracking_number' => (string) ($s['waybill_no'] ?? ''),
            'status' => (string) ($s['status'] ?? ''),
            'tracking_status' => isset($s['tracking_status']) ? (string) $s['tracking_status'] : null,
            'created_at' => $s['created_at'] ?? null,
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed> */
    private function orderRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM woo_orders WHERE woo_order_id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ApiError(404, 'not_found', 'Nie ma zamówienia o id ' . $id . '.');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function productRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM products WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ApiError(404, 'not_found', 'Nie ma produktu o id ' . $id . '.');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    public static function product(array $r): array
    {
        $cats = json_decode((string) ($r['categories'] ?? ''), true);
        return [
            'id' => (int) $r['id'],
            'sku' => (string) $r['sku'],
            'name' => (string) ($r['name'] ?? ''),
            'stock' => $r['pase_stock'] === null ? null : (int) $r['pase_stock'],
            'actual_stock' => isset($r['actual_stock']) ? (int) $r['actual_stock'] : null,
            'min_stock' => isset($r['min_stock']) ? (int) $r['min_stock'] : null,
            'price' => $r['pase_price'] === null ? null : round((float) $r['pase_price'], 2),
            'ean' => isset($r['ean']) && $r['ean'] !== '' ? (string) $r['ean'] : null,
            'categories' => is_array($cats) ? array_values(array_filter($cats, 'is_string')) : [],
            'is_virtual' => !empty($r['is_virtual']),
            'shop' => ['integration_id' => isset($r['source_integration_id']) ? (int) $r['source_integration_id'] : null,
                'product_id' => isset($r['woo_product_id']) ? (int) $r['woo_product_id'] : null,
                'variation_id' => isset($r['woo_variation_id']) ? (int) $r['woo_variation_id'] : null],
            'updated_at' => $r['updated_at'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private static function payload(array $row): array
    {
        $p = json_decode((string) ($row['payload'] ?? ''), true);
        return is_array($p) ? $p : [];
    }

    /** @return array<string,string>|null */
    private static function address(mixed $a): ?array
    {
        if (!is_array($a)) {
            return null;
        }
        $keys = ['first_name', 'last_name', 'company', 'address_1', 'address_2', 'postcode', 'city', 'country'];
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = trim((string) ($a[$k] ?? ''));
        }
        return array_filter($out, static fn(string $v): bool => $v !== '') === [] ? null : $out;
    }

    /** @return array{0:int,1:int} */
    private static function paging(array $q): array
    {
        $limit = (int) ($q['limit'] ?? 25);
        $page = (int) ($q['page'] ?? 1);
        return [max(1, min(self::MAX_LIMIT, $limit)), max(1, min(100000, $page))];
    }

    private static function dateTime(string $v, string $name, bool $endOfDay): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $v . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }
        $ts = strtotime($v);
        if ($ts === false || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $v)) {
            throw new ApiError(400, 'invalid_parameter', $name . ': data RRRR-MM-DD albo RRRR-MM-DDTGG:MM:SS (UTC).');
        }
        return gmdate('Y-m-d H:i:s', $ts);
    }

    private static function like(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $s);
    }

    private static function hasColumn(PDO $pdo, string $table, string $col): bool
    {
        return \Pase\Services\LowStock::columnExists($pdo, $table, $col);
    }
}
