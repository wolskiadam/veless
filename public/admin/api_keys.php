<?php
declare(strict_types=1);

/**
 * System → Klucze API: dostęp dla programów i agentów AI (Muse, Claude i inne) przez REST /api/v1 i MCP /api/mcp.
 * Tylko dla administratora (klucz działa w imieniu konta - jak Użytkownicy, poza rejestrem uprawnień do stron).
 * Włączenie API i nowy klucz wymagają hasła do panelu.
 */

use Pase\Api\ApiKeys;
use Pase\Repository\SettingsRepository;

require __DIR__ . '/auth.php';
requireRole(['admin']);
/** @var PDO $pdo */

ApiKeys::migrate($pdo);
$keys = new ApiKeys($pdo);
$forcedOff = \Pase\Support\Env::get('API_FORCE_OFF', '') === '1';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrfCheck();
    $act = (string) ($_POST['action'] ?? '');
    try {
        if ($act === 'toggle') {
            $on = ($_POST['on'] ?? '') === '1';
            if ($on && !passwordConfirmed()) {
                throw new InvalidArgumentException('Podaj poprawne hasło, żeby włączyć API.');
            }
            ApiKeys::setEnabled($pdo, $on);
            \Pase\Support\Logger::info('API ' . ($on ? 'włączone' : 'wyłączone') . ' przez ' . currentUserName());
            flash($on ? 'API włączone. Klucze działają od teraz.' : 'API wyłączone. Żaden klucz nie działa, dopóki go nie włączysz.');
        } elseif ($act === 'create') {
            if (!passwordConfirmed()) {
                throw new InvalidArgumentException('Podaj poprawne hasło, żeby utworzyć klucz.');
            }
            $expires = trim((string) ($_POST['expires_at'] ?? ''));
            $created = $keys->create(
                (string) ($_POST['name'] ?? ''),
                (int) ($_POST['user_id'] ?? 0),
                (array) ($_POST['scopes'] ?? []),
                $expires === '' ? null : $expires,
                ApiKeys::parseIps((string) ($_POST['allowed_ips'] ?? '')),
                currentUserId()
            );
            $_SESSION['api_new_token'] = ['id' => $created['id'], 'token' => $created['token']];
            \Pase\Support\Logger::info('Nowy klucz API #' . $created['id'] . ' utworzony przez ' . currentUserName());
        } elseif ($act === 'revoke') {
            if ($keys->revoke((int) ($_POST['id'] ?? 0))) {
                \Pase\Support\Logger::info('Klucz API #' . (int) $_POST['id'] . ' odwołany przez ' . currentUserName());
                flash('Klucz odwołany - przestał działać od razu.');
            }
        } elseif ($act === 'delete') {
            if ($keys->delete((int) ($_POST['id'] ?? 0))) {
                flash('Usunięto odwołany klucz z listy.');
            }
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'err');
    }
    redirectAfterPost('api_keys.php');
}

$newToken = $_SESSION['api_new_token'] ?? null;
unset($_SESSION['api_new_token']);
$enabled = ApiKeys::enabled($pdo);
$list = $keys->all();
$log = $keys->recentLog(100);
$users = $pdo->query('SELECT id, username, display_name, role FROM admin_users WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$base = rtrim((string) ((new SettingsRepository($pdo))->get('APP_BASE_URL', '') ?: \Pase\Support\Env::get('APP_BASE_URL', '')), '/');
if ($base === '') {
    $scheme = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') ? 'https' : 'http';
    $base = $scheme . '://' . preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'))
        . rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/admin/x'), 2)), '/');
}
$apiBase = $base . '/api';
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$fmtTime = static function (?string $utc) use ($e): string {
    if ($utc === null || $utc === '') { return '—'; }
    try {
        return $e((new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Warsaw'))->format('d.m.Y H:i'));
    } catch (Throwable) {
        return $e($utc);
    }
};

$PAGE_TITLE = 'Klucze API';
$PAGE_KEY   = 'api_keys';
require __DIR__ . '/header.php';
?>

<div class="card">
    <div class="ak-head">
        <div>
            <strong>Dostęp dla programów i agentów AI</strong>
            <p class="ak-muted">Klucz API pozwala zewnętrznemu programowi (np. agentowi Muse albo Claude) czytać i zmieniać dane systemu
                w granicach zakresów, które mu nadasz. Każde wywołanie trafia do dziennika na dole strony.</p>
        </div>
        <div class="ak-state">
            <?php if ($forcedOff): ?>
                <span class="pill bad">Wyłączone w .env</span>
                <div class="ak-muted" style="margin-top:6px">API_FORCE_OFF=1 - panel nie może go włączyć.</div>
            <?php elseif ($enabled): ?>
                <span class="pill ok">API włączone</span>
                <form method="post" style="margin-top:8px">
                    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="toggle"><input type="hidden" name="on" value="0">
                    <button class="btn secondary" type="submit">Wyłącz API</button>
                </form>
            <?php else: ?>
                <span class="pill muted">API wyłączone</span>
                <form method="post" style="margin-top:8px">
                    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                    <input type="hidden" name="action" value="toggle"><input type="hidden" name="on" value="1">
                    <?= passwordConfirmField() ?>
                    <button class="btn" type="submit" style="margin-top:8px">Włącz API</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <div class="ak-urls">
        <div><span>MCP (Muse, Claude, inne agenty)</span><code><?= $e($apiBase . '/mcp') ?></code></div>
        <div><span>REST</span><code><?= $e($apiBase . '/v1') ?></code></div>
        <div><span>Opis OpenAPI</span><code><?= $e($apiBase . '/v1/openapi.json') ?></code></div>
        <div><span>Nagłówek</span><code>Authorization: Bearer &lt;klucz&gt;</code></div>
    </div>
    <details class="ak-help">
        <summary>Jak podłączyć agenta Muse</summary>
        <ol>
            <li>Utwórz klucz poniżej z nazwą „Muse” i tylko tymi zakresami, których agent naprawdę potrzebuje. Ustaw datę ważności.</li>
            <li>W rozmowie z Muse poproś o połączenie z serwerem MCP pod adresem <code><?= $e($apiBase . '/mcp') ?></code>
                (transport Streamable HTTP, uwierzytelnianie nagłówkiem <code>Authorization: Bearer</code>).</li>
            <li>Gdy Muse poprosi o klucz, wklej go w jego bezpiecznym oknie na dane logowania, a nie w zwykłej wiadomości.</li>
            <li>Agent zobaczy tylko narzędzia z nadanych zakresów. Zmiany statusów i stanów widać w historii zamówienia jako „API: Muse”.</li>
        </ol>
        <p class="ak-muted">Ten sam klucz działa z każdym programem, który zna REST albo MCP. Gdy przestaniesz go używać, odwołaj go jednym kliknięciem.
            Pełny opis: <a href="help.php?a=api">Baza wiedzy → API dla agentów AI</a>.</p>
    </details>
</div>

<?php if (is_array($newToken)): ?>
<div class="card ak-new" role="alert">
    <strong>Nowy klucz - skopiuj go teraz</strong>
    <p class="ak-muted">Pokazujemy go tylko raz. W systemie zostaje tylko jego skrót - po odświeżeniu strony nie da się go odczytać.</p>
    <div class="ak-token"><code id="ak-token"><?= $e($newToken['token']) ?></code>
        <button class="btn secondary" type="button" onclick="navigator.clipboard&&navigator.clipboard.writeText(document.getElementById('ak-token').textContent).then(()=>{this.textContent='Skopiowano'})">Kopiuj</button></div>
</div>
<?php endif; ?>

<div class="card">
    <strong>Nowy klucz</strong>
    <form method="post" style="margin-top:14px" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="create">
        <div class="ak-grid">
            <label>Nazwa<input name="name" required maxlength="120" placeholder="np. Muse"></label>
            <label>Działa w imieniu konta
                <select name="user_id">
                    <?php foreach ($users as $u): ?>
                        <option value="<?= (int) $u['id'] ?>" <?= (int) $u['id'] === currentUserId() ? 'selected' : '' ?>><?= $e($u['display_name'] ?: $u['username']) ?> (<?= $e($u['username']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Ważny do (puste = bezterminowo)<input type="date" name="expires_at" value="<?= $e(gmdate('Y-m-d', strtotime('+1 year'))) ?>"></label>
            <label>Tylko z adresów IP (opcjonalnie)<input name="allowed_ips" placeholder="np. 203.0.113.7, 198.51.100.0/24"></label>
        </div>
        <fieldset class="ak-scopes">
            <legend>Zakresy</legend>
            <?php foreach (ApiKeys::SCOPES as $scope => [$label, $desc, $write]): ?>
                <label class="ak-scope<?= $write ? ' ak-write' : '' ?>">
                    <input type="checkbox" name="scopes[]" value="<?= $e($scope) ?>" <?= in_array($scope, ['orders:read', 'products:read'], true) ? 'checked' : '' ?>>
                    <span><strong><?= $e($label) ?></strong> <code><?= $e($scope) ?></code><?php if ($write): ?> <span class="pill warn">zapis</span><?php endif; ?>
                        <small><?= $e($desc) ?></small></span>
                </label>
            <?php endforeach; ?>
            <p class="ak-muted">Zapis zawsze dodaje odczyt tego samego obszaru. Dane klientów (RODO) nadawaj tylko, gdy agent ich potrzebuje.</p>
        </fieldset>
        <?= passwordConfirmField() ?>
        <p style="margin-top:14px"><button class="btn" type="submit">Utwórz klucz</button></p>
    </form>
</div>

<div class="card">
    <strong>Klucze (<?= count($list) ?>)</strong>
    <?php if ($list === []): ?>
        <p class="ak-muted">Nie ma jeszcze żadnego klucza.</p>
    <?php else: ?>
    <div class="ak-scroll"><table style="margin-top:12px">
        <tr><th>Nazwa</th><th>Zakresy</th><th>Konto</th><th>Utworzony</th><th>Ostatnie użycie</th><th>Ważny do</th><th>Stan</th><th></th></tr>
        <?php foreach ($list as $k):
            $expired = $k['expires_at'] !== null && strtotime($k['expires_at'] . ' UTC') < time();
            $state = $k['revoked_at'] !== null ? ['bad', 'Odwołany'] : ($expired ? ['bad', 'Wygasł'] : ((int) ($k['user_active'] ?? 0) !== 1 ? ['bad', 'Konto wyłączone'] : ['ok', 'Aktywny']));
        ?>
            <tr>
                <td><strong><?= $e($k['name']) ?></strong><div class="ak-muted"><code><?= $e($k['token_prefix']) ?>…</code></div>
                    <?php if ($k['allowed_ips']): ?><div class="ak-muted">IP: <?= $e(implode(', ', $k['allowed_ips'])) ?></div><?php endif; ?></td>
                <td><?php foreach ($k['scopes'] as $s): ?><span class="pill <?= ApiKeys::SCOPES[$s][2] ? 'warn' : 'muted' ?>" title="<?= $e(ApiKeys::SCOPES[$s][0]) ?>"><?= $e($s) ?></span> <?php endforeach; ?></td>
                <td><?= $e($k['username'] ?? '—') ?></td>
                <td class="ak-num"><?= $fmtTime($k['created_at']) ?></td>
                <td class="ak-num"><?= $fmtTime($k['last_used_at']) ?><?php if ($k['last_ip']): ?><div class="ak-muted"><?= $e($k['last_ip']) ?></div><?php endif; ?></td>
                <td class="ak-num"><?= $k['expires_at'] ? $fmtTime($k['expires_at']) : 'bezterminowo' ?></td>
                <td><span class="pill <?= $state[0] ?>"><?= $state[1] ?></span></td>
                <td style="text-align:right">
                    <form method="post" style="display:inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                        <?php if ($k['revoked_at'] === null): ?>
                            <input type="hidden" name="action" value="revoke">
                            <button class="btn secondary" type="submit" onclick="return confirm('Odwołać klucz „<?= $e(addslashes($k['name'])) ?>”? Przestanie działać od razu.')">Odwołaj</button>
                        <?php else: ?>
                            <input type="hidden" name="action" value="delete">
                            <button class="btn secondary" type="submit">Usuń z listy</button>
                        <?php endif; ?>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</div>

<div class="card">
    <strong>Dziennik wywołań</strong> <span class="ak-muted">(ostatnie 100, trzymamy <?= ApiKeys::LOG_DAYS ?> dni; bez treści żądań i danych klientów)</span>
    <?php if ($log === []): ?>
        <p class="ak-muted">Jeszcze nikt nie korzystał z API.</p>
    <?php else: ?>
    <div class="ak-scroll"><table style="margin-top:12px">
        <tr><th>Kiedy</th><th>Klucz</th><th>Wywołanie</th><th>Wynik</th><th>Zmiana</th><th>IP</th><th>Czas</th></tr>
        <?php foreach ($log as $l): $st = (int) $l['status']; ?>
            <tr>
                <td class="ak-num"><?= $fmtTime($l['created_at']) ?></td>
                <td><?= $e($l['key_name'] ?? ($l['key_id'] ? '#' . $l['key_id'] : 'nieznany klucz')) ?></td>
                <td><code><?= $e($l['route']) ?></code></td>
                <td><span class="pill <?= $st < 300 ? 'ok' : ($st === 429 || $st < 500 ? 'warn' : 'bad') ?>"><?= $st ?></span></td>
                <td class="ak-muted"><?= $e($l['summary'] ?? '') ?></td>
                <td class="ak-num"><?= $e($l['ip'] ?? '') ?></td>
                <td class="ak-num"><?= (int) $l['ms'] ?> ms</td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</div>

<style>
    .ak-head { display:flex; justify-content:space-between; gap:20px; flex-wrap:wrap; }
    .ak-head > div:first-child { flex:1 1 360px; }
    .ak-muted { font-size:13px; color:var(--ink-2); margin:4px 0 0; line-height:1.45; }
    .ak-urls { display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:10px; margin-top:16px; }
    .ak-urls > div { background:var(--surface-2); border:1px solid var(--line); border-radius:var(--radius-sm); padding:8px 12px; }
    .ak-urls span { display:block; font-size:12px; color:var(--ink-2); margin-bottom:2px; }
    .ak-urls code, .ak-token code { overflow-wrap:anywhere; font-size:13px; }
    .ak-help { margin-top:14px; font-size:14px; }
    .ak-help summary { cursor:pointer; font-weight:600; }
    .ak-help ol { margin:10px 0 0 18px; line-height:1.5; }
    .ak-new { border:2px solid var(--accent); }
    .ak-token { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-top:10px; padding:10px 12px; background:var(--surface-2); border-radius:var(--radius-sm); }
    .ak-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; }
    .ak-grid label { font-size:12px; color:var(--ink-2); display:flex; flex-direction:column; gap:4px; }
    .ak-grid input, .ak-grid select { width:100%; }
    .ak-scopes { border:1px solid var(--line); border-radius:var(--radius-sm); margin-top:16px; padding:10px 14px; }
    .ak-scopes legend { font-size:12px; font-weight:700; color:var(--ink-2); padding:0 6px; }
    .ak-scope { display:flex; gap:10px; align-items:flex-start; padding:7px 0; border-bottom:1px solid var(--line); cursor:pointer; }
    .ak-scope small { display:block; color:var(--ink-2); font-size:12px; margin-top:2px; }
    .ak-scope input { margin-top:3px; }
    .ak-num { font-family:var(--font-num); font-size:12px; color:var(--ink-2); white-space:nowrap; }
    .ak-scroll { overflow-x:auto; }
    .ak-scroll td { vertical-align:top; }
</style>

<?php require __DIR__ . '/footer.php'; ?>
