<?php
declare(strict_types=1);

namespace Pase\Api;

/** Opis REST API w formacie OpenAPI 3.1 (GET /api/v1/openapi.json) - agent może z niego zbudować połączenie sam. */
final class OpenApi
{
    /** @return array<string,mixed> */
    public static function spec(string $baseUrl): array
    {
        $err = ['description' => 'Błąd', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
        $ok = static fn(string $desc, string $ref): array => ['description' => $desc,
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $ref]]]];
        $id = static fn(string $name, string $desc): array => ['name' => $name, 'in' => 'path', 'required' => true,
            'description' => $desc, 'schema' => ['type' => 'integer']];
        $q = static fn(string $name, string $desc, array $schema = ['type' => 'string']): array => ['name' => $name, 'in' => 'query',
            'description' => $desc, 'schema' => $schema];
        $paging = [$q('limit', '1–' . ApiService::MAX_LIMIT . ', domyślnie 25', ['type' => 'integer']), $q('page', 'od 1', ['type' => 'integer'])];
        $common = ['401' => $err, '403' => $err, '429' => $err];
        $body = static fn(array $props, array $required = []): array => ['required' => true, 'content' => ['application/json' => ['schema' =>
            ['type' => 'object', 'properties' => $props] + ($required ? ['required' => $required] : [])]]];

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => \Pase\Support\AppVersion::brand() . ' API',
                'version' => '1.0.0',
                'description' => "API systemu OMS dla programów i agentów AI. Klucz tworzy administrator w System → Klucze API "
                    . "i wybiera zakresy: orders:read, customers:read (dane osobowe), orders:write, products:read, products:write. "
                    . "Klucz wysyłaj w nagłówku Authorization: Bearer <klucz>. Limit: " . ApiKeys::LIMIT_READ[0] . " zapytań na minutę, zapis "
                    . ApiKeys::LIMIT_WRITE[0] . " na minutę. Serwer MCP (Streamable HTTP) działa pod " . rtrim($baseUrl, '/') . '/mcp na tym samym kluczu.',
            ],
            'servers' => [['url' => rtrim($baseUrl, '/')]],
            'security' => [['bearer' => []]],
            'paths' => [
                '/v1/me' => ['get' => ['operationId' => 'getMe', 'summary' => 'Informacje o kluczu i jego zakresach',
                    'responses' => ['200' => ['description' => 'OK']] + $common]],
                '/v1/statuses' => ['get' => ['operationId' => 'listStatuses', 'summary' => 'Statusy zamówień (orders:read)',
                    'responses' => ['200' => ['description' => 'OK']] + $common]],
                '/v1/orders' => ['get' => ['operationId' => 'listOrders', 'summary' => 'Lista zamówień od najnowszych (orders:read)',
                    'parameters' => array_merge([
                        $q('status', 'klucz statusu, kilka po przecinku'),
                        $q('lifecycle', 'active (domyślnie), archived, trashed, all'),
                        $q('created_from', 'RRRR-MM-DD'), $q('created_to', 'RRRR-MM-DD'),
                        $q('updated_since', 'RRRR-MM-DDTGG:MM:SS (UTC)'),
                        $q('search', 'numer zamówienia; z customers:read także nazwisko/e-mail'),
                    ], $paging),
                    'responses' => ['200' => $ok('Strona zamówień', 'OrderPage')] + $common]],
                '/v1/orders/{id}' => ['get' => ['operationId' => 'getOrder', 'summary' => 'Szczegóły zamówienia (orders:read; dane klienta z customers:read)',
                    'parameters' => [$id('id', 'id zamówienia')],
                    'responses' => ['200' => $ok('Zamówienie', 'Order'), '404' => $err] + $common]],
                '/v1/orders/{id}/status' => ['post' => ['operationId' => 'setOrderStatus',
                    'summary' => 'Zmień status (orders:write) - uruchamia automatyzacje i synchronizację z kanałem',
                    'parameters' => [$id('id', 'id zamówienia')],
                    'requestBody' => $body(['status' => ['type' => 'string']], ['status']),
                    'responses' => ['200' => ['description' => 'Zmieniono'], '404' => $err, '422' => $err] + $common]],
                '/v1/orders/{id}/planned-ship-date' => ['put' => ['operationId' => 'setPlannedShipDate', 'summary' => 'Planowana data nadania (orders:write)',
                    'parameters' => [$id('id', 'id zamówienia')],
                    'requestBody' => $body(['date' => ['type' => ['string', 'null'], 'description' => 'RRRR-MM-DD albo null']]),
                    'responses' => ['200' => ['description' => 'Zapisano'], '404' => $err, '422' => $err] + $common]],
                '/v1/products' => ['get' => ['operationId' => 'listProducts', 'summary' => 'Produkty i stany (products:read)',
                    'parameters' => array_merge([$q('search', 'fragment SKU lub nazwy'), $q('sku', 'dokładne SKU'),
                        $q('low_stock', '1 = tylko niski stan', ['type' => 'integer'])], $paging),
                    'responses' => ['200' => $ok('Strona produktów', 'ProductPage')] + $common]],
                '/v1/products/{id}' => [
                    'get' => ['operationId' => 'getProduct', 'summary' => 'Produkt (products:read)', 'parameters' => [$id('id', 'id produktu')],
                        'responses' => ['200' => $ok('Produkt', 'Product'), '404' => $err] + $common],
                    'patch' => ['operationId' => 'updateProduct', 'summary' => 'Zmień stan lub cenę (products:write)', 'parameters' => [$id('id', 'id produktu')],
                        'requestBody' => $body(['stock' => ['type' => 'integer', 'minimum' => 0], 'stock_delta' => ['type' => 'integer'],
                            'price' => ['type' => ['number', 'null'], 'minimum' => 0]]),
                        'responses' => ['200' => $ok('Produkt po zmianie', 'Product'), '404' => $err, '422' => $err] + $common],
                ],
            ],
            'components' => [
                'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']],
                'schemas' => [
                    'Error' => ['type' => 'object', 'properties' => ['error' => ['type' => 'string'], 'message' => ['type' => 'string']]],
                    'OrderSummary' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'], 'number' => ['type' => 'string'], 'shop_number' => ['type' => 'string'],
                        'status' => ['type' => 'string'], 'status_label' => ['type' => 'string'], 'lifecycle' => ['type' => 'string'],
                        'channel' => ['type' => ['object', 'null']], 'created_at' => ['type' => ['string', 'null']],
                        'total' => ['type' => 'number'], 'currency' => ['type' => 'string'], 'items_count' => ['type' => 'integer'],
                        'delivery_method' => ['type' => 'string'], 'planned_ship_date' => ['type' => ['string', 'null']],
                        'customer_name' => ['type' => 'string', 'description' => 'tylko z customers:read'],
                    ]],
                    'Order' => ['allOf' => [['$ref' => '#/components/schemas/OrderSummary'], ['type' => 'object', 'properties' => [
                        'items' => ['type' => 'array', 'items' => ['type' => 'object']], 'shipments' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'delivery' => ['type' => 'object'], 'customer' => ['type' => 'object', 'description' => 'tylko z customers:read'],
                    ]]]],
                    'OrderPage' => ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/OrderSummary']],
                        'page' => ['type' => 'integer'], 'limit' => ['type' => 'integer'], 'total' => ['type' => 'integer'], 'has_more' => ['type' => 'boolean']]],
                    'Product' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'], 'sku' => ['type' => 'string'], 'name' => ['type' => 'string'],
                        'stock' => ['type' => ['integer', 'null']], 'actual_stock' => ['type' => ['integer', 'null']],
                        'min_stock' => ['type' => ['integer', 'null']], 'price' => ['type' => ['number', 'null']],
                        'ean' => ['type' => ['string', 'null']], 'categories' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ]],
                    'ProductPage' => ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Product']],
                        'page' => ['type' => 'integer'], 'limit' => ['type' => 'integer'], 'total' => ['type' => 'integer'], 'has_more' => ['type' => 'boolean']]],
                ],
            ],
        ];
    }
}
