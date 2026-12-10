<?php
declare(strict_types=1);

namespace Pase\Api;

/**
 * Serwer MCP (Model Context Protocol) na tych samych kluczach i zakresach co REST.
 * Transport: Streamable HTTP, bez sesji - każde żądanie POST to jedna wiadomość JSON-RPC, odpowiedź w JSON.
 * Agent (Muse, Claude, inne) widzi tylko narzędzia, na które pozwala jego klucz.
 */
final class Mcp
{
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    /** Nazwa ostatnio wywołanego narzędzia (do dziennika). */
    public ?string $lastTool = null;

    public function __construct(private readonly ApiService $api) {}

    /**
     * @param mixed $msg odkodowana wiadomość JSON-RPC
     * @return array<string,mixed>|null null = powiadomienie (bez odpowiedzi, HTTP 202)
     */
    public function handle(mixed $msg): ?array
    {
        if (!is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0' || !is_string($msg['method'] ?? null)) {
            return self::error($msg['id'] ?? null, -32600, 'Invalid Request');
        }
        $id = $msg['id'] ?? null;
        $isNotification = !array_key_exists('id', $msg);
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        if ($isNotification) {
            return null;
        }
        switch ($msg['method']) {
            case 'initialize':
                $asked = (string) ($params['protocolVersion'] ?? '');
                return self::result($id, [
                    'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'veless', 'title' => \Pase\Support\AppVersion::brand() . ' (OMS)', 'version' => '1.0.0'],
                    'instructions' => 'Narzędzia do zarządzania zamówieniami i magazynem w systemie OMS. '
                        . 'Identyfikatory zamówień (id) bierz z list_orders. Zmiana statusu uruchamia automatyzacje '
                        . '(np. e-maile do klienta, dokumenty) i wysyła status do kanału sprzedaży - zmieniaj go tylko na wyraźną prośbę. '
                        . 'Dostępne statusy podaje list_order_statuses.',
                ]);
            case 'ping':
                return self::result($id, new \stdClass());
            case 'tools/list':
                return self::result($id, ['tools' => array_values(array_map(
                    static fn(array $t): array => array_diff_key($t, ['scope' => 1]),
                    array_filter(self::tools(), fn(array $t): bool => $t['scope'] === '' || $this->api->can($t['scope']))
                ))]);
            case 'tools/call':
                return self::result($id, $this->call((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []));
            case 'resources/list':
                return self::result($id, ['resources' => []]);
            case 'prompts/list':
                return self::result($id, ['prompts' => []]);
            default:
                return self::error($id, -32601, 'Method not found: ' . $msg['method']);
        }
    }

    /** @return array<string,mixed> wynik narzędzia MCP */
    private function call(string $name, array $args): array
    {
        $this->lastTool = $name;
        $tools = self::tools();
        if (!isset($tools[$name])) {
            return self::toolError('Nieznane narzędzie: ' . $name);
        }
        try {
            $data = match ($name) {
                'get_account_info' => $this->api->me(),
                'list_order_statuses' => ['statuses' => $this->api->statuses()],
                'list_orders' => $this->api->listOrders($args),
                'get_order' => $this->api->getOrder(self::id($args, 'order_id')),
                'set_order_status' => $this->api->setOrderStatus(self::id($args, 'order_id'), is_string($args['status'] ?? null) ? $args['status'] : ''),
                'set_planned_ship_date' => $this->api->setPlannedShipDate(self::id($args, 'order_id'),
                    is_string($args['date'] ?? null) && $args['date'] !== '' ? $args['date'] : null),
                'list_products' => $this->api->listProducts($args),
                'get_product' => $this->api->getProduct(self::id($args, 'product_id')),
                'update_product' => $this->api->updateProduct(self::id($args, 'product_id'),
                    array_intersect_key($args, ['stock' => 1, 'stock_delta' => 1, 'price' => 1])),
            };
        } catch (ApiError $e) {
            if ($e->status === 429) {
                throw $e;
            }
            return self::toolError($e->getMessage(), $e->errorCode);
        }
        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
            'structuredContent' => $data,
        ];
    }

    private static function id(array $args, string $key): int
    {
        $v = $args[$key] ?? null;
        if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
            throw new ApiError(400, 'invalid_parameter', 'Podaj ' . $key . ' (liczba).');
        }
        return (int) $v;
    }

    /** @return array<string,mixed> */
    private static function toolError(string $message, string $code = 'error'): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true,
            'structuredContent' => ['error' => $code, 'message' => $message]];
    }

    /** @return array<string,mixed> */
    private static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string,mixed> */
    public static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => is_scalar($id) ? $id : null, 'error' => ['code' => $code, 'message' => $message]];
    }

    /** Definicje narzędzi: nazwa => [scope, opis, schemat wejścia, adnotacje]. @return array<string,array<string,mixed>> */
    public static function tools(): array
    {
        $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
        $orderId = ['type' => 'integer', 'description' => 'id zamówienia (pole id z list_orders)'];
        $productId = ['type' => 'integer', 'description' => 'id produktu (pole id z list_products)'];
        $paging = [
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ApiService::MAX_LIMIT, 'default' => 25],
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
        ];
        $tools = [
            'get_account_info' => ['scope' => '', 'title' => 'Informacje o kluczu',
                'description' => 'Nazwa klucza, jego zakresy (uprawnienia) i wersja systemu.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()], 'annotations' => $ro],
            'list_order_statuses' => ['scope' => 'orders:read', 'title' => 'Statusy zamówień',
                'description' => 'Wszystkie statusy zamówień (klucz i nazwa) - klucz podajesz w list_orders i set_order_status.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()], 'annotations' => $ro],
            'list_orders' => ['scope' => 'orders:read', 'title' => 'Lista zamówień',
                'description' => 'Zamówienia od najnowszych, z filtrami. Dane klienta tylko, gdy klucz ma zakres customers:read.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'status' => ['type' => 'string', 'description' => 'klucz statusu albo kilka po przecinku, np. "new,processing"'],
                    'lifecycle' => ['type' => 'string', 'enum' => ['active', 'archived', 'trashed', 'all'], 'default' => 'active'],
                    'created_from' => ['type' => 'string', 'description' => 'RRRR-MM-DD (UTC)'],
                    'created_to' => ['type' => 'string', 'description' => 'RRRR-MM-DD (UTC)'],
                    'updated_since' => ['type' => 'string', 'description' => 'RRRR-MM-DDTGG:MM:SS (UTC) - zmienione od tej chwili'],
                    'search' => ['type' => 'string', 'description' => 'numer zamówienia (np. #721); z customers:read także nazwisko lub e-mail'],
                ] + $paging], 'annotations' => $ro],
            'get_order' => ['scope' => 'orders:read', 'title' => 'Szczegóły zamówienia',
                'description' => 'Pozycje, dostawa, przesyłki z numerami śledzenia, płatność; z customers:read także dane klienta.',
                'inputSchema' => ['type' => 'object', 'properties' => ['order_id' => $orderId], 'required' => ['order_id']], 'annotations' => $ro],
            'set_order_status' => ['scope' => 'orders:write', 'title' => 'Zmień status zamówienia',
                'description' => 'Zmienia status zamówienia. Uruchamia automatyzacje (e-maile do klienta, dokumenty) i wysyła status do sklepu/Allegro.',
                'inputSchema' => ['type' => 'object', 'properties' => ['order_id' => $orderId,
                    'status' => ['type' => 'string', 'description' => 'klucz statusu z list_order_statuses']], 'required' => ['order_id', 'status']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true]],
            'set_planned_ship_date' => ['scope' => 'orders:write', 'title' => 'Planowana data nadania',
                'description' => 'Ustawia planowaną datę nadania (widoczna dla klienta na stronie zamówienia). Pusta data usuwa ją.',
                'inputSchema' => ['type' => 'object', 'properties' => ['order_id' => $orderId,
                    'date' => ['type' => ['string', 'null'], 'description' => 'RRRR-MM-DD albo null']], 'required' => ['order_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]],
            'list_products' => ['scope' => 'products:read', 'title' => 'Produkty i stany',
                'description' => 'Produkty z magazynu: SKU, nazwa, stan, cena, minimalny stan.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'search' => ['type' => 'string', 'description' => 'fragment SKU lub nazwy'],
                    'sku' => ['type' => 'string', 'description' => 'dokładne SKU'],
                    'low_stock' => ['type' => 'boolean', 'description' => 'tylko produkty z niskim stanem'],
                ] + $paging], 'annotations' => $ro],
            'get_product' => ['scope' => 'products:read', 'title' => 'Szczegóły produktu',
                'description' => 'Jeden produkt z magazynu.',
                'inputSchema' => ['type' => 'object', 'properties' => ['product_id' => $productId], 'required' => ['product_id']], 'annotations' => $ro],
            'update_product' => ['scope' => 'products:write', 'title' => 'Zmień stan lub cenę',
                'description' => 'Ustawia stan (stock), zmienia go o różnicę (stock_delta, np. -2) albo zmienia cenę. Nowy stan idzie do sklepów i ofert Allegro.',
                'inputSchema' => ['type' => 'object', 'properties' => ['product_id' => $productId,
                    'stock' => ['type' => 'integer', 'minimum' => 0],
                    'stock_delta' => ['type' => 'integer'],
                    'price' => ['type' => ['number', 'null'], 'minimum' => 0]], 'required' => ['product_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true]],
        ];
        foreach ($tools as $name => &$t) {
            $t = ['name' => $name] + $t;
        }
        return $tools;
    }
}
