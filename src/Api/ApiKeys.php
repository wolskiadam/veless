<?php
declare(strict_types=1);

namespace Pase\Api;

use PDO;

/**
 * Klucze API dla zewnętrznych programów i agentów AI (np. Muse, Claude) - System → Klucze API.
 *
 * Zasady bezpieczeństwa:
 *  - API jest domyślnie WYŁĄCZONE. Włącza je administrator na stronie Klucze API (z hasłem),
 *    a API_FORCE_OFF=1 w .env wyłącza je twardo, niezależnie od panelu.
 *  - Klucz pokazujemy tylko raz, przy tworzeniu. W bazie jest jego początek (do rozpoznania na liście)
 *    i skrót SHA-256 - wyciek bazy nie daje działającego klucza.
 *  - Każdy klucz ma zakresy (SCOPES). Zapis jest osobnym zakresem, nadawanym świadomie.
 *  - Klucz należy do konta panelu: wyłączone albo usunięte konto = klucz przestaje działać.
 *  - Data ważności, odwołanie jednym kliknięciem, opcjonalna lista adresów IP.
 *  - Dziennik każdego wywołania (api_log) bez treści żądań i odpowiedzi.
 */
final class ApiKeys
{
    public const PREFIX = 'vls_';

    /** Zakres => [etykieta, opis, czy zapis]. */
    public const SCOPES = [
        'orders:read' => ['Zamówienia - odczyt', 'Lista i szczegóły zamówień, pozycje, dostawa, przesyłki, statusy (bez danych osobowych klienta).', false],
        'customers:read' => ['Dane klientów - odczyt', 'Imię i nazwisko, e-mail, telefon, adresy i uwagi kupującego w zamówieniach (RODO).', false],
        'orders:write' => ['Zamówienia - zapis', 'Zmiana statusu (uruchamia automatyzacje i synchronizację z kanałem sprzedaży) i planowanej daty nadania.', true],
        'products:read' => ['Produkty i magazyn - odczyt', 'Produkty, SKU, stany, ceny, minimalne stany.', false],
        'products:write' => ['Produkty i magazyn - zapis', 'Zmiana stanu i ceny produktu (wysyłane dalej do sklepów i Allegro).', true],
    ];

    /** Limity zapytań na klucz (liczba, sekundy). */
    public const LIMIT_READ = [120, 60];
    public const LIMIT_WRITE = [30, 60];
    /** Nieudane uwierzytelnienia z jednego IP. */
    public const LIMIT_BAD_AUTH = [20, 900];
    /** Ile dni trzymamy dziennik wywołań. */
    public const LOG_DAYS = 90;

    public function __construct(private readonly PDO $pdo) {}

    public static function migrate(PDO $pdo): void
    {
        // Tani test przy każdym żądaniu API: obie tabele już są -> nic do zrobienia.
        try {
            $pdo->query('SELECT 1 FROM api_keys LIMIT 1');
            $pdo->query('SELECT 1 FROM api_log LIMIT 1');
            return;
        } catch (\Throwable) {
            // brak tabel - tworzymy niżej
        }
        $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $bigId = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $engine = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $pdo->exec("CREATE TABLE IF NOT EXISTS api_keys (
            id $id,
            name VARCHAR(120) NOT NULL,
            user_id INT NOT NULL,
            scopes TEXT NOT NULL,
            token_prefix VARCHAR(16) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            allowed_ips TEXT NULL,
            expires_at VARCHAR(19) NULL,
            created_at VARCHAR(19) NOT NULL,
            created_by INT NULL,
            last_used_at VARCHAR(19) NULL,
            last_ip VARCHAR(64) NULL,
            revoked_at VARCHAR(19) NULL
        )$engine");
        $pdo->exec("CREATE TABLE IF NOT EXISTS api_log (
            id $bigId,
            key_id INT NULL,
            method VARCHAR(10) NOT NULL,
            route VARCHAR(190) NOT NULL,
            status SMALLINT NOT NULL,
            summary VARCHAR(255) NULL,
            ip VARCHAR(64) NULL,
            ms INT NULL,
            created_at VARCHAR(19) NOT NULL
        )$engine");
        if ($sqlite) {
            $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS api_keys_prefix ON api_keys (token_prefix)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS api_log_key ON api_log (key_id, id)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS api_log_created ON api_log (created_at)');
        } else {
            foreach (['api_keys' => ['api_keys_prefix', 'CREATE UNIQUE INDEX api_keys_prefix ON api_keys (token_prefix)'],
                      'api_log' => ['api_log_key', 'CREATE INDEX api_log_key ON api_log (key_id, id)']] as $table => [$name, $sql]) {
                if (!$pdo->query("SHOW INDEX FROM $table WHERE Key_name = '$name'")->fetch()) {
                    $pdo->exec($sql);
                }
            }
            if (!$pdo->query("SHOW INDEX FROM api_log WHERE Key_name = 'api_log_created'")->fetch()) {
                $pdo->exec('CREATE INDEX api_log_created ON api_log (created_at)');
            }
        }
    }

    /** Czy API jest włączone (panel), a nie wyłączone twardo w .env. */
    public static function enabled(PDO $pdo): bool
    {
        if (\Pase\Support\Env::get('API_FORCE_OFF', '') === '1' || \Pase\Support\Demo::on()) {
            return false;
        }
        try {
            return (new \Pase\Repository\SettingsRepository($pdo))->get('API_ENABLED', '0') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function setEnabled(PDO $pdo, bool $on): void
    {
        (new \Pase\Repository\SettingsRepository($pdo))->setMany(['API_ENABLED' => $on ? '1' : '0']);
    }

    /** @param mixed $scopes @return list<string> tylko znane zakresy, bez powtórzeń */
    public static function cleanScopes(mixed $scopes): array
    {
        $out = [];
        foreach (is_array($scopes) ? $scopes : [] as $s) {
            if (is_string($s) && isset(self::SCOPES[$s]) && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }
        // Dane klientów są częścią zamówień - bez odczytu zamówień nie mają sensu.
        if (in_array('customers:read', $out, true) && !in_array('orders:read', $out, true)) {
            $out[] = 'orders:read';
        }
        // Zapis zawsze z odczytem tego samego obszaru (agent musi widzieć, co zmienia).
        foreach (['orders:write' => 'orders:read', 'products:write' => 'products:read'] as $w => $r) {
            if (in_array($w, $out, true) && !in_array($r, $out, true)) {
                $out[] = $r;
            }
        }
        return array_values(array_filter(array_keys(self::SCOPES), static fn(string $s): bool => in_array($s, $out, true)));
    }

    /**
     * Lista adresów IP / sieci (CIDR) z pola tekstowego. Pusta = z każdego adresu.
     * @return list<string>
     */
    public static function parseIps(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $part) {
            if ($part === '') { continue; }
            [$ip, $bits] = array_pad(explode('/', $part, 2), 2, null);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new \InvalidArgumentException('Nieprawidłowy adres IP: ' . $part);
            }
            $max = str_contains((string) $ip, ':') ? 128 : 32;
            if ($bits !== null && (!ctype_digit($bits) || (int) $bits > $max)) {
                throw new \InvalidArgumentException('Nieprawidłowa maska sieci: ' . $part);
            }
            $out[] = $bits === null ? (string) $ip : $ip . '/' . (int) $bits;
        }
        return array_values(array_unique($out));
    }

    public static function ipAllowed(string $ip, array $allowed): bool
    {
        if ($allowed === []) {
            return true;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($allowed as $entry) {
            [$net, $bits] = array_pad(explode('/', (string) $entry, 2), 2, null);
            $netBin = @inet_pton((string) $net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) { continue; }
            $bits = $bits === null ? strlen($bin) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) { continue; }
            $rest = $bits % 8;
            if ($rest === 0) { return true; }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) { return true; }
        }
        return false;
    }

    /**
     * Tworzy klucz. Zwraca pełny klucz - jedyny raz, kiedy jest znany.
     * @param list<string> $scopes
     * @param list<string> $ips
     * @return array{id:int, token:string}
     */
    public function create(string $name, int $userId, array $scopes, ?string $expiresAt, array $ips, ?int $createdBy): array
    {
        $name = trim(mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($name)) ?? ''), 0, 120));
        if ($name === '') {
            throw new \InvalidArgumentException('Podaj nazwę klucza, np. „Muse”.');
        }
        $scopes = self::cleanScopes($scopes);
        if ($scopes === []) {
            throw new \InvalidArgumentException('Zaznacz co najmniej jeden zakres.');
        }
        if ($expiresAt !== null) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiresAt) || strtotime($expiresAt . ' 23:59:59 UTC') <= time()) {
                throw new \InvalidArgumentException('Data ważności musi być w przyszłości.');
            }
            $expiresAt .= ' 23:59:59';
        }
        $st = $this->pdo->prepare('SELECT is_active FROM admin_users WHERE id = ?');
        $st->execute([$userId]);
        if ((int) $st->fetchColumn() !== 1) {
            throw new \InvalidArgumentException('Wybierz aktywne konto, w którego imieniu działa klucz.');
        }
        $secret = bin2hex(random_bytes(24));
        $token = self::PREFIX . $secret;
        $prefix = substr($token, 0, 12);
        $this->pdo->prepare('INSERT INTO api_keys (name, user_id, scopes, token_prefix, token_hash, allowed_ips, expires_at, created_at, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $name, $userId, json_encode($scopes), $prefix, hash('sha256', $token),
            $ips === [] ? null : json_encode(array_values($ips)), $expiresAt, gmdate('Y-m-d H:i:s'), $createdBy,
        ]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'token' => $token];
    }

    public function revoke(int $id): bool
    {
        $st = $this->pdo->prepare('UPDATE api_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL');
        $st->execute([gmdate('Y-m-d H:i:s'), $id]);
        return $st->rowCount() > 0;
    }

    /** Odwołane klucze można usunąć z listy (wpisy w dzienniku zostają, z numerem klucza). */
    public function delete(int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM api_keys WHERE id = ? AND revoked_at IS NOT NULL');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT k.*, u.username, u.is_active AS user_active FROM api_keys k
            LEFT JOIN admin_users u ON u.id = k.user_id ORDER BY k.revoked_at IS NOT NULL, k.id DESC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['scopes'] = self::cleanScopes(json_decode((string) $r['scopes'], true));
            $r['allowed_ips'] = json_decode((string) ($r['allowed_ips'] ?? ''), true) ?: [];
        }
        return $rows;
    }

    /** Wyciąga klucz z nagłówków (Authorization: Bearer … albo X-Api-Key). Nigdy z adresu URL. */
    public static function tokenFromRequest(array $server): string
    {
        $auth = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($auth === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                if (strtolower((string) $k) === 'authorization') { $auth = (string) $v; }
            }
        }
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $auth, $m)) {
            return $m[1];
        }
        return trim((string) ($server['HTTP_X_API_KEY'] ?? ''));
    }

    /**
     * Sprawdza klucz. Zwraca wiersz klucza (+ dane konta) albo kod błędu.
     * @return array{key:?array<string,mixed>, error:?string}
     */
    public function authenticate(string $token, string $ip): array
    {
        if (!preg_match('/^' . self::PREFIX . '[a-f0-9]{48}$/', $token)) {
            return ['key' => null, 'error' => 'invalid_key'];
        }
        $st = $this->pdo->prepare('SELECT k.*, u.username, u.display_name, u.role, u.is_active AS user_active
            FROM api_keys k LEFT JOIN admin_users u ON u.id = k.user_id WHERE k.token_prefix = ?');
        $st->execute([substr($token, 0, 12)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || !hash_equals((string) $row['token_hash'], hash('sha256', $token))) {
            return ['key' => null, 'error' => 'invalid_key'];
        }
        if ($row['revoked_at'] !== null) {
            return ['key' => null, 'error' => 'key_revoked'];
        }
        if ($row['expires_at'] !== null && strtotime($row['expires_at'] . ' UTC') < time()) {
            return ['key' => null, 'error' => 'key_expired'];
        }
        if ((int) ($row['user_active'] ?? 0) !== 1) {
            return ['key' => null, 'error' => 'owner_inactive'];
        }
        $row['allowed_ips'] = json_decode((string) ($row['allowed_ips'] ?? ''), true) ?: [];
        if (!self::ipAllowed($ip, $row['allowed_ips'])) {
            return ['key' => null, 'error' => 'ip_not_allowed'];
        }
        $row['scopes'] = self::cleanScopes(json_decode((string) $row['scopes'], true));
        // Ostatnie użycie zapisujemy najwyżej raz na minutę - bez zapisu przy każdym zapytaniu.
        if ($row['last_used_at'] === null || strtotime($row['last_used_at'] . ' UTC') < time() - 60 || $row['last_ip'] !== $ip) {
            $this->pdo->prepare('UPDATE api_keys SET last_used_at = ?, last_ip = ? WHERE id = ?')
                ->execute([gmdate('Y-m-d H:i:s'), mb_substr($ip, 0, 64), (int) $row['id']]);
        }
        return ['key' => $row, 'error' => null];
    }

    public function log(?int $keyId, string $method, string $route, int $status, ?string $summary, string $ip, int $ms): void
    {
        try {
            $this->pdo->prepare('INSERT INTO api_log (key_id, method, route, status, summary, ip, ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$keyId, mb_substr($method, 0, 10), mb_substr($route, 0, 190), $status,
                    $summary === null ? null : mb_substr($summary, 0, 255), mb_substr($ip, 0, 64), $ms, gmdate('Y-m-d H:i:s')]);
            if (random_int(1, 200) === 1) {
                $this->trimLog();
            }
        } catch (\Throwable) {
            // Dziennik nie może zatrzymać odpowiedzi.
        }
    }

    public function trimLog(): int
    {
        $st = $this->pdo->prepare('DELETE FROM api_log WHERE created_at < ?');
        $st->execute([gmdate('Y-m-d H:i:s', time() - self::LOG_DAYS * 86400)]);
        return $st->rowCount();
    }

    /** @return list<array<string,mixed>> */
    public function recentLog(int $limit = 100, ?int $keyId = null): array
    {
        $sql = 'SELECT l.*, k.name AS key_name FROM api_log l LEFT JOIN api_keys k ON k.id = l.key_id'
            . ($keyId !== null ? ' WHERE l.key_id = ?' : '') . ' ORDER BY l.id DESC LIMIT ' . max(1, min(500, $limit));
        $st = $this->pdo->prepare($sql);
        $st->execute($keyId !== null ? [$keyId] : []);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
