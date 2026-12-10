<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// API dla agentów AI (REST /api/v1 + MCP /api/mcp) i strona System → Klucze API.
// Prawdziwe public/api/index.php i public/admin/api_keys.php na SQLite pod wbudowanym serwerem PHP.
$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'Pase\\')) { require $root . '/src/' . str_replace('\\', '/', substr($class, 5)) . '.php'; }
});
use Pase\Api\ApiKeys;
use Pase\Api\Http;

$checks = 0;
function ok(bool $condition, string $name): void { global $checks; if (!$condition) { throw new RuntimeException('FAIL: ' . $name); } ++$checks; echo "OK: {$name}\n"; }
function client(): CurlHandle {
    $h = curl_init();
    curl_setopt_array($h, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '', CURLOPT_HEADER => true]);
    return $h;
}
function request(CurlHandle $h, string $path, ?array $data = null, array $headers = []): array {
    global $base;
    curl_setopt($h, CURLOPT_URL, $base . $path);
    curl_setopt($h, CURLOPT_CUSTOMREQUEST, null);
    curl_setopt($h, CURLOPT_HTTPGET, true);
    if ($data !== null) { curl_setopt($h, CURLOPT_POST, true); curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($data)); }
    curl_setopt($h, CURLOPT_HTTPHEADER, $headers);
    $res = curl_exec($h);
    if ($res === false) { throw new RuntimeException(curl_error($h)); }
    $len = curl_getinfo($h, CURLINFO_HEADER_SIZE);
    return ['status' => curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'headers' => substr($res, 0, $len), 'body' => substr($res, $len)];
}
/** Wywołanie API z kluczem: GET, albo metoda + JSON. */
function api(string $method, string $path, ?string $token, mixed $json = null, array $extra = []): array {
    global $base;
    $h = curl_init($base . 'api/index.php/' . ltrim($path, '/'));
    $headers = $extra;
    if ($token !== null) { $headers[] = 'Authorization: Bearer ' . $token; }
    if ($json !== null) { $headers[] = 'Content-Type: application/json'; }
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '', CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => true]);
    if ($json !== null) { curl_setopt($h, CURLOPT_POSTFIELDS, is_string($json) ? $json : json_encode($json)); }
    $res = curl_exec($h);
    if ($res === false) { throw new RuntimeException(curl_error($h)); }
    $len = curl_getinfo($h, CURLINFO_HEADER_SIZE);
    $body = substr($res, $len);
    return ['status' => curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'headers' => substr($res, 0, $len), 'body' => $body, 'json' => json_decode($body, true)];
}
function mcp(?string $token, string $method, array $params = [], int|string|null $id = 1): array {
    $msg = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params];
    if ($id !== null) { $msg['id'] = $id; }
    return api('POST', 'mcp', $token, $msg, ['Accept: application/json, text/event-stream', 'MCP-Protocol-Version: 2025-06-18']);
}
function csrfOf(string $body): string { preg_match('/name="csrf" value="([a-f0-9]+)"/', $body, $m); return $m[1] ?? ''; }
function login(string $user): CurlHandle {
    $h = client();
    $page = request($h, 'admin/login.php');
    $r = request($h, 'admin/login.php', ['csrf' => csrfOf($page['body']), 'username' => $user, 'password' => 'Only-Test-Password-42']);
    if (!in_array($r['status'], [302, 303], true)) { throw new RuntimeException('Login failed for ' . $user); }
    return $h;
}

// --- Bez serwera: zakresy, adresy IP, trasy ---
ok(ApiKeys::cleanScopes(['orders:write', 'nope', 'customers:read']) === ['orders:read', 'customers:read', 'orders:write'],
    'Scopes: unknown dropped, write and customer data imply read');
ok(ApiKeys::cleanScopes(['products:write']) === ['products:read', 'products:write'], 'Scopes: product write implies product read');
ok(ApiKeys::ipAllowed('203.0.113.7', ['203.0.113.0/24']) && !ApiKeys::ipAllowed('203.0.114.7', ['203.0.113.0/24'])
    && ApiKeys::ipAllowed('2001:db8::5', ['2001:db8::/32']) && ApiKeys::ipAllowed('1.2.3.4', []) && !ApiKeys::ipAllowed('1.2.3.4', ['1.2.3.5']),
    'IP allowlist: single address, IPv4/IPv6 networks, empty = anywhere');
$threw = false;
try { ApiKeys::parseIps('1.2.3.4, nonsense'); } catch (InvalidArgumentException) { $threw = true; }
ok($threw && ApiKeys::parseIps(" 1.2.3.4\n10.0.0.0/8 ") === ['1.2.3.4', '10.0.0.0/8'], 'IP list parsed, garbage rejected');
ok(Http::route(['REQUEST_URI' => '/pase/public/api/v1/orders/12?x=1', 'SCRIPT_NAME' => '/pase/public/api/index.php'], []) === 'v1/orders/12'
    && Http::route(['PATH_INFO' => '/v1/me'], []) === 'v1/me' && Http::route([], ['route' => 'mcp']) === 'mcp',
    'Route from pretty URL (rewrite), PATH_INFO or ?route=');

$help = require $root . '/public/admin/help_content.php';
ok(isset($help['api']) && str_contains($help['api']['body'], '/api/mcp') && str_contains($help['api']['body'], 'products:write'),
    'Knowledge base has the API article (MCP address, scopes)');

$temp = sys_get_temp_dir() . '/crm-api-http-' . bin2hex(random_bytes(6));
foreach (['public/admin', 'public/api', 'config', 'storage/security', 'lang'] as $d) { mkdir("$temp/$d", 0700, true); }
$process = null;
try {
    file_put_contents("$temp/.env", "TOTP_REQUIRE_ADMIN=0\n");
    foreach (['auth.php', 'login.php', 'api_keys.php', 'header.php', 'nav.php', '_nav_style.php', 'footer.php'] as $f) {
        copy("$root/public/admin/$f", "$temp/public/admin/$f");
    }
    copy("$root/public/api/index.php", "$temp/public/api/index.php");
    foreach (glob("$root/lang/*.php") as $f) { copy($f, "$temp/lang/" . basename($f)); }
    file_put_contents("$temp/public/admin/bootstrap_admin.php", '<?php \Pase\Support\PagePermissions::migrate($pdo);');
    $boot = '<?php if (!defined("PASE_ROOT")) { define("PASE_ROOT", ' . var_export($temp, true) . ');'
        . 'spl_autoload_register(static function($c) { if (str_starts_with($c, "Pase\\\\")) require ' . var_export("$root/src/", true)
        . ' . str_replace("\\\\", "/", substr($c, 5)) . ".php"; });'
        . '\Pase\Support\Env::load(PASE_ROOT . "/.env");'
        . 'if (!function_exists("t")) { function t($k, $v = []) { return \Pase\Support\I18n::t($k, $v); } } }'
        . 'return ["db" => [], "allegro" => []];';
    file_put_contents("$temp/config/config.php", $boot);
    file_put_contents("$temp/config/database.php", '<?php return static fn($db) => new PDO("sqlite:" . PASE_ROOT . "/test.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);');
    file_put_contents("$temp/public/admin/db_admin.php", '<?php $config = require dirname(__DIR__, 2) . "/config/config.php"; $pdo = (require PASE_ROOT . "/config/database.php")($config["db"]);');

    $pdo = new PDO("sqlite:$temp/test.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE admin_users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, role TEXT, password_hash TEXT, is_active INTEGER, session_version INTEGER, totp_secret TEXT, totp_last_step INTEGER DEFAULT -1, totp_recovery_hashes TEXT, last_login TEXT, totp_required INTEGER NOT NULL DEFAULT 0, email TEXT)');
    $ins = $pdo->prepare('INSERT INTO admin_users (id,username,display_name,role,password_hash,is_active,session_version) VALUES (?,?,?,?,?,1,1)');
    foreach ([1 => ['boss', 'Adam', 'admin'], 2 => ['ola', 'Ola', 'editor']] as $id => [$u, $n, $role]) {
        $ins->execute([$id, $u, $n, $role, password_hash('Only-Test-Password-42', PASSWORD_DEFAULT)]);
    }
    \Pase\Support\PagePermissions::migrate($pdo);
    \Pase\Services\AuditTrail::migrate($pdo);
    $pdo->exec('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
    $pdo->exec('CREATE TABLE order_statuses (id INTEGER PRIMARY KEY, status_key TEXT, label TEXT, color TEXT, position INTEGER)');
    $pdo->exec("INSERT INTO order_statuses (status_key,label,color,position) VALUES ('new','Nowe','#888',1),('processing','W realizacji','#c28',2),('shipped','Wysłane','#2f8',3)");
    $pdo->exec('CREATE TABLE integration_accounts (id INTEGER PRIMARY KEY, type TEXT, name TEXT, is_active INTEGER, config TEXT)');
    $pdo->exec("INSERT INTO integration_accounts VALUES (1, 'woocommerce', 'Sklep', 1, '{}')");
    $pdo->exec('CREATE TABLE automation_rules (id INTEGER PRIMARY KEY, name TEXT, event TEXT, is_active INT, priority INT, conditions TEXT, actions TEXT, condition_match TEXT)');
    $pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, sku TEXT, name TEXT, pase_stock INTEGER, pase_price REAL, actual_stock INTEGER, min_stock INTEGER,
        ean TEXT, categories TEXT, is_virtual INTEGER DEFAULT 0, source_integration_id INTEGER, woo_product_id INTEGER, woo_variation_id INTEGER, updated_at TEXT)');
    $pdo->exec("INSERT INTO products (id, sku, name, pase_stock, pase_price, min_stock, categories) VALUES
        (1, 'GB-1L', 'GINGERBREAD 1l', 5, 49.9, 2, '[\"Świece\"]'), (2, 'MW-1L', 'MULLED WINE 1l', 1, 39.9, 3, NULL)");
    $pdo->exec("CREATE TABLE woo_orders (id INTEGER PRIMARY KEY, woo_order_id INTEGER UNIQUE, integration_id INTEGER, pase_number INTEGER, order_number TEXT, status TEXT,
        pase_status TEXT, currency TEXT, total REAL, customer_name TEXT, customer_email TEXT, date_created TEXT, imported_at TEXT, updated_at TEXT,
        lifecycle TEXT DEFAULT 'active', payload TEXT, local_items TEXT NULL, local_edited_at TEXT NULL, local_billing_email TEXT NULL,
        local_billing_phone TEXT NULL, local_invoice TEXT NULL, local_pickup_point TEXT NULL, no_shipping INTEGER NULL, automations_done INTEGER DEFAULT 0, internal_status TEXT NULL)");
    $pdo->exec('CREATE TABLE shipments (id INTEGER PRIMARY KEY, woo_order_id INTEGER, courier_code TEXT, waybill_no TEXT, status TEXT, tracking_status TEXT, created_at TEXT)');
    \Pase\Services\OrderMerge::migrate($pdo);
    \Pase\Services\PlannedShipDate::migrate($pdo);
    $payload = json_encode(['billing' => ['first_name' => 'Anna', 'last_name' => 'Kowalska', 'email' => 'anna@example.com', 'phone' => '500100200',
        'address_1' => 'Lipowa 1', 'postcode' => '00-001', 'city' => 'Warszawa'], 'customer_note' => 'Proszę o szybką wysyłkę',
        'payment_method_title' => 'Blik', 'shipping_lines' => [['method_title' => 'Kurier InPost']],
        'line_items' => [['sku' => 'GB-1L', 'name' => 'GINGERBREAD 1l', 'quantity' => 2, 'price' => 49.9, 'total' => '99.80']]]);
    $o = $pdo->prepare('INSERT INTO woo_orders (woo_order_id, integration_id, pase_number, order_number, status, pase_status, currency, total, customer_name, customer_email, date_created, updated_at, payload)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    // Bez integracji (integration_id NULL) - zmiana statusu zostaje w CRM, test nie łączy się ze sklepem.
    $o->execute([501, null, 721, '501', 'processing', 'processing', 'PLN', 114.8, 'Anna Kowalska', 'anna@example.com', '2026-12-09 10:00:00', '2026-12-09 10:00:00', $payload]);
    $o->execute([502, null, 722, '502', 'processing', 'new', 'PLN', 39.9, 'Jan Nowak', 'jan@example.com', '2026-12-10 09:00:00', '2026-12-10 09:00:00', $payload]);
    $pdo->exec("INSERT INTO shipments (woo_order_id, courier_code, waybill_no, status, tracking_status, created_at) VALUES (501, 'InPost', '6209991', 'created', 'in_transit', '2026-12-09 12:00:00')");

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false); fclose($socket);
    $base = 'http://' . $address . '/';
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', $address, '-t', "$temp/public"],
        [0 => ['pipe', 'r'], 1 => ['file', "$temp/server.log", 'a'], 2 => ['file', "$temp/server.log", 'a']], $pipes);
    fclose($pipes[0]);
    for ($i = 0; $i < 100; ++$i) { $p = @stream_socket_client('tcp://' . $address, $e1, $e2, 0.1); if ($p) { fclose($p); break; } usleep(10000); }

    // --- Domyślnie wyłączone ---
    $r = api('GET', 'v1/me', null);
    ok($r['status'] === 404 && ($r['json']['error'] ?? '') === 'api_disabled', 'API is off until an administrator turns it on');

    // --- Panel: włączenie z hasłem, nowy klucz pokazany raz ---
    $ola = login('ola');
    ok(request($ola, 'admin/api_keys.php')['status'] === 403, 'Editor cannot open API keys page');
    $boss = login('boss');
    $page = request($boss, 'admin/api_keys.php');
    ok($page['status'] === 200 && str_contains($page['body'], 'API wyłączone') && str_contains($page['body'], '/api/mcp'), 'Admin sees page with MCP address, API off');
    request($boss, 'admin/api_keys.php', ['csrf' => csrfOf($page['body']), 'action' => 'toggle', 'on' => '1', 'confirm_password' => 'wrong']);
    ok(!ApiKeys::enabled($pdo), 'Wrong password does not turn the API on');
    $page = request($boss, 'admin/api_keys.php');
    request($boss, 'admin/api_keys.php', ['csrf' => csrfOf($page['body']), 'action' => 'toggle', 'on' => '1', 'confirm_password' => 'Only-Test-Password-42']);
    ok(ApiKeys::enabled($pdo), 'Password turns the API on');
    $page = request($boss, 'admin/api_keys.php');
    request($boss, 'admin/api_keys.php', ['csrf' => csrfOf($page['body']), 'action' => 'create', 'name' => 'Muse (odczyt)', 'user_id' => '1',
        'scopes' => ['orders:read', 'products:read'], 'expires_at' => '', 'allowed_ips' => '', 'confirm_password' => 'Only-Test-Password-42']);
    $page = request($boss, 'admin/api_keys.php');
    ok((bool) preg_match('/id="ak-token">(vls_[a-f0-9]{48})</', $page['body'], $m), 'New key shown once after creation');
    $readKey = $m[1];
    ok(!str_contains(request($boss, 'admin/api_keys.php')['body'], $readKey), 'Key is not shown again');
    $stored = $pdo->query('SELECT * FROM api_keys')->fetch();
    ok($stored['token_hash'] === hash('sha256', $readKey) && !str_contains(json_encode($stored), substr($readKey, 12)), 'Database keeps only a hash and prefix');

    $keys = new ApiKeys($pdo);
    $full = $keys->create('Muse', 1, array_keys(ApiKeys::SCOPES), null, [], 1)['token'];

    // --- Uwierzytelnianie ---
    ok(api('GET', 'v1/me', null)['status'] === 401, 'No key -> 401');
    ok(api('GET', 'v1/me', 'vls_' . str_repeat('0', 48))['json']['error'] === 'invalid_key', 'Unknown key -> 401');
    ok(api('GET', 'v1/me?key=' . $readKey, null)['status'] === 401, 'Key in URL is ignored (never logged in address)');
    $r = api('GET', 'v1/me', null, null, ['X-Api-Key: ' . $readKey]);
    ok($r['status'] === 200 && $r['json']['key']['scopes'] === ['orders:read', 'products:read'] && $r['json']['acts_as'] === 'boss', 'X-Api-Key header works, scopes listed');
    ok(api('GET', 'v1/openapi.json', null)['json']['paths']['/v1/orders']['get']['operationId'] === 'listOrders', 'OpenAPI description available');
    ok(api('GET', 'v1/nothing', $readKey)['status'] === 404, 'Unknown route -> 404');

    // --- Zamówienia: odczyt bez danych klientów ---
    $r = api('GET', 'v1/orders', $readKey);
    ok($r['status'] === 200 && $r['json']['total'] === 2 && $r['json']['data'][0]['id'] === 502 && !isset($r['json']['data'][0]['customer_name']),
        'Orders listed newest first, no customer name without customers:read');
    ok(api('GET', 'v1/orders?status=processing', $readKey)['json']['total'] === 1, 'Status filter');
    ok(api('GET', 'v1/orders?search=%23721', $readKey)['json']['data'][0]['id'] === 501, 'Search by CRM number');
    ok(api('GET', 'v1/orders?search=Kowalska', $readKey)['json']['total'] === 0, 'Name search needs customers:read');
    $r = api('GET', 'v1/orders/501', $readKey);
    ok($r['json']['number'] === '#721' && $r['json']['items'][0]['sku'] === 'GB-1L' && $r['json']['shipments'][0]['tracking_number'] === '6209991'
        && $r['json']['delivery']['method'] === 'Kurier InPost' && !isset($r['json']['customer']) && !str_contains($r['body'], 'anna@example.com'),
        'Order detail: items, shipment, delivery - and no personal data');
    $r = api('GET', 'v1/orders/501', $full);
    ok($r['json']['customer']['email'] === 'anna@example.com' && $r['json']['customer']['note'] === 'Proszę o szybką wysyłkę', 'customers:read adds customer data');
    ok(api('GET', 'v1/orders/999', $full)['status'] === 404, 'Missing order -> 404');
    ok(api('GET', 'v1/statuses', $readKey)['json']['data'][2]['key'] === 'shipped', 'Statuses listed');

    // --- Zapis: osobny zakres ---
    $r = api('POST', 'v1/orders/501/status', $readKey, ['status' => 'shipped']);
    ok($r['status'] === 403 && $r['json']['error'] === 'insufficient_scope', 'Read-only key cannot change status');
    ok($pdo->query('SELECT pase_status FROM woo_orders WHERE woo_order_id = 501')->fetchColumn() === 'processing', 'Status unchanged after refused write');
    ok(api('POST', 'v1/orders/501/status', $full, ['status' => 'teleported'])['status'] === 422, 'Unknown status -> 422');
    $r = api('POST', 'v1/orders/501/status', $full, ['status' => 'shipped']);
    ok($r['status'] === 200 && $r['json']['order']['status'] === 'shipped', 'Write key changes status');
    $audit = $pdo->query("SELECT actor_id, actor_name FROM audit_events WHERE order_id = 501 AND action = 'order.status_changed'")->fetch();
    ok((int) $audit['actor_id'] === 1 && $audit['actor_name'] === 'API: Muse', 'Order history shows the change as „API: Muse”');
    $r = api('PUT', 'v1/orders/502/planned-ship-date', $full, ['date' => '2026-12-12']);
    ok($r['json']['order']['planned_ship_date'] === '2026-12-12', 'Planned ship date set');
    ok(api('PUT', 'v1/orders/502/planned-ship-date', $full, ['date' => 'jutro'])['status'] === 422, 'Bad date -> 422');
    ok(api('POST', 'v1/orders/501/status', $full, '{broken')['status'] === 400, 'Broken JSON -> 400');

    // --- Produkty ---
    $r = api('GET', 'v1/products?low_stock=1', $readKey);
    ok($r['json']['total'] === 1 && $r['json']['data'][0]['sku'] === 'MW-1L', 'Low stock filter uses product minimum');
    ok(api('GET', 'v1/products?sku=GB-1L', $readKey)['json']['data'][0]['categories'] === ['Świece'], 'Product by SKU with categories');
    ok(api('PATCH', 'v1/products/1', $readKey, ['stock' => 9])['status'] === 403, 'Read-only key cannot change stock');
    ok(api('PATCH', 'v1/products/1', $full, ['stock_delta' => -2])['json']['stock'] === 3, 'Stock delta applied');
    ok(api('PATCH', 'v1/products/1', $full, ['stock_delta' => -10])['json']['stock'] === 0, 'Stock never below zero');
    $r = api('PATCH', 'v1/products/1', $full, ['stock' => 12, 'price' => 52.5]);
    ok($r['json']['stock'] === 12 && $r['json']['price'] === 52.5, 'Stock and price set');
    ok(api('PATCH', 'v1/products/1', $full, ['stock' => 'dużo'])['status'] === 422 && api('PATCH', 'v1/products/1', $full, [])['status'] === 422, 'Bad stock / nothing -> 422');

    // --- MCP ---
    $r = mcp($readKey, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'muse', 'version' => '1']]);
    ok($r['status'] === 200 && $r['json']['result']['protocolVersion'] === '2025-06-18' && isset($r['json']['result']['capabilities']['tools']), 'MCP initialize');
    ok(mcp($readKey, 'notifications/initialized', [], null)['status'] === 202, 'MCP notification -> 202');
    $names = array_column(mcp($readKey, 'tools/list')['json']['result']['tools'], 'name');
    ok(in_array('list_orders', $names, true) && !in_array('set_order_status', $names, true) && !in_array('update_product', $names, true),
        'Read-only key sees only read tools');
    $names = array_column(mcp($full, 'tools/list')['json']['result']['tools'], 'name');
    ok(in_array('set_order_status', $names, true) && in_array('update_product', $names, true), 'Write key sees write tools');
    $r = mcp($readKey, 'tools/call', ['name' => 'set_order_status', 'arguments' => ['order_id' => 502, 'status' => 'shipped']]);
    ok(($r['json']['result']['isError'] ?? false) === true && $pdo->query('SELECT pase_status FROM woo_orders WHERE woo_order_id = 502')->fetchColumn() === 'new',
        'Hidden write tool still refused when called directly');
    $r = mcp($full, 'tools/call', ['name' => 'get_order', 'arguments' => ['order_id' => 501]]);
    ok($r['json']['result']['structuredContent']['status'] === 'shipped' && str_contains($r['json']['result']['content'][0]['text'], '"#721"'), 'MCP get_order');
    $r = mcp($full, 'tools/call', ['name' => 'update_product', 'arguments' => ['product_id' => 2, 'stock' => 7]]);
    ok($r['json']['result']['structuredContent']['stock'] === 7, 'MCP update_product');
    ok(mcp($full, 'nope/nope')['json']['error']['code'] === -32601, 'MCP unknown method');
    ok(api('GET', 'mcp', $full)['status'] === 405, 'MCP GET (server stream) not offered');
    ok(mcp(null, 'tools/list')['status'] === 401, 'MCP needs a key');

    // --- Dziennik ---
    $log = $pdo->query('SELECT * FROM api_log ORDER BY id')->fetchAll();
    $routes = array_column($log, 'route');
    ok(in_array('POST v1/orders/501/status', $routes, true) && in_array('MCP tools/call update_product', $routes, true), 'Calls are logged with route / tool');
    $summaries = implode("\n", array_column($log, 'summary'));
    ok(str_contains($summaries, 'zamówienie 501: status processing → shipped') && str_contains($summaries, 'produkt GB-1L: stan 5 → 3'), 'Log says what changed');
    ok(!str_contains(json_encode($log), $readKey) && !str_contains(json_encode($log), 'anna@example.com'), 'Log has no keys and no customer data');
    $page = request($boss, 'admin/api_keys.php');
    ok(str_contains($page['body'], 'help.php?a=api') && str_contains($page['body'], 'MCP tools/call update_product') && str_contains($page['body'], 'Muse (odczyt)'), 'Page shows keys and the call log');

    // --- Odwołanie, ważność, konto, IP ---
    $readId = (int) $stored['id'];
    $page = request($boss, 'admin/api_keys.php');
    request($boss, 'admin/api_keys.php', ['csrf' => csrfOf($page['body']), 'action' => 'revoke', 'id' => (string) $readId]);
    ok(api('GET', 'v1/me', $readKey)['json']['error'] === 'key_revoked', 'Revoked key stops working at once');
    $exp = $keys->create('Stary', 1, ['orders:read'], null, [], 1);
    $pdo->exec("UPDATE api_keys SET expires_at = '2020-01-01 00:00:00' WHERE id = " . $exp['id']);
    ok(api('GET', 'v1/me', $exp['token'])['json']['error'] === 'key_expired', 'Expired key refused');
    $olaKey = $keys->create('Ola', 2, ['orders:read'], null, [], 1)['token'];
    ok(api('GET', 'v1/me', $olaKey)['status'] === 200, 'Key of another account works');
    $pdo->exec('UPDATE admin_users SET is_active = 0 WHERE id = 2');
    ok(api('GET', 'v1/me', $olaKey)['json']['error'] === 'owner_inactive', 'Deactivated account disables its keys');
    $ipKey = $keys->create('Z IP', 1, ['orders:read'], null, ['10.1.2.3'], 1)['token'];
    ok(api('GET', 'v1/me', $ipKey)['json']['error'] === 'ip_not_allowed', 'IP allowlist enforced');

    // --- Limity ---
    $writes = 0;
    for ($i = 0; $i < ApiKeys::LIMIT_WRITE[0] + 1; ++$i) {
        $r = api('PATCH', 'v1/products/2', $full, ['stock' => 7]);
        if ($r['status'] === 429) { break; }
        ++$writes;
    }
    // Wcześniejsze zapisy tym kluczem w tej minucie też się liczą.
    ok($r['status'] === 429 && str_contains($r['headers'], 'Retry-After') && $writes < ApiKeys::LIMIT_WRITE[0], 'Write limit per key (' . ApiKeys::LIMIT_WRITE[0] . '/min)');
    ok(api('GET', 'v1/orders/501', $full)['status'] === 200, 'Reads still allowed after write limit');
    for ($i = 0; $i < ApiKeys::LIMIT_BAD_AUTH[0]; ++$i) { $r = api('GET', 'v1/me', 'vls_' . str_repeat('1', 48)); }
    $r = api('GET', 'v1/me', 'vls_' . str_repeat('1', 48));
    ok($r['status'] === 429, 'Guessing keys gets the address blocked');

    // --- Twarde wyłączenie w .env ---
    file_put_contents("$temp/.env", "TOTP_REQUIRE_ADMIN=0\nAPI_FORCE_OFF=1\n");
    ok(api('GET', 'v1/me', $full)['json']['error'] === 'api_disabled', 'API_FORCE_OFF=1 in .env wins over the panel');
    ok(str_contains(request($boss, 'admin/api_keys.php')['body'], 'Wyłączone w .env'), 'Page says it is switched off in .env');

    $warnings = preg_grep('/PHP (Warning|Fatal|Parse|Deprecated|Notice)/', file("$temp/server.log") ?: []);
    ok($warnings === [], 'No PHP warnings in the server log' . ($warnings ? ': ' . implode('', $warnings) : ''));
    echo "\nAll {$checks} API checks passed.\n";
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    if (getenv('KEEP_TEMP')) { echo "temp: $temp\n"; } else { exec('rm -rf ' . escapeshellarg($temp)); }
}
