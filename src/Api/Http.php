<?php
declare(strict_types=1);

namespace Pase\Api;

use PDO;
use Pase\Support\RateLimiter;

/**
 * Wejście HTTP API (public/api/index.php): trasy REST /v1/... i serwer MCP /mcp.
 * Kolejność: API włączone? → limit złych prób z IP → klucz → limit klucza → trasa → dziennik.
 */
final class Http
{
    private const MAX_BODY = 65536;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $limiterDir,
        private readonly array $allegroConfig = []
    ) {}

    /**
     * @param array<string,mixed> $server $_SERVER
     * @param array<string,mixed> $get $_GET
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public function handle(array $server, array $get, string $raw): array
    {
        $this->started = microtime(true);
        $this->keyId = null;
        $this->summary = null;
        $this->lastStatus = null;
        $res = $this->inner($server, $get, $raw);
        if ($this->keyId !== null) {
            (new ApiKeys($this->pdo))->log($this->keyId, strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')), $this->logRoute,
                $this->lastStatus ?? $res['status'], $this->summary, (string) ($server['REMOTE_ADDR'] ?? ''), self::ms($this->started));
        }
        return $res;
    }

    private float $started = 0.0;
    private ?int $keyId = null;
    private ?string $summary = null;
    private string $logRoute = '';

    private function inner(array $server, array $get, string $raw): array
    {
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $route = self::route($server, $get);
        $ip = (string) ($server['REMOTE_ADDR'] ?? '');
        $keys = new ApiKeys($this->pdo);
        $this->logRoute = $method . ' ' . ($route === '' ? '/' : $route);

        try {
            ApiKeys::migrate($this->pdo);
            if (!ApiKeys::enabled($this->pdo)) {
                return self::json(404, ['error' => 'api_disabled', 'message' => 'API jest wyłączone. Administrator włącza je w System → Klucze API.']);
            }
            if ($method === 'OPTIONS') {
                return ['status' => 204, 'headers' => ['Allow' => 'GET, POST, PUT, PATCH, OPTIONS'], 'body' => ''];
            }
            if ($route === 'v1/openapi.json' && $method === 'GET') {
                return self::json(200, OpenApi::spec($this->baseUrl($server)));
            }
            if ($route === '' || $route === 'v1') {
                return self::json(200, ['name' => \Pase\Support\AppVersion::brand() . ' API', 'openapi' => 'v1/openapi.json', 'mcp' => 'mcp',
                    'auth' => 'Authorization: Bearer <klucz z System → Klucze API>']);
            }

            $limiter = new RateLimiter($this->limiterDir . '/api.json');
            $token = ApiKeys::tokenFromRequest($server);
            if ($token === '') {
                return self::json(401, ['error' => 'missing_key', 'message' => 'Brak klucza. Wyślij nagłówek Authorization: Bearer <klucz>.'],
                    ['WWW-Authenticate' => 'Bearer realm="api"']);
            }
            $auth = $keys->authenticate($token, $ip);
            if ($auth['key'] === null) {
                // Złe klucze liczymy per IP - zgadywanie kluczy kończy się blokadą.
                if (!$limiter->consume(['bad:' . $ip => ApiKeys::LIMIT_BAD_AUTH])) {
                    return self::json(429, ['error' => 'too_many_attempts', 'message' => 'Za dużo nieudanych prób. Spróbuj za kwadrans.'], ['Retry-After' => '900']);
                }
                $keys->log(null, $method, $this->logRoute, 401, $auth['error'], $ip, self::ms($this->started));
                return self::json(401, ['error' => $auth['error'], 'message' => self::authMessage((string) $auth['error'])],
                    ['WWW-Authenticate' => 'Bearer realm="api", error="invalid_token"']);
            }
            $key = $auth['key'];
            $this->keyId = (int) $key['id'];
            if (!$limiter->consume(['key:' . $this->keyId => ApiKeys::LIMIT_READ])) {
                throw new ApiError(429, 'rate_limited', 'Limit ' . ApiKeys::LIMIT_READ[0] . ' zapytań na minutę. Zwolnij.');
            }
            $writeGate = function () use ($limiter): void {
                if (!$limiter->consume(['write:' . $this->keyId => ApiKeys::LIMIT_WRITE])) {
                    throw new ApiError(429, 'rate_limited', 'Limit ' . ApiKeys::LIMIT_WRITE[0] . ' zmian na minutę. Zwolnij.');
                }
            };
            // Historia zmian zamówienia (AuditTrail) zapisuje, kto zmienił: konto klucza z dopiskiem „API”.
            $_SESSION['pase_user_id'] = (int) $key['user_id'];
            $_SESSION['pase_username'] = 'API: ' . $key['name'];

            $api = new ApiService($this->pdo, $key, $this->allegroConfig, $writeGate);
            if (strlen($raw) > self::MAX_BODY) {
                throw new ApiError(413, 'body_too_large', 'Treść żądania jest za duża.');
            }
            if ($route === 'mcp') {
                [$res, $this->logRoute] = $this->mcp($api, $method, $raw, $this->logRoute);
                $this->summary = $api->summary;
                return $res;
            }
            $body = [];
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                $body = $raw === '' ? [] : json_decode($raw, true);
                if (!is_array($body)) {
                    throw new ApiError(400, 'invalid_json', 'Treść żądania musi być obiektem JSON.');
                }
            }
            $data = $this->rest($api, $method, $route, $get, $body);
            $this->summary = $api->summary;
            return self::json(200, $data);
        } catch (ApiError $e) {
            $this->summary = $e->errorCode;
            $res = self::json($e->status, ['error' => $e->errorCode, 'message' => $e->getMessage()],
                $e->status === 429 ? ['Retry-After' => '60'] : []);
            return $res;
        } catch (\Throwable $e) {
            \Pase\Support\Logger::warn('API: błąd - ' . $e->getMessage(), ['route' => $this->logRoute]);
            $this->summary = 'server_error';
            return self::json(500, ['error' => 'server_error', 'message' => 'Błąd serwera. Szczegóły w logu aplikacji.']);
        }
    }

    private ?int $lastStatus = null;

    /** @return array<string,mixed> */
    private function rest(ApiService $api, string $method, string $route, array $get, array $body): array
    {
        $p = explode('/', $route);
        if (($p[0] ?? '') !== 'v1') {
            throw new ApiError(404, 'not_found', 'Nieznana ścieżka.');
        }
        $seg = array_slice($p, 1);
        $isId = static fn(?string $s): bool => $s !== null && ctype_digit($s) && strlen($s) < 19;
        $data = match (true) {
            $seg === ['me'] && $method === 'GET' => $api->me(),
            $seg === ['statuses'] && $method === 'GET' => ['data' => $api->statuses()],
            $seg === ['orders'] && $method === 'GET' => $api->listOrders($get),
            count($seg) === 2 && $seg[0] === 'orders' && $isId($seg[1]) && $method === 'GET' => $api->getOrder((int) $seg[1]),
            count($seg) === 3 && $seg[0] === 'orders' && $isId($seg[1]) && $seg[2] === 'status' && in_array($method, ['POST', 'PUT', 'PATCH'], true)
                => $api->setOrderStatus((int) $seg[1], is_string($body['status'] ?? null) ? $body['status'] : ''),
            count($seg) === 3 && $seg[0] === 'orders' && $isId($seg[1]) && $seg[2] === 'planned-ship-date' && in_array($method, ['POST', 'PUT', 'PATCH'], true)
                => $api->setPlannedShipDate((int) $seg[1], is_string($body['date'] ?? null) && $body['date'] !== '' ? $body['date'] : null),
            $seg === ['products'] && $method === 'GET' => $api->listProducts($get),
            count($seg) === 2 && $seg[0] === 'products' && $isId($seg[1]) && $method === 'GET' => $api->getProduct((int) $seg[1]),
            count($seg) === 2 && $seg[0] === 'products' && $isId($seg[1]) && in_array($method, ['PATCH', 'POST', 'PUT'], true)
                => $api->updateProduct((int) $seg[1], array_intersect_key($body, ['stock' => 1, 'stock_delta' => 1, 'price' => 1])),
            default => throw new ApiError(404, 'not_found', 'Nieznana ścieżka albo metoda: ' . $method . ' /' . $route . '. Opis: GET /v1/openapi.json'),
        };
        return $data;
    }

    /** @return array{0:array{status:int,headers:array<string,string>,body:string},1:string} */
    private function mcp(ApiService $api, string $method, string $raw, string $logRoute): array
    {
        if ($method !== 'POST') {
            // Bez strumienia SSE od serwera (GET) - serwer nie wysyła nic sam z siebie.
            return [['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => ''], $logRoute];
        }
        $msg = json_decode($raw, true);
        if ($msg === null && trim($raw) !== 'null') {
            return [self::json(400, Mcp::error(null, -32700, 'Parse error')), 'MCP parse_error'];
        }
        $mcp = new Mcp($api);
        $res = $mcp->handle($msg);
        $label = 'MCP ' . (is_array($msg) ? (string) ($msg['method'] ?? '?') : '?') . ($mcp->lastTool !== null ? ' ' . $mcp->lastTool : '');
        if ($res === null) {
            return [['status' => 202, 'headers' => [], 'body' => ''], $label];
        }
        $this->lastStatus = isset($res['result']['isError']) && $res['result']['isError'] ? 422 : 200;
        return [self::json(200, $res), $label];
    }

    /** Ścieżka względem katalogu api/: PATH_INFO, ?route= albo REQUEST_URI (z regułą przepisywania w .htaccess). */
    public static function route(array $server, array $get): string
    {
        $path = (string) ($server['PATH_INFO'] ?? '');
        if ($path === '' && isset($get['route']) && is_string($get['route'])) {
            $path = $get['route'];
        }
        if ($path === '') {
            $uri = (string) parse_url((string) ($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            $dir = rtrim(str_replace('\\', '/', dirname((string) ($server['SCRIPT_NAME'] ?? ''))), '/');
            if ($dir !== '' && str_starts_with($uri, $dir . '/')) {
                $uri = substr($uri, strlen($dir) + 1);
            }
            $path = preg_replace('#^index\.php#', '', $uri) ?? '';
        }
        return trim(preg_replace('#/+#', '/', $path) ?? '', '/');
    }

    private function baseUrl(array $server): string
    {
        $https = (($server['HTTPS'] ?? '') !== '' && ($server['HTTPS'] ?? '') !== 'off') || ($server['SERVER_PORT'] ?? '') === '443';
        $base = rtrim((string) ((new \Pase\Repository\SettingsRepository($this->pdo))->get('APP_BASE_URL', '') ?: \Pase\Support\Env::get('APP_BASE_URL', '')), '/');
        if ($base !== '') {
            return $base . '/api';
        }
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($server['HTTP_HOST'] ?? 'localhost')) ?? 'localhost';
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($server['SCRIPT_NAME'] ?? '/api/index.php'))), '/');
        return ($https ? 'https' : 'http') . '://' . $host . $dir;
    }

    private static function authMessage(string $code): string
    {
        return match ($code) {
            'key_revoked' => 'Klucz został odwołany.',
            'key_expired' => 'Klucz wygasł.',
            'owner_inactive' => 'Konto, do którego należy klucz, jest wyłączone.',
            'ip_not_allowed' => 'Ten klucz nie działa z tego adresu IP.',
            default => 'Nieprawidłowy klucz.',
        };
    }

    private static function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    private static function json(int $status, mixed $data, array $headers = []): array
    {
        return ['status' => $status, 'headers' => $headers,
            'body' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)];
    }
}
