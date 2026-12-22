<?php
declare(strict_types=1);

/**
 * STRONA GŁÓWNA panelu = lista zamówień z WooCommerce (woo_orders).
 * Filtry (status Woo, status wewnętrzny, zakres dat, kwota od-do) + paginacja.
 * Import jest w osobnej zakładce (import_woo.php).
 */

use Pase\Repository\IntegrationAccountRepository;
use Pase\Repository\OrderStatusRepository;
use Pase\Repository\WooOrderRepository;
use Pase\Services\OrderStatusService;

require __DIR__ . '/auth.php';
/** @var PDO $pdo */

$statusRepo = new OrderStatusRepository($pdo);
$statusList = $statusRepo->all();   // do dropdownów i mapy kolorów
$statusMap  = [];
foreach ($statusList as $s) {
    $statusMap[$s['status_key']] = $s;
}

// --- Akcje POST (zmiana statusu / cykl życia: kosz, przywróć, archiwizuj, usuń) ---
$bulkFlash = null;
$orderRepo = new WooOrderRepository($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && canEdit()) {
    csrfCheck();
    $act = $_POST['action'] ?? '';
    $ids = array_map('intval', $_POST['ids'] ?? []);

    if ($act === 'bulk_status') {
        $newStatus = $_POST['bulk_pase_status'] ?? '';
        if ($ids && $statusRepo->keyExists($newStatus)) {
            $svc = new OrderStatusService($pdo, new IntegrationAccountRepository($pdo), $statusRepo, $config['allegro'] ?? []);
            [$ok, $syncErr, $mailRepeated] = $svc->changeBulk($ids, $newStatus);
            $bulkFlash = t('orders.flash.status', ['ok' => $ok]) . ($syncErr ? t('orders.flash.syncerr', ['n' => $syncErr]) : '')
                . ($mailRepeated ? t('orders.flash.mailrepeated', ['n' => $mailRepeated]) : '');
        } else {
            $bulkFlash = t('orders.flash.pickone');
        }
    } elseif ($act === 'trash') {
        $bulkFlash = t('orders.flash.trashed', ['n' => $orderRepo->setLifecycleMany($ids, 'trashed')]);
    } elseif ($act === 'restore') {
        $bulkFlash = t('orders.flash.restored', ['n' => $orderRepo->setLifecycleMany($ids, 'active')]);
    } elseif ($act === 'archive') {
        $bulkFlash = t('orders.flash.archived', ['n' => $orderRepo->setLifecycleMany($ids, 'archived')]);
    } elseif ($act === 'purge') {
        $bulkFlash = t('orders.flash.purged', ['n' => $orderRepo->purgeMany($ids)]);
    } elseif ($act === 'empty_trash') {
        $bulkFlash = t('orders.flash.emptied', ['n' => $orderRepo->emptyTrash()]);
    }
}

// Widok cyklu życia: active (domyślny) | archived | trashed.
$view = in_array($_GET['view'] ?? '', ['archived', 'trashed'], true) ? $_GET['view'] : 'active';

// Liczniki cyklu życia (Archiwum/Kosz/aktywne) - liczone PO obsłudze POST,
// żeby panel boczny od razu pokazywał aktualny stan (np. licznik kosza po usunięciu).
$lifeCounts = ['active' => 0, 'archived' => 0, 'trashed' => 0];
try {
    $lc = $pdo->query("SELECT lifecycle, COUNT(*) AS n FROM woo_orders GROUP BY lifecycle")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($lc as $k => $n) {
        $lifeCounts[(string) $k] = (int) $n;
    }
} catch (\PDOException $e) {
    // kolumna lifecycle jeszcze nie istnieje (przed migracją) - wszystko aktywne
    try {
        $lifeCounts['active'] = (int) $pdo->query('SELECT COUNT(*) FROM woo_orders')->fetchColumn();
    } catch (\PDOException $e2) { /* brak tabeli */ }
}

// Widget statystyk pod panelem bocznym: liczba zamówień aktywnych dziś / w ostatnich
// 30 dniach / w bieżącym miesiącu, plus dane do wykresu dziennego (ostatnie 30 dni).
$statsToday  = 0;
$statsLast30 = 0;
$statsMonth  = 0;
$dailyCounts = [];
try {
    $statsToday = (int) $pdo->query(
        "SELECT COUNT(*) FROM woo_orders WHERE lifecycle = 'active' AND DATE(date_created) = CURDATE()"
    )->fetchColumn();
    $statsLast30 = (int) $pdo->query(
        "SELECT COUNT(*) FROM woo_orders WHERE lifecycle = 'active' AND date_created >= (NOW() - INTERVAL 30 DAY)"
    )->fetchColumn();
    $statsMonth = (int) $pdo->query(
        "SELECT COUNT(*) FROM woo_orders WHERE lifecycle = 'active' AND date_created >= DATE_FORMAT(NOW(), '%Y-%m-01')"
    )->fetchColumn();

    $dayRows = $pdo->query(
        "SELECT DATE(date_created) AS d, COUNT(*) AS n FROM woo_orders
         WHERE lifecycle = 'active' AND date_created >= (NOW() - INTERVAL 29 DAY)
         GROUP BY DATE(date_created)"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    for ($i = 29; $i >= 0; $i--) {
        $day = date('Y-m-d', strtotime("-{$i} days"));
        $dailyCounts[$day] = (int) ($dayRows[$day] ?? 0);
    }
} catch (\PDOException $e) {
    // tabela/kolumny jeszcze nie istnieją (przed migracją) - widget pokaże zera
}

/** Renderuje mini-wykres słupkowy (dzienne liczby zamówień) jako inline SVG. */
function ordersSparkChart(array $dailyCounts, string $ariaLabel): string
{
    $n = count($dailyCounts);
    if ($n === 0) {
        return '';
    }
    $max  = max(1, max($dailyCounts));
    $w    = 198;
    $h    = 60;
    $gap  = 2;
    $barW = ($w - ($n - 1) * $gap) / $n;

    $bars = '';
    $i = 0;
    $lastDay = array_key_last($dailyCounts);
    foreach ($dailyCounts as $day => $count) {
        $barH  = $count > 0 ? max(2, round($count / $max * ($h - 4))) : 1.5;
        $x     = round($i * ($barW + $gap), 2);
        $y     = round($h - $barH, 2);
        $title = htmlspecialchars(date('d.m', strtotime($day)) . ': ' . $count);
        $bars .= '<rect x="' . $x . '" y="' . $y . '" width="' . round($barW, 2) . '" height="' . $barH
            . '" rx="1.5" style="fill:' . ($day === $lastDay ? 'var(--accent)' : 'var(--ink-3)') . ';fill-opacity:' . ($day === $lastDay ? '1' : ($count > 0 ? '0.55' : '0.2')) . '">'
            . '<title>' . $title . '</title></rect>';
        $i++;
    }
    return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" height="' . $h
        . '" preserveAspectRatio="none" role="img" aria-label="' . htmlspecialchars($ariaLabel) . '">' . $bars . '</svg>';
}

// Filtrowanie/paginacja - wspólne z wyszukiwaniem na żywo (orders_search.php),
// patrz _orders_query.php. Wymaga $pdo, $view (już ustawione wyżej).
require __DIR__ . '/_orders_query.php';

// Pasek nad listą: co trzeba zrobić teraz i gdzie są paczki (Services\OrderPipeline) - liczby zgodne z filtrami listy.
$pipeSince  = \Pase\Services\OrderPipeline::shipmentsSince();
$pipeCounts = $view === 'active' && !$noTable ? \Pase\Services\OrderPipeline::counts($pdo, $statusList, $pipeSince) : null;

$PAGE_TITLE = $view === 'archived' ? t('orders.title.archived')
    : ($view === 'trashed' ? t('orders.title.trashed') : t('orders.title'));
$PAGE_KEY   = 'orders';
// Kropka na przycisku panelu: lista zawężona czymś innym niż wyszukiwarka (ta jest widoczna na górze).
$drawerFiltersOn = $fStatus !== '' || $fSource !== '' || $fDateFrom !== '' || $fDateTo !== '' || $fTotalMin !== '' || $fTotalMax !== ''
    || $fUnread || $fIndicators || $fInvoiceIssued !== '' || $fReceiptIssued !== '';
// Telefon: „Nowe zamówienie” to sam „+”, a filtry, statusy i sortowanie są w panelu wysuwanym z boku
// (przycisk #ordersDrawerOpen, panel #ordersDrawer niżej) - na górze zostaje wyszukiwarka i lista.
// Akcje na zaznaczonych wyskakują na dole ekranu dopiero po zaznaczeniu zamówienia.
$PAGE_TITLE_ACTIONS = (canEdit() && $view === 'active' ? '<a class="btn new-order-btn" href="order_new.php" style="margin-right:8px" aria-label="Nowe zamówienie" title="Nowe zamówienie">'
        . '<span class="new-order-plus" aria-hidden="true">+</span>'
        . '<svg class="new-order-icon" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>'
        . '<span class="new-order-label"> Nowe zamówienie</span></a>' : '')
    . '<button type="button" id="ordersFilterToggle" class="filters-toggle" aria-expanded="'
    . ($hasActiveFilters ? 'true' : 'false') . '" aria-controls="ordersFilterBar">'
    . '<span class="filters-toggle-icon"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16l-6 7v5l-4 2v-7L4 5z"/></svg></span>'
    . '<span class="filters-toggle-label">' . htmlspecialchars(t('orders.filters_toggle')) . '</span><span class="filters-toggle-short" hidden>Filtry</span>'
    . '<svg class="filters-toggle-chevron" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>'
    . '</button>'
    . '<button type="button" id="ordersDrawerOpen" class="orders-drawer-open" aria-expanded="false" aria-controls="ordersDrawer" aria-label="Filtry, statusy i sortowanie" title="Filtry, statusy i sortowanie">'
    . '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/></svg>'
    . ($drawerFiltersOn ? '<span class="orders-drawer-dot" title="Włączone filtry"></span>' : '')
    . '</button>';
// „Pobierz teraz”: nowe zamówienia ze sklepów i z Allegro od razu, bez czekania na cykliczne pobieranie (orders_sync_now.php).
if (canEdit() && $view === 'active') {
    $PAGE_TITLE_SIDE = '<form method="post" action="orders_sync_now.php" class="sync-now-form" id="ordersSyncNow">'
        . '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrfToken()) . '">'
        . '<input type="hidden" name="back" value="' . htmlspecialchars(basename((string) ($_SERVER['REQUEST_URI'] ?? 'index.php'))) . '">'
        . '<button type="submit" class="filters-toggle sync-now" title="Pobierz nowe zamówienia ze sklepów i z Allegro teraz, bez czekania na automatyczne pobieranie" aria-label="Pobierz zamówienia teraz">'
        . '<span class="filters-toggle-icon"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-2.64-6.36"/><polyline points="21 3 21 9 15 9"/></svg></span>'
        . '<span class="sync-now-label">Pobierz teraz</span>'
        . '</button></form>';
}
// Skróty użytkownika jako małe ikony w wierszu tytułu (public/admin/_shortcuts.php dopisuje je do $PAGE_TITLE_SIDE).
// „Ten widok listy”: bieżące filtry jako skrót (np. W realizacji, wybrany przewoźnik).
$scQs = $_GET;
unset($scQs['p'], $scQs['ids']);
$scThisView = null;
if ($scQs) {
    $scSide = match (true) {
        $view === 'archived' => t('orders.side.archive'),
        $view === 'trashed' => t('orders.side.trash'),
        $fStatus === \Pase\Services\OrderPipeline::OPEN => t('orders.pipe.realize'),
        $fStatus !== '' => (string) ($statusMap[$fStatus]['label'] ?? $fStatus),
        default => t('orders.side.all'),
    };
    $scExtra = array_diff_key($scQs, array_flip(['status', 'view', 'sort', 'dir']));
    $scThisView = ['href' => 'index.php?' . http_build_query($scQs), 'label' => t('orders.title') . ': '
        . ($q !== '' && count($scQs) === 1 ? '„' . $q . '”' : $scSide . ($scExtra ? ' ' . t('sc.filtered') : ''))];
}
require __DIR__ . '/_shortcuts.php';
// Style listy w <head> (patrz header.php) - bez tego ikony przez chwilę rysowały się w pełnym rozmiarze.
$PAGE_HEAD = <<<'CSS'
<style>
    .orders-perpage { display:flex; align-items:center; justify-content:center; gap:8px; margin-top:12px; font-size:12px; color:var(--ink-2); }
    .orders-perpage-select { padding:5px 8px; font-size:13px; font-family:var(--font-num); cursor:pointer; }
    .orders-layout { display:grid; grid-template-columns:232px minmax(0,1fr); gap:16px; align-items:start; }
    .page-title-row h1 { font-weight:600; letter-spacing:0; }
    .orders-main { min-width:0; }
    .orders-table-scroll { width:100%; overflow-x:auto; }
    .orders-mobile-bar { display:none; }
    .orders-table th { white-space:nowrap; text-transform:none; letter-spacing:0; font-size:12px; font-weight:500; color:var(--ink-2); }
    .orders-table th, .orders-table td { padding:12px 8px; }
    .orders-table td { vertical-align:middle; }
    .orders-table tr:not(.orders-head):hover { background:var(--surface-2); }
    .orders-table .sort-link { color:inherit; text-decoration:none; display:inline-flex; align-items:center; gap:4px; }
    .orders-table .sort-link:hover { color:var(--accent); }
    .orders-table .sort-link:focus-visible { outline:2px solid var(--accent); outline-offset:2px; border-radius:2px; }
    .orders-table .sort-arrow { font-size:9px; opacity:0; transition:opacity .12s; }
    .orders-table .sort-link:hover .sort-arrow, .orders-table .sort-link:focus-visible .sort-arrow { opacity:.6; }
    .orders-table .sort-link.active { color:var(--ink); }
    .orders-table .sort-link.active .sort-arrow { opacity:1; color:var(--accent); }
    /* Kanał (logo z wtyczki integracji) i przewoźnik - Services\OrderChannelIcons. */
    .source-badge { display:inline-flex; align-items:center; gap:8px; font-size:13px; font-weight:500; white-space:nowrap; }
    .source-logo { display:inline-flex; width:20px; height:20px; flex:none; border-radius:6px; overflow:hidden; }
    .source-logo svg { width:20px; height:20px; display:block; }
    .source-sub { font-size:12px; color:var(--ink-3); margin:2px 0 0 28px; max-width:110px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .col-delivery { white-space:nowrap; }
    /* Allegro „Wyślij do” pod przewoźnikiem (Support\AllegroDeliveryTime). */
    .dispatch-by { font-size:12px; color:var(--ink-2); margin-top:4px; font-variant-numeric:tabular-nums; }
    .dispatch-by.today { color:var(--warn-ink); font-weight:600; }
    .dispatch-by.overdue { color:var(--danger-ink); font-weight:600; }
    .carrier-logo { display:inline-flex; vertical-align:middle; }
    .carrier-logo svg { width:46px; height:23px; display:block; }
    .carrier-other { display:inline-flex; align-items:center; gap:5px; font-size:12px; color:var(--ink-2); vertical-align:middle; }
    .carrier-other svg { width:18px; height:18px; flex:none; }
    .carrier-other-name { max-width:110px; overflow:hidden; text-overflow:ellipsis; }
    .col-amt { text-align:right; font-family:var(--font-num); font-variant-numeric:tabular-nums; font-weight:500; font-size:13px; white-space:nowrap; }
    /* Status: kolor z ustawień statusów jako kropka i jasne tło (ta sama kropka co w panelu bocznym). */
    .status-pill { display:inline-flex; align-items:center; gap:6px; height:24px; padding:0 10px 0 8px; border-radius:6px; white-space:nowrap;
        font-size:12px; font-weight:500; color:var(--ink); background:color-mix(in srgb, var(--st) 14%, var(--surface)); }
    .status-dot { width:8px; height:8px; border-radius:50%; flex:none; background:var(--st); }
    .col-number { font-size:12px; color:var(--ink-2); }
    .col-number strong { font-weight:500; font-size:13px; color:var(--ink); }
    .col-email { font-size:13px; color:var(--ink-2); max-width:150px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .col-date { font-size:12px; color:var(--ink-2); white-space:nowrap; font-variant-numeric:tabular-nums; }
    .col-time { display:block; margin-top:2px; color:var(--ink-3); }
    .orders-table td[data-col="client"] { font-weight:500; }
    .order-indicators { display:flex; gap:4px; margin-top:8px; }
    .order-indicator { position:relative; display:inline-flex; align-items:center; justify-content:center; width:24px; height:24px; border-radius:6px; text-decoration:none; }
    .order-indicator svg { width:16px; height:16px; }
    .order-indicator.ok { background:#e6f4ea; color:#137333; }
    /* Stany: do zrobienia (bad) - pełne czerwone tło, ma krzyczeć; uwaga (warn) - bursztynowe tło z obwódką;
       wszystko w porządku (ok, w drodze, info) - spokojna obwódka i kolorowa ikona (niżej). */
    .order-indicator.warn { background:#fff3d9; color:#8a4600; box-shadow:inset 0 0 0 1px #e3a73f; }
    .order-indicator.bad { background:#d93025; color:#fff; box-shadow:none; }
    .order-indicator.bad svg { stroke-width:2.1; }
    /* Do wysyłki (brak przesyłki): pełne pomarańczowe tło - ma się wyraźnie różnić od „Przesyłka utworzona”. */
    .order-indicator.todo { background:#e37400; color:#fff; box-shadow:none; }
    .order-indicator.todo svg { stroke-width:2.1; }
    .order-indicator.info { background:var(--accent-soft); color:var(--accent-ink); }
    .order-indicator.muted { background:#eef0f6; color:#6b7280; }
    .order-indicator.note { background:#fdf0b5; color:#7a5a00; box-shadow:inset 0 0 0 1px #e9c94a; }
    /* Opłacone częściowo: pół zielone, pół pomarańczowe. Wysłane / w drodze: niebieskie (zielone dopiero po doręczeniu). */
    .order-indicator.partial { background:linear-gradient(135deg, #cdebd6 0 50%, #ffe2ad 50% 100%); color:#4d5a12; }
    .order-indicator.transit { background:#e3edfb; color:#1d5fb8; }
    .order-indicator:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
    .order-indicator.has-text { width:auto; padding:0 6px 0 4px; gap:4px; }
    .order-indicator .ind-txt { font-size:11px; font-weight:600; letter-spacing:.02em; line-height:1; }

    .order-number-link { color:inherit; text-decoration:underline; text-decoration-color:#cbd3e1; text-underline-offset:3px; white-space:nowrap; }
    .order-number-link:hover { color:var(--accent); text-decoration-color:currentColor; }
    .order-number-link:focus-visible { outline:2px solid var(--accent); outline-offset:3px; border-radius:2px; }
    /* Nazwa klienta → karta klienta (customers.php?order=...). */
    .customer-link { color:inherit; text-decoration:none; }
    .customer-link:hover { color:var(--accent); text-decoration:underline; text-underline-offset:3px; }
    .customer-link:focus-visible { outline:2px solid var(--accent); outline-offset:3px; border-radius:2px; }
    .returning-badge { position:relative; display:inline-flex; align-items:center; margin-left:6px; padding:0 7px; border-radius:999px;
        font-size:11px; font-weight:600; line-height:18px; vertical-align:middle; white-space:nowrap; cursor:help; font-variant-numeric:tabular-nums;
        background:#ecfdf3; color:#15803d; border:1px solid #bbf7d0; }
    .returning-badge:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
    .returning-badge::after { content:attr(data-tip); position:absolute; left:50%; bottom:calc(100% + 6px); transform:translateX(-50%); z-index:20;
        width:max-content; max-width:240px; padding:6px 9px; border-radius:6px; background:#1f2937; color:#fff; font-size:12px; font-weight:500;
        line-height:1.35; white-space:normal; text-align:left; box-shadow:var(--shadow); pointer-events:none; opacity:0; visibility:hidden; transition:opacity .12s; }
    .returning-badge:hover::after, .returning-badge:focus::after { opacity:1; visibility:visible; }
    @media (max-width:820px) { .orders-table td[data-col="client"] { position:relative; } .returning-badge { position:static; }
        .returning-badge::after { left:0; bottom:calc(100% + 4px); transform:none; max-width:100%; box-sizing:border-box; } }
    .order-shop-id { display:block; max-width:100px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; margin-top:2px; color:var(--ink-3); font-size:12px; font-variant-numeric:tabular-nums; }
    .order-source-number { display:inline-block; max-width:150px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; vertical-align:bottom; }
    @media (max-width:1400px) { .orders-table th,.orders-table td { padding:12px 6px; } }
    /* Telefon: każde zamówienie to osobna karta ze wszystkimi danymi - bez przewijania tabeli w bok.
       Komórki mają data-col (_orders_table.php); kolumny rozszerzeń zajmują całą szerokość karty. */
    @media (max-width:820px) {
        .orders-list-card { background:transparent; border:0; box-shadow:none; padding:0; }
        .orders-table-scroll { overflow:visible; }
        .orders-table, .orders-table tbody { display:block; }
        .orders-table tr.orders-head { display:none; }
        .orders-mobile-bar { display:flex; align-items:center; justify-content:space-between; gap:10px; margin:2px 0 12px; }
        .orders-mobile-selall { display:inline-flex; align-items:center; gap:8px; padding-left:15px; font-size:13px; color:var(--ink-2); cursor:pointer; }
        .orders-mobile-selall input { margin:0; width:20px; height:20px; accent-color:var(--accent); }
        .orders-mobile-sort { display:inline-flex; align-items:center; gap:6px; margin-left:auto; font-size:13px; color:var(--ink-2); }
        .orders-mobile-sort select { padding:6px 8px; font-size:13px; font-weight:600; max-width:170px; }
        .orders-table tr:not(.orders-head) { display:grid; grid-template-columns:auto minmax(0,1fr) auto; align-items:center;
            grid-template-areas:"chk num badge" "client client client" "email email email" "source source delivery" "ind ind date" "amount amount act";
            margin-bottom:12px; padding:16px; background:var(--surface); border:1px solid var(--line); border-radius:var(--radius); box-shadow:var(--shadow); }
        .orders-table tr:not(.orders-head):hover { background:var(--surface); }
        .orders-table td { grid-column:1 / -1; min-width:0; margin-top:10px; padding:0; border:0; }
        .orders-table td:first-child:not([data-col]):not([colspan]) { grid-area:chk; margin:0; padding-right:12px; }
        .orders-table td:first-child:not([data-col]):not([colspan]) input { display:block; margin:0; width:20px; height:20px; accent-color:var(--accent); }
        .orders-table td[data-col="number"] { grid-area:num; margin:0; font-size:13px !important; }
        .orders-table td[data-col="number"] strong { font-size:15px; font-weight:600; color:var(--ink); }
        .orders-table td[data-col="status"] { display:contents; }
        .orders-table td[data-col="status"] > span:first-child { grid-area:badge; justify-self:end; height:28px; font-size:13px; padding:0 12px 0 10px; }
        .orders-table td[data-col="status"] .order-indicators { grid-area:ind; flex-wrap:wrap; margin-top:10px; }
        .orders-table td[data-col="client"] { grid-area:client; margin-top:12px; font-size:15px; font-weight:500; }
        .orders-table td[data-col="email"] { grid-area:email; max-width:none; margin:2px 0 0; font-size:13px; color:var(--ink-2); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .orders-table td[data-col="source"] { grid-area:source; }
        .orders-table td[data-col="delivery"] { grid-area:delivery; justify-self:end; }
        .orders-table td[data-col="date"] { grid-area:date; justify-self:end; align-self:end; color:var(--ink-2); }
        .orders-table td[data-col="date"] .col-time { display:inline; margin:0 0 0 6px; }
        .orders-table .order-shop-id { max-width:none; }
        .orders-table td[data-col="actions"] .btn.secondary, .orders-table td[data-col="actions"] .row-act { height:40px; }
        .orders-table td[data-col="actions"] .row-act { width:40px; }
        .orders-table td[data-col="amount"], .orders-table td[data-col="actions"] { align-self:stretch; display:flex; align-items:center;
            margin-top:12px; padding-top:12px; border-top:1px solid var(--line); }
        .orders-table td[data-col="amount"] { grid-area:amount; font-size:17px; }
        .orders-table td[data-col="actions"] { grid-area:act; justify-content:flex-end; gap:4px; }
        .orders-table .row-unread { background:#fff8e6; box-shadow:inset 3px 0 0 #f59e0b, var(--shadow); }
        .orders-table .row-unread:hover { background:#fff8e6; }
        .orders-table .row-unread td:first-child { box-shadow:none; }
        .orders-table .row-merged td[data-col="status"] > * { opacity:.55; }
    }

    .orders-side-col { display:flex; flex-direction:column; gap:14px; position:sticky; top:18px; }
    .orders-side { background:var(--surface); border:1px solid var(--line); border-radius:var(--radius); box-shadow:var(--shadow); padding:12px; }
    .orders-stats { padding:16px; }
    .stats-widget-link { display:block; color:inherit; text-decoration:none; margin:-4px -6px 0; padding:4px 6px; border-radius:8px; transition:background .15s ease; }
    .stats-widget-link:hover { background:var(--accent-soft); }
    .stats-widget-link:hover .stats-widget-cta { color:var(--accent-hover); }
    .stats-row { display:flex; align-items:center; justify-content:space-between; padding:5px 0; font-size:13px; }
    .stats-row .stats-label { color:var(--ink-2); }
    .stats-row .stats-value { font-family:var(--font-num); font-variant-numeric:tabular-nums; font-weight:500; font-size:14px; color:var(--ink); }
    .stats-chart { margin-top:10px; padding-top:10px; border-top:1px solid var(--line); }
    .stats-widget-cta { display:flex; align-items:center; gap:5px; margin-top:10px; font-size:12px; font-weight:600; color:var(--accent); }
    .side-search { display:flex; align-items:center; gap:8px; padding:8px 12px; margin-bottom:8px;
        border:1px solid var(--line); border-radius:var(--radius-sm); background:var(--surface-2); }
    .side-search:focus-within { border-color:var(--accent); background:var(--surface); }
    .side-search-submit { display:inline-flex; padding:0; border:0; background:transparent; cursor:pointer; flex-shrink:0; border-radius:4px; }
    .side-search-submit:hover .side-search-icon, .side-search-submit:focus-visible .side-search-icon { color:var(--accent); }
    .side-search-submit:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
    .side-search-icon { width:15px; height:15px; color:var(--ink-3); flex-shrink:0; }
    .side-search-input { flex:1; min-width:0; border:0; background:transparent; padding:2px 0; font-size:14px; color:var(--ink); -webkit-appearance:none; appearance:none; }
    .side-search-input:focus { outline:none; box-shadow:none; }
    .side-search-input::-webkit-search-cancel-button { display:none; }
    .side-search-clear { display:inline-flex; align-items:center; justify-content:center; flex-shrink:0;
        width:18px; height:18px; padding:0; border:0; border-radius:50%; background:var(--muted-bg); color:var(--ink-2); cursor:pointer; }
    .side-search-clear:hover { background:var(--accent-soft); color:var(--accent-ink); }
    .side-search-clear[hidden] { display:none; }
    .side-item { display:flex; align-items:center; justify-content:space-between; gap:8px; height:36px; padding:0 10px; margin-bottom:2px;
        border-radius:8px; text-decoration:none; color:var(--ink); font-size:14px; }
    .side-item:hover { background:var(--surface-2); }
    .side-item.active { background:var(--accent-soft); color:var(--accent-ink); font-weight:500; }
    .side-label { display:flex; align-items:center; gap:8px; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .side-dot { width:8px; height:8px; border-radius:50%; flex-shrink:0; margin:0 4px 0 4px; }
    .side-count { font-size:12px; font-weight:400; color:var(--ink-2); font-variant-numeric:tabular-nums; min-width:22px; text-align:right; flex-shrink:0; }
    .side-count:not(.has) { color:var(--ink-3); }
    .side-item.active .side-count.has { color:var(--accent-ink); font-weight:500; }
    .side-icon { width:16px; height:16px; flex-shrink:0; color:var(--ink-2); }
    .side-sep { height:1px; background:var(--line); margin:8px 4px; }
    .side-manage { color:var(--accent); font-size:13px; justify-content:flex-start; }
    .side-nav-toggle { display:none; }
    /* Telefon: lista zamówień zaraz pod wyszukiwarką, statusy zwinięte, statystyki na samym końcu. */
    @media (max-width:820px) {
        .orders-layout { display:flex; flex-direction:column; align-items:stretch; gap:14px; }
        .orders-side-col { display:contents; }
        .orders-side { order:0; }
        .orders-main { order:1; }
        .orders-stats { order:2; }
        .side-nav-toggle { display:flex; align-items:center; justify-content:space-between; gap:8px; width:100%;
            margin-top:8px; padding:9px 11px; border:1px solid var(--line); border-radius:8px; background:var(--surface);
            color:var(--ink); font:inherit; font-size:14px; font-weight:600; cursor:pointer; text-align:left; }
        .side-nav-toggle:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
        .side-nav-toggle-prefix { color:var(--ink-2); font-weight:400; }
        .side-nav-toggle-end { display:inline-flex; align-items:center; gap:8px; flex-shrink:0; }
        .side-nav-toggle .side-count.has { color:var(--accent-ink); }
        .side-nav-toggle[aria-expanded="true"] .filters-toggle-chevron { transform:rotate(180deg); }
        .orders-side:not(.nav-open) .side-nav { display:none; }
    }
    .actionbar { display:flex; align-items:center; gap:8px; margin-bottom:12px; padding:8px; background:var(--surface-2); border:1px solid var(--line); border-radius:var(--radius-sm); flex-wrap:wrap; }
    .actionbar .btn { display:inline-flex; align-items:center; gap:6px; height:32px; padding:0 12px; font-size:13px; font-weight:500; }
    .actionbar .btn.secondary { background:var(--surface); box-shadow:inset 0 0 0 1px var(--line); }
    .actionbar .btn.secondary:hover { background:var(--surface-2); }
    .actionbar .btn.danger { background:transparent; }
    .actionbar .btn.danger:hover { background:var(--danger-bg); }
    .actionbar-count { font-size:13px; color:var(--ink-3); margin-left:auto; padding-right:4px; font-variant-numeric:tabular-nums; }
    .actionbar-mobile { display:none; }
    .btn-labels-short { display:none; }
    /* Telefon: pasek akcji pojawia się na dole ekranu dopiero po zaznaczeniu zamówienia (klasa na body - index.php).
       U góry licznik, „Zaznacz wszystkie” i „×” (odznacz), „Zmień status” na całą szerokość, pozostałe przyciski
       równo po dwa w rzędzie (nieparzysty ostatni rozciąga się na cały rząd) - także przyciski rozszerzeń. */
    @media (max-width:820px) {
        .actionbar { display:none; position:fixed; left:8px; right:8px; bottom:calc(8px + env(safe-area-inset-bottom, 0px)); z-index:1050;
            gap:8px; margin:0; padding:10px; background:var(--surface); border-radius:var(--radius);
            box-shadow:0 -6px 30px rgba(20,18,12,.18), 0 2px 8px rgba(20,18,12,.08); }
        body.orders-has-selection .actionbar { display:flex; }
        body.orders-has-selection main { padding-bottom:200px; }
        .actionbar-count { order:-2; flex:1 1 auto; margin-left:0; font-size:14px; font-weight:600; color:var(--ink); }
        .actionbar-mobile { order:-2; display:inline-flex; align-items:center; justify-content:center; min-height:34px; padding:0 10px;
            border:1px solid var(--line); border-radius:999px; background:var(--surface); color:var(--ink); font:inherit; font-size:13px; cursor:pointer; }
        .actionbar-clear { width:34px; padding:0; font-size:20px; line-height:1; color:var(--ink-2); }
        .actionbar .flag-menu { flex:1 0 100%; }
        .actionbar .flag-btn { width:100%; justify-content:center; min-height:40px; }
        .actionbar .flag-dropdown { top:auto; bottom:100%; left:0; right:0; margin:0 0 6px; max-height:55vh; overflow-y:auto; }
        .actionbar > .btn { flex:1 1 calc(50% - 4px); min-height:40px; justify-content:center; text-align:center; }
        /* Pakuj | Lista produkcji | Etykiety w jednym rzędzie, Scal | Archiwizuj | Do kosza w drugim - pasek nie zasłania listy. */
        .actionbar > .btn-merge, .actionbar > .act-sel, .actionbar > .btn-pack, .actionbar > .btn-prodlist, .actionbar > .btn-labels { flex-basis:calc(33.333% - 6px); padding:0 6px; }
        .actionbar > .btn-labels .btn-labels-long { display:none; }
        .actionbar > .btn-labels .btn-labels-short { display:inline; }
        /* Trzy w rzędzie: bez ikon, żeby „Lista produkcji” mieściła się w jednej linii. */
        .actionbar > .btn-pack svg, .actionbar > .btn-prodlist svg, .actionbar > .btn-labels svg { display:none; }
        .actionbar > .btn-pack, .actionbar > .btn-prodlist, .actionbar > .btn-labels { white-space:nowrap; }
    }
    /* Zbiorczy druk etykiet (przycisk „Drukuj etykiety” na pasku akcji). */
    .lbl-bulk { position:fixed; inset:0; z-index:2000; background:rgba(20,18,12,.45); display:flex; align-items:center; justify-content:center; padding:16px; }
    .lbl-bulk[hidden] { display:none; }
    .lbl-bulk-box { background:var(--surface); border-radius:var(--radius); box-shadow:0 12px 40px rgba(0,0,0,.25); width:100%; max-width:480px; max-height:calc(100vh - 32px);
        overflow-y:auto; padding:20px; box-sizing:border-box; font-size:14px; line-height:1.5; color:var(--ink); }
    .lbl-bulk-box h3 { margin:0 0 10px; font-size:18px; }
    .lbl-bulk-box p { margin:0 0 10px; }
    .lbl-bulk-list { margin:0 0 12px; padding:0; list-style:none; border:1px solid var(--line); border-radius:var(--radius-sm); max-height:40vh; overflow-y:auto; }
    .lbl-bulk-list li { padding:7px 10px; border-top:1px solid var(--line); display:flex; gap:8px; align-items:baseline; justify-content:space-between; }
    .lbl-bulk-list li:first-child { border-top:0; }
    .lbl-bulk-list .lb-sub { color:var(--ink-3); font-size:12px; }
    .lbl-bulk-list .lb-state { font-size:12px; white-space:nowrap; color:var(--ink-3); }
    .lbl-bulk-list li.done .lb-state { color:#2f8f5b; font-weight:600; }
    .lbl-bulk-list li.err .lb-state, .lbl-bulk-list li.again .lb-state { color:#b91c1c; font-weight:600; }
    .lbl-bulk-list li.skip { opacity:.55; }
    .lbl-bulk-warn { background:#fdecec; border:1px solid #f3b4b4; color:#7f1d1d; border-radius:var(--radius-sm); padding:10px 12px; margin:0 0 12px; }
    .lbl-bulk-warn label { display:flex; gap:8px; align-items:flex-start; margin-top:8px; font-weight:600; cursor:pointer; }
    .lbl-bulk-missing { color:var(--ink-3); font-size:13px; }
    .lbl-bulk-acts { display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap; margin-top:14px; }
    .row-act { padding:0 !important; width:32px; height:32px; justify-content:center; font-size:13px; margin-left:4px; display:inline-flex; align-items:center; vertical-align:middle; }
    .orders-table td[data-col="actions"] .btn.secondary { display:inline-flex; align-items:center; height:32px; padding:0 10px; font-size:13px; font-weight:500; vertical-align:middle; }
    @media (min-width:821px) { .orders-list-card { padding:16px; } }
    .orders-table td[data-col="actions"] .btn.danger { background:transparent; }
    .orders-table td[data-col="actions"] .btn.danger:hover { background:var(--danger-bg); }
    .flag-menu { position:relative; }
    .flag-btn { background:var(--surface); border:1px solid var(--line); border-radius:var(--radius-sm); height:32px; padding:0 12px; cursor:pointer; font-size:14px; color:var(--ink); display:flex; align-items:center; gap:6px; }
    .flag-btn:hover { border-color:var(--accent); }
    .flag-dropdown { display:none; position:absolute; top:100%; left:0; margin-top:4px; background:var(--surface); border-radius:var(--radius-sm); box-shadow:0 10px 34px -10px rgba(20,18,12,.28); padding:6px; min-width:220px; z-index:50; }
    .flag-menu.open .flag-dropdown { display:block; }
    .flag-item { display:flex; align-items:center; gap:8px; width:100%; text-align:left; background:none; border:0; padding:9px 12px; border-radius:6px; cursor:pointer; font-size:14px; color:var(--ink); text-decoration:none; }
    .flag-item:hover { background:var(--accent-soft); }
    .dot { width:8px; height:8px; border-radius:50%; flex-shrink:0; }
    .row-unread { background:#fff8e6; }
    .row-unread:hover { background:#fff3d6; }
    .row-unread td:first-child { box-shadow:inset 3px 0 0 #f59e0b; }
    .row-merged td { opacity:.55; }
    .row-merged td:first-child { opacity:1; }
    .merge-pill { display:inline-block; margin-top:3px; padding:1px 8px; border-radius:999px; font-size:11px; font-weight:600; background:var(--surface-2); color:var(--ink-2); border:1px solid var(--line); text-decoration:none; white-space:nowrap; }
    a.merge-pill:hover { color:var(--accent); }
    .merge-pill.main { background:#eef0f6; color:#4b5563; }
    .msg-badge { display:inline-flex; align-items:center; gap:4px; background:#f59e0b; color:#fff; font-size:11px; font-weight:600;
        border-radius:999px; padding:1px 8px; margin-left:6px; text-decoration:none; vertical-align:middle; }
    .msg-badge:hover { background:#d97706; }
    .filters-toggle { display:inline-flex; align-items:center; gap:9px; background:var(--surface); border:1px solid var(--line);
        border-radius:999px; padding:6px 16px 6px 6px; cursor:pointer; font-size:14px; font-weight:600;
        color:var(--ink); white-space:nowrap; }
    .filters-toggle:hover { border-color:var(--ink-3); background:var(--surface-2); }
    .filters-toggle-icon { display:inline-flex; align-items:center; justify-content:center; width:26px; height:26px;
        border-radius:50%; border:1px solid var(--line); color:var(--ink-2); flex-shrink:0; }
    .filters-toggle-icon svg { width:13px; height:13px; }
    .filters-toggle-chevron { width:15px; height:15px; color:var(--ink-2); transition:transform .15s ease; flex-shrink:0; }
    .filters-toggle[aria-expanded="true"] .filters-toggle-chevron { transform:rotate(180deg); }
    /* „Pobierz teraz” - okrągła ikona tuż przy tytule „Zamówienia”; w trakcie pobierania się kręci. */
    .sync-now-form { display:inline-flex; margin:0 auto 0 -2px; }
    .sync-now { padding:6px; }
    .sync-now .filters-toggle-icon { border:0; }
    .sync-now .filters-toggle-icon svg { width:17px; height:17px; }
    .sync-now-label { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }
    .sync-now[disabled] { cursor:progress; opacity:.75; }
    .sync-now[disabled] .filters-toggle-icon svg { animation:sync-now-spin .9s linear infinite; }
    @keyframes sync-now-spin { to { transform:rotate(360deg); } }
    /* Panel wysuwany z boku (tylko telefon): filtry, statusy, akcje na zaznaczonych, sortowanie.
       Na komputerze te elementy zostają na swoich miejscach, a przycisk i panel są ukryte. */
    .orders-drawer-open, .orders-drawer, .orders-drawer-backdrop, .new-order-icon { display:none; }
    @media (max-width:820px) {
        .page-title-row .new-order-btn { display:inline-flex; align-items:center; justify-content:center; width:44px; height:44px;
            padding:0; margin:0 !important; border-radius:50%; font-size:26px; font-weight:500; line-height:1; flex:none; }
        /* Telefon: „+” jako ikona SVG - znak z czcionki siedział poniżej środka koła. */
        .new-order-label, .new-order-plus { display:none; }
        .page-title-row .new-order-btn .new-order-icon { display:block; }
        .orders-drawer-open { display:inline-flex; align-items:center; justify-content:center; position:relative; width:44px; height:44px; flex:none;
            border:1px solid var(--line); border-radius:50%; background:var(--surface); color:var(--ink); cursor:pointer; }
        .orders-drawer-open:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
        .orders-drawer-dot { position:absolute; top:2px; right:2px; width:10px; height:10px; border-radius:50%; background:var(--accent); border:2px solid var(--surface); }
        .sync-now-form { order:0; margin:0 auto 0 -2px; }
        #ordersFilterToggle { display:none; }

        .orders-side { padding:0; border:0; box-shadow:none; background:transparent; }
        .orders-side .side-search { padding:11px 14px; background:var(--surface); box-shadow:var(--shadow); }
        .orders-side .side-search-input { font-size:16px; }
        .orders-side .side-search-icon { width:18px; height:18px; }
        .side-nav-toggle { display:none !important; }
        .orders-list-card .orders-mobile-bar { display:none; }

        .orders-drawer-backdrop { display:block; position:fixed; inset:0; z-index:1100; background:rgba(30,25,15,.45);
            opacity:0; pointer-events:none; transition:opacity .2s ease; }
        .orders-drawer-backdrop.open { opacity:1; pointer-events:auto; }
        .orders-drawer { display:flex; flex-direction:column; position:fixed; top:0; right:0; bottom:0; z-index:1101; width:min(380px, 90vw);
            background:var(--bg, #f6f4ef); box-shadow:-12px 0 40px rgba(20,18,12,.22); transform:translateX(105%); visibility:hidden;
            transition:transform .24s cubic-bezier(.22,1,.36,1), visibility 0s linear .24s; }
        .orders-drawer.open { transform:none; visibility:visible; transition:transform .24s cubic-bezier(.22,1,.36,1); }
        .orders-drawer-head { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:14px 16px;
            border-bottom:1px solid var(--line); background:var(--surface); }
        .orders-drawer-head strong { font-size:16px; font-weight:600; }
        .orders-drawer-close { width:40px; height:40px; border:0; border-radius:50%; background:var(--surface-2); color:var(--ink-2); font-size:24px; line-height:1; cursor:pointer; }
        .orders-drawer-body { flex:1; overflow-y:auto; overscroll-behavior:contain; -webkit-overflow-scrolling:touch; padding:14px 14px 28px; }
        .orders-drawer-section { margin-bottom:18px; }
        .orders-drawer-section[hidden] { display:none; }
        .orders-drawer-section h3 { margin:0 0 8px; font-size:13px; font-weight:500; color:var(--ink-2); }
        /* Jeden rząd: „☐ Wszystkie”, sortowanie, „Filtry” (rozwinięte filtry pod rzędem). */
        .orders-drawer-row { display:flex; align-items:center; gap:8px; margin-bottom:12px; }
        .orders-drawer-row[hidden] { display:none; }
        .orders-drawer-row > * { height:40px; box-sizing:border-box; }
        .orders-drawer .orders-mobile-selall { display:inline-flex; align-items:center; gap:7px; flex:none; padding:0 11px 0 9px; margin:0;
            border:1px solid var(--line); border-radius:999px; background:var(--surface); font-size:14px; font-weight:600; color:var(--ink); }
        .orders-drawer .orders-mobile-selall input { width:18px; height:18px; }
        .orders-drawer .selall-long { display:none; }
        .orders-drawer .selall-short { display:inline; }
        .orders-drawer .orders-mobile-sort { display:flex; flex:1 1 auto; min-width:0; margin:0; }
        .orders-drawer .orders-mobile-sort > span { display:none; }
        .orders-drawer .orders-mobile-sort select { flex:1; min-width:0; max-width:none; height:40px; padding:0 8px 0 12px; border-radius:999px; font-size:14px; }
        .orders-drawer-section-flat { margin-bottom:12px; }
        .orders-drawer .side-nav { background:var(--surface); border:1px solid var(--line); border-radius:var(--radius); padding:6px; }
        .orders-drawer .side-nav > .side-sep:first-child { display:none; }
        .orders-drawer #ordersFilterToggle { display:inline-flex; flex:none; gap:6px; padding:0 10px 0 6px; }
        .orders-drawer #ordersFilterToggle .filters-toggle-label { display:none; }
        .orders-drawer #ordersFilterToggle .filters-toggle-short { display:inline; }
        .orders-drawer #ordersFilterBar { margin:0; }
        body.orders-drawer-lock { overflow:hidden; }
    }
    /* Okienko „Opis ikon zamówienia” (klik w ikonę $ / FV / PAR / ciężarówkę). */
    .order-indicator { cursor:pointer; }
    #orderIconsDialog { width:min(720px, calc(100vw - 32px)); box-sizing:border-box; padding:22px 24px; border:1px solid var(--line); border-radius:16px; background:var(--surface); color:var(--ink); font-family:var(--font-ui); box-shadow:0 20px 60px rgba(0,0,0,.2); }
    #orderIconsDialog::backdrop { background:rgba(30,25,15,.45); }
    .oi-head { display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:16px; }
    .oi-head h2 { margin:0; font-size:20px; }
    .oi-close { margin-left:auto; background:none; border:0; font-size:24px; line-height:1; cursor:pointer; color:var(--ink-2); padding:4px 8px; }
    .oi-row { display:grid; grid-template-columns:56px minmax(0,1fr); align-items:start; gap:8px; padding:6px 0; }
    .oi-row > .order-indicator { justify-self:start; cursor:default; }
    .oi-main { flex:1 1 auto; min-width:0; }
    .oi-label { line-height:25px; }
    .oi-item { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:4px; }
    .oi-item .oi-text { flex:1 1 260px; min-width:0; overflow-wrap:anywhere; }
    .oi-item a { color:var(--accent); font-weight:600; }
    .oi-copy { display:flex; gap:6px; flex-wrap:wrap; }
    .oi-copy .btn { padding:4px 10px; font-size:12px; }
    .oi-track { display:flex; align-items:center; gap:10px; margin-top:6px; font-size:13px; }
    .oi-bar { width:160px; height:8px; border-radius:99px; background:#eef0f6; overflow:hidden; flex:0 0 auto; }
    .oi-bar span { display:block; height:100%; border-radius:99px; background:var(--accent); }
    .oi-bar.bad span { background:var(--danger-ink); }
    .oi-bar.ok span { background:#137333; }
    .oi-muted { color:var(--ink-3, #8a8f98); }
    .oi-note { font-size:12px; color:var(--ink-2); margin-top:3px; }
    .oi-foot { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-top:18px; }
    .oi-all { margin-top:14px; padding-top:12px; border-top:1px solid var(--line); }
    .oi-all h3 { margin:10px 0 4px; font-size:13px; color:var(--ink-2); }
    .oi-all .oi-row { padding:3px 0; }
    /* ===== Wygląd listy (unslop, wersja 2): spokojna rama, kolor tylko w statusach, przewoźnikach i pasku dnia. ===== */
    .page-title-row h1 { font-size:30px; font-weight:500; letter-spacing:-.01em; }
    .orders-layout { grid-template-columns:220px minmax(0,1fr); gap:24px; }
    /* Panel boczny to nawigacja na tle strony, nie osobna karta. */
    @media (min-width:821px) {
        .orders-side { background:transparent; border:0; box-shadow:none; padding:0; }
        .orders-side .side-search { background:var(--surface); border-color:var(--line); height:40px; margin-bottom:12px; }
        .orders-side .side-item { height:34px; }
        .orders-side .side-item.active { background:var(--surface); color:var(--ink); box-shadow:0 0 0 1px var(--line), 0 1px 2px rgba(30,25,15,.05); }
        .orders-side .side-item.active .side-count.has { color:var(--ink); }
        .orders-side .side-sep { margin:8px 10px; }
        .orders-stats { display:none; }
    }
    /* Pasek dnia */
    .orders-band { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:32px; align-items:end; margin:0 0 24px; padding:20px 24px;
        background:var(--surface); border:1px solid var(--line); border-radius:14px; box-shadow:var(--shadow); }
    .band-flow { display:flex; gap:28px; min-width:0; overflow-x:auto; scrollbar-width:none; }
    .band-group { display:flex; flex-direction:column; gap:8px; flex:none; }
    .band-group + .band-group { padding-left:28px; border-left:1px solid var(--line); }
    .band-group-label { font-size:12px; color:var(--ink-3); }
    .band-tiles { display:flex; gap:4px; margin-left:-10px; }
    .band-tile { --tone:var(--ink-3); display:flex; flex-direction:column; gap:8px; padding:8px 10px; border-radius:10px; color:var(--ink); text-decoration:none; transition:background .15s cubic-bezier(.22,1,.36,1); }
    .band-tile:hover, .band-tile.on { background:var(--surface-2); }
    .band-tile-label { display:inline-flex; align-items:center; gap:6px; font-size:13px; color:var(--ink-2); white-space:nowrap; }
    .band-dot { width:8px; height:8px; border-radius:50%; background:var(--tone); flex:none; }
    .band-tile b { font-size:30px; font-weight:500; line-height:1; font-variant-numeric:tabular-nums; }
    .band-tile.is-zero b { color:var(--ink-3); }
    .band-tile.is-zero .band-dot { opacity:.35; }
    .band-tile.tone-todo { --tone:var(--accent); }
    .band-tile.tone-warn { --tone:#e3a73f; }
    .band-tile.tone-ready { --tone:#2f8f5b; }
    .band-tile.tone-transit { --tone:#1d5fb8; }
    .band-tile.tone-bad { --tone:#b3261e; }
    .band-tile.tone-bad b { color:#b3261e; }
    /* Liczby sprzedaży z boku jako spokojna kolumna - pierwsze miejsce mają liczby do zrobienia. */
    .orders-band .band-stats { grid-template-columns:auto auto; gap:6px 20px; align-items:baseline; align-self:center; }
    .orders-band .band-fig { display:contents; }
    .orders-band .band-fig span { font-size:13px; }
    .orders-band .band-fig b { font-size:15px; text-align:right; }
    .orders-band .band-chart { grid-column:1 / -1; }
    .orders-band .band-chart svg { height:28px; width:150px; }
    @media (max-width:1500px) { .orders-band .band-chart { display:none; } }
    @media (max-width:1280px) { .orders-band { grid-template-columns:minmax(0,1fr); } .orders-band .band-stats { display:none; } }
    .band-stats { display:grid; grid-template-columns:repeat(3, auto) 200px; gap:24px; align-items:end; color:inherit; text-decoration:none;
        padding:8px 12px; margin:-8px -12px; border-radius:10px; transition:background .15s cubic-bezier(.22,1,.36,1); }
    .band-stats:hover { background:var(--surface-2); }
    .band-fig { display:flex; flex-direction:column; gap:4px; }
    .band-fig span { font-size:12px; color:var(--ink-2); white-space:nowrap; }
    .band-fig b { font-size:22px; font-weight:500; line-height:1; font-variant-numeric:tabular-nums; }
    .band-chart svg { display:block; height:44px; }
    /* Tabela: pasek akcji jako spokojny rząd narzędzi, aktywny dopiero po zaznaczeniu. */
    @media (min-width:821px) {
        .orders-list-card { padding:0; border-radius:14px; overflow:hidden; }
        .orders-list-card .actionbar { margin:0; padding:12px 16px; border:0; border-bottom:1px solid var(--line); border-radius:0; background:var(--surface); }
        .orders-list-card .actionbar .btn, .orders-list-card .actionbar .flag-btn { opacity:.5; transition:opacity .15s cubic-bezier(.22,1,.36,1), background .15s; }
        body.orders-has-selection .orders-list-card .actionbar .btn, body.orders-has-selection .orders-list-card .actionbar .flag-btn { opacity:1; }
        .orders-list-card .actionbar:focus-within .btn, .orders-list-card .actionbar:focus-within .flag-btn { opacity:1; }
        body.orders-has-selection .actionbar-count { color:var(--ink); font-weight:500; }
        .orders-table th:first-child, .orders-table td:first-child { padding-left:20px; }
        .orders-table th:last-child, .orders-table td:last-child { padding-right:16px; }
        .orders-table tr.orders-head th { padding-top:12px; padding-bottom:12px; background:var(--surface-2); }
        .orders-table td { padding-top:14px; padding-bottom:14px; }
        .orders-table tr:last-child td { border-bottom:0; }
        /* Znak rozpoznawczy: pasek koloru statusu na lewej krawędzi wiersza, jak etykieta na paczce. */
        .orders-table tr:not(.orders-head) td:first-child { box-shadow:inset 3px 0 0 var(--st); }
        .orders-table td[data-col="actions"] .row-act { opacity:0; transition:opacity .15s cubic-bezier(.22,1,.36,1); }
        .orders-table tr:hover td[data-col="actions"] .row-act, .orders-table td[data-col="actions"] .row-act:focus-visible { opacity:1; }
        .orders-perpage { padding:0 0 16px; }
        .orders-list-card .pager, .orders-list-card nav { padding:0 16px; }
    }
    .status-pill { height:auto; padding:0; background:transparent; font-size:13px; gap:8px; }
    .order-indicator.ok, .order-indicator.info, .order-indicator.transit, .order-indicator.partial { background:transparent; box-shadow:inset 0 0 0 1px var(--line); }
    .order-indicator.ok:hover, .order-indicator.info:hover, .order-indicator.transit:hover, .order-indicator.partial:hover { background:var(--surface-2); }
    .order-indicator.warn:hover { background:#ffe9b8; }
    .order-indicator.bad:hover { background:#b3261e; }
    .order-indicator.todo:hover { background:#c25e00; }
    .col-amt { font-family:var(--font-ui); font-size:15px; }
    .col-cur { font-size:11px; color:var(--ink-3); font-weight:500; }
    .col-date { font-size:13px; color:var(--ink); }
    .orders-table td[data-col="actions"] .btn.secondary { background:transparent; box-shadow:inset 0 0 0 1px var(--line); }
    .orders-table td[data-col="actions"] .btn.secondary:hover { background:var(--surface-2); }
    /* Telefon: karta z paskiem statusu po lewej i spokojnym paskiem dnia nad listą. */
    @media (max-width:820px) {
        .page-title-row h1 { font-size:26px; }
        /* Na telefonie zamówienia mają być zaraz pod wyszukiwarką - liczby w jednym rzędzie, przewijanym w bok. */
        .orders-band { display:block; padding:0; margin:-4px 0 8px; background:transparent; border:0; box-shadow:none; }
        .band-stats, .band-group-label { display:none; }
        .band-flow { gap:6px; padding:0 0 2px; }
        .band-flow::-webkit-scrollbar { display:none; }
        .band-group, .band-tiles { flex-direction:row; gap:6px; flex:none; margin:0; }
        .band-group + .band-group { padding-left:0; border-left:0; }
        .band-tile { flex-direction:row; align-items:center; gap:6px; min-width:0; margin:0; padding:6px 12px; border-radius:999px;
            background:var(--surface); box-shadow:inset 0 0 0 1px var(--line); }
        .band-tile b { font-size:15px; }
        .band-tile-label { color:var(--ink); }
        .orders-table tr:not(.orders-head) { box-shadow:inset 3px 0 0 var(--st), var(--shadow); border-radius:14px; padding:16px 16px 16px 20px; }
        .orders-table td[data-col="status"] > span:first-child { height:auto; padding:0; font-size:13px; }
        .orders-table td[data-col="amount"] { font-size:20px; }
        .orders-table td[data-col="date"] { font-size:12px; color:var(--ink-2); }
        /* Nazwa konta/sklepu w osobnej linii pod kanałem, w całości (zawija się zamiast ucinać do „AWIEN S…”). */
        .orders-table td[data-col="source"] { display:flex; flex-direction:column; align-items:flex-start; justify-content:center; gap:2px; min-width:0; }
        .orders-table td[data-col="source"] .source-sub { margin:0 0 0 28px; max-width:none; min-width:0; white-space:normal; overflow:visible; overflow-wrap:anywhere; line-height:1.3; }
    }
    /* Szybki podgląd zamówienia (oko w wierszu): okienko przy wierszu na komputerze, arkusz od dołu na telefonie. */
    .orders-table td[data-col="actions"] .btn.order-peek { width:32px; padding:0 !important; justify-content:center; margin-right:4px; color:var(--ink-2); }
    .orders-table td[data-col="actions"] .order-peek[aria-expanded="true"] { background:var(--surface-2); color:var(--ink); box-shadow:inset 0 0 0 1px var(--ink-3); }
    .peek-pop { position:fixed; z-index:1000; width:400px; max-width:calc(100vw - 16px); max-height:min(560px, calc(100vh - 16px)); display:flex; flex-direction:column;
        background:var(--surface); color:var(--ink); border-radius:12px; box-shadow:0 0 0 1px var(--line), 0 18px 48px -12px rgba(20,18,12,.32);
        opacity:0; transform:translateY(4px); transition:opacity .14s cubic-bezier(.22,1,.36,1), transform .14s cubic-bezier(.22,1,.36,1); font-size:13px; }
    .peek-pop.is-open { opacity:1; transform:none; }
    .peek-pop[hidden] { display:none; }
    .peek-head { display:flex; align-items:center; gap:8px; padding:14px 16px 10px; border-bottom:1px solid var(--line); }
    .peek-head strong { font-size:15px; font-weight:600; white-space:nowrap; }
    .peek-head .peek-cust { color:var(--ink-2); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; min-width:0; flex:1; }
    .peek-close { border:0; background:transparent; color:var(--ink-2); width:28px; height:28px; margin:-6px -8px -6px 0; border-radius:8px; cursor:pointer; font-size:18px; line-height:28px; flex:none; align-self:center; }
    .peek-close:hover { background:var(--surface-2); color:var(--ink); }
    .peek-body { overflow-y:auto; padding:4px 16px; overscroll-behavior:contain; }
    .peek-item { display:grid; grid-template-columns:44px minmax(0,1fr) auto; gap:12px; align-items:center; padding:10px 0; }
    .peek-item + .peek-item { border-top:1px solid var(--line); }
    .peek-thumb { width:44px; height:44px; border-radius:8px; object-fit:cover; background:var(--surface-2); box-shadow:inset 0 0 0 1px var(--line); display:block; }
    .peek-thumb.is-empty { display:flex; align-items:center; justify-content:center; color:var(--ink-3); }
    .peek-name { font-weight:500; line-height:1.3; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
    .peek-sub { margin-top:3px; color:var(--ink-2); font-size:12px; line-height:1.35; }
    .peek-sub b { font-weight:500; color:var(--ink); }
    .peek-from { margin-top:3px; font-size:11px; color:var(--ink-3); }
    .peek-qty { font-size:15px; font-weight:600; font-variant-numeric:tabular-nums; white-space:nowrap; text-align:right; }
    .peek-qty.many { color:var(--accent); }
    .peek-qty small { display:block; font-size:11px; font-weight:400; color:var(--ink-3); }
    .peek-more { padding:8px 0 10px; color:var(--ink-2); font-size:12px; border-top:1px solid var(--line); }
    .peek-info { display:grid; grid-template-columns:auto minmax(0,1fr); gap:6px 12px; padding:10px 16px; border-top:1px solid var(--line); background:var(--surface-2); }
    .peek-info dt { color:var(--ink-3); font-size:12px; padding-top:1px; }
    .peek-info dd { margin:0; line-height:1.4; overflow-wrap:anywhere; }
    .peek-info dd small { display:block; color:var(--ink-2); font-size:12px; }
    .peek-note { margin:0; padding:8px 10px; border-radius:8px; background:#fff4d6; color:#5c4100; white-space:pre-line; max-height:7.2em; overflow:auto; }
    .peek-foot { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:10px 16px 12px; border-top:1px solid var(--line); border-radius:0 0 12px 12px; }
    .peek-foot .peek-sum { color:var(--ink-2); }
    .peek-foot .peek-sum b { color:var(--ink); font-weight:600; }
    .peek-foot a { font-weight:500; white-space:nowrap; }
    .peek-state { padding:22px 0; color:var(--ink-2); text-align:center; }
    .peek-backdrop { position:fixed; inset:0; z-index:999; background:rgba(20,18,12,.36); }
    .peek-backdrop[hidden] { display:none; }
    @media (max-width:820px) {
        .orders-table td[data-col="actions"] .btn.order-peek { width:40px; height:40px; margin-right:0; }
        .peek-pop { left:0 !important; right:0 !important; top:auto !important; bottom:0 !important; width:auto; max-width:none; max-height:78vh;
            border-radius:16px 16px 0 0; transform:translateY(24px); padding-bottom:env(safe-area-inset-bottom); }
        .peek-pop.is-open { transform:none; }
        .peek-pop::before { content:""; display:block; width:40px; height:4px; border-radius:2px; background:var(--line); margin:8px auto 0; }
        .peek-head { padding-top:8px; }
        .peek-close { width:40px; height:40px; line-height:40px; font-size:22px; }
        .peek-item { grid-template-columns:52px minmax(0,1fr) auto; }
        .peek-thumb { width:52px; height:52px; }
        .peek-name { font-size:14px; }
        .peek-foot a { padding:10px 14px; border-radius:10px; background:var(--accent); color:#fff; text-decoration:none; }
    }
</style>
CSS;
require __DIR__ . '/header.php';
?>

<?php if (!empty($fIds)): ?>
<div class="flash" style="background:var(--info-bg,#e8f0fe);color:var(--info-ink,#1a56db)">
    Pokazuję tylko wybrane zamówienia (<?= count($fIds) ?>), np. z System → Kontrola stanu. <a href="index.php">Pokaż wszystkie</a>
</div>
<?php endif; ?>
<?php if ($noTable): ?>
<div class="flash err">
    Tabela <code>woo_orders</code> jeszcze nie istnieje. Powstanie automatycznie przy
    najbliższym połączeniu z bazą (auto-migracja). Odśwież stronę za chwilę.
</div>
<?php elseif (!empty($queryError)): ?>
<div class="flash err">
    Nie udało się pobrać listy zamówień — błąd zapytania do bazy.
    <?php if (isAdmin()): ?>
        <div style="margin-top:6px;font-size:12px;font-family:ui-monospace,monospace;word-break:break-all"><?= htmlspecialchars($queryError) ?></div>
    <?php endif; ?>
    <div style="margin-top:6px;font-size:12px">Spróbuj wyczyścić filtry: <a href="index.php">pokaż wszystkie zamówienia</a>.</div>
</div>
<?php endif; ?>

<?php
// Link statusu panelu bocznego: zachowuje widok i pozostałe filtry, podmienia status.
$qsBase = $_GET;
unset($qsBase['status'], $qsBase['p']);
$statusLink = static function (?string $key) use ($qsBase): string {
    $qs = $qsBase;
    if ($key !== null) { $qs['status'] = $key; } else { unset($qs['status']); }
    return 'index.php' . ($qs ? '?' . http_build_query($qs) : '');
};
// Link widoku (aktywne/archiwum/kosz) - czyści filtr statusu i stronę.
$viewLink = static function (string $v): string {
    return 'index.php' . ($v === 'active' ? '' : ('?view=' . $v));
};
// Telefon: statusy są zwinięte pod przyciskiem z aktualnie wybraną pozycją.
$currentSide = ['label' => t('orders.side.all'), 'color' => null, 'count' => $view === 'active' ? (int) $ordersTotal : 0];
if ($view === 'archived') {
    $currentSide = ['label' => t('orders.side.archive'), 'color' => null, 'count' => (int) $lifeCounts['archived']];
} elseif ($view === 'trashed') {
    $currentSide = ['label' => t('orders.side.trash'), 'color' => null, 'count' => (int) $lifeCounts['trashed']];
} elseif ($fStatus === \Pase\Services\OrderPipeline::OPEN) {
    $currentSide = ['label' => t('orders.pipe.realize'), 'color' => null, 'count' => (int) ($pipeCounts['realize'] ?? 0)];
} elseif ($fStatus !== '') {
    foreach ($statusList as $s) {
        if ($s['status_key'] === $fStatus) {
            $currentSide = ['label' => $s['label'], 'color' => $s['color'] ?? '#888', 'count' => (int) ($statusCounts[$fStatus] ?? 0)];
            break;
        }
    }
}
// Ukryte pola dla mini-wyszukiwarki w panelu bocznym - zachowują pozostałe filtry.
$searchHidden = $_GET;
unset($searchHidden['q'], $searchHidden['p']);
?>

<div class="orders-layout">
<div class="orders-side-col">
<!-- ===== Panel boczny ===== -->
<aside class="orders-side">
    <form method="get" class="side-search" role="search">
        <?php foreach ($searchHidden as $k => $v): if (is_array($v)) { continue; } ?>
            <input type="hidden" name="<?= htmlspecialchars((string) $k) ?>" value="<?= htmlspecialchars((string) $v) ?>">
        <?php endforeach; ?>
        <button type="submit" class="side-search-submit" title="<?= htmlspecialchars(t('orders.search')) ?>" aria-label="<?= htmlspecialchars(t('orders.search')) ?>">
            <svg class="side-search-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        </button>
        <input type="search" name="q" id="ordersSearchInput" value="<?= htmlspecialchars($q) ?>" placeholder="<?= htmlspecialchars(t('orders.search')) ?>" class="side-search-input" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-form-type="other">
        <button type="submit" id="ordersSearchClear" class="side-search-clear" title="Wyczyść wyszukiwanie" aria-label="Wyczyść wyszukiwanie" <?= $q === '' ? 'hidden' : '' ?> onclick="document.getElementById('ordersSearchInput').value='';">
            <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
        </button>
    </form>
    <button type="button" class="side-nav-toggle" id="ordersSideNavToggle" aria-expanded="false" aria-controls="ordersSideNav">
        <span class="side-label">
            <?php if ($currentSide['color'] !== null): ?>
                <span class="side-dot" style="background:<?= htmlspecialchars($currentSide['color']) ?>"></span>
            <?php endif; ?>
            <span class="side-nav-toggle-prefix"><?= htmlspecialchars(t('orders.side.status')) ?>:</span>
            <?= htmlspecialchars($currentSide['label']) ?>
        </span>
        <span class="side-nav-toggle-end">
            <?php if ($currentSide['count'] > 0): ?><span class="side-count has"><?= $currentSide['count'] ?></span><?php endif; ?>
            <svg class="filters-toggle-chevron" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
        </span>
    </button>
    <div class="side-nav" id="ordersSideNav">
    <div class="side-sep"></div>
    <a href="<?= htmlspecialchars($statusLink(null)) ?>" class="side-item <?= ($view === 'active' && $fStatus === '') ? 'active' : '' ?>">
        <span class="side-label">
            <svg class="side-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="3.5" rx="1"/><rect x="3" y="10.25" width="18" height="3.5" rx="1"/><rect x="3" y="15.5" width="18" height="3.5" rx="1"/></svg>
            <?= htmlspecialchars(t('orders.side.all')) ?>
        </span>
        <span class="side-count<?= $view === 'active' ? ' has' : '' ?>"><?= $view === 'active' ? (int) $ordersTotal : (int) $lifeCounts['active'] ?></span>
    </a>
    <div class="side-sep"></div>
    <?php if ($view === 'active'): ?>
        <?php foreach ($statusList as $s): $k = $s['status_key']; $n = $statusCounts[$k] ?? 0; ?>
            <a href="<?= htmlspecialchars($statusLink($k)) ?>" class="side-item <?= $fStatus === $k ? 'active' : '' ?>">
                <span class="side-label">
                    <span class="side-dot" style="background:<?= htmlspecialchars($s['color'] ?? '#888') ?>"></span>
                    <?= htmlspecialchars($s['label']) ?>
                </span>
                <span class="side-count<?= $n > 0 ? ' has' : '' ?>"><?= $n > 0 ? (int) $n : '–' ?></span>
            </a>
        <?php endforeach; ?>
        <a href="statuses.php" class="side-item side-manage">
            <svg class="side-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 4.5v2M12 17.5v2M4.5 12h2M17.5 12h2M6.8 6.8l1.4 1.4M15.8 15.8l1.4 1.4M17.2 6.8l-1.4 1.4M8.2 15.8l-1.4 1.4"/></svg>
            <?= htmlspecialchars(t('orders.side.manage')) ?>
        </a>
    <?php else: ?>
        <a href="<?= htmlspecialchars($viewLink('active')) ?>" class="side-item">
            <span class="side-label">
                <svg class="side-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 19l-7-7 7-7"/><path d="M4 12h16"/></svg>
                <?= htmlspecialchars(t('orders.side.back')) ?>
            </span>
        </a>
    <?php endif; ?>
    <div class="side-sep"></div>
    <a href="<?= htmlspecialchars($viewLink('archived')) ?>" class="side-item <?= $view === 'archived' ? 'active' : '' ?>">
        <span class="side-label">
            <svg class="side-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="7" width="18" height="13" rx="1.5"/><path d="M3 7l2-4h14l2 4"/><path d="M9 12h6"/></svg>
            <?= htmlspecialchars(t('orders.side.archive')) ?>
        </span>
        <span class="side-count<?= $lifeCounts['archived'] > 0 ? ' has' : '' ?>"><?= $lifeCounts['archived'] > 0 ? (int) $lifeCounts['archived'] : '–' ?></span>
    </a>
    <a href="<?= htmlspecialchars($viewLink('trashed')) ?>" class="side-item <?= $view === 'trashed' ? 'active' : '' ?>">
        <span class="side-label">
            <svg class="side-icon" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16"/><path d="M9 7V4h6v3"/><path d="M6 7l1 13h10l1-13"/><path d="M10 11v6M14 11v6"/></svg>
            <?= htmlspecialchars(t('orders.side.trash')) ?>
        </span>
        <span class="side-count<?= $lifeCounts['trashed'] > 0 ? ' has' : '' ?>"><?= $lifeCounts['trashed'] > 0 ? (int) $lifeCounts['trashed'] : '–' ?></span>
    </a>
    </div><!-- /side-nav -->
</aside>

<!-- ===== Widget statystyk ===== -->
<div class="card orders-stats">
    <a href="statistics.php" class="stats-widget-link" title="<?= htmlspecialchars(t('stats.widget_link')) ?>">
        <div class="stats-row">
            <span class="stats-label"><?= htmlspecialchars(t('orders.stats.today')) ?></span>
            <span class="stats-value"><?= (int) $statsToday ?></span>
        </div>
        <div class="stats-row">
            <span class="stats-label"><?= htmlspecialchars(t('orders.stats.last30')) ?></span>
            <span class="stats-value"><?= (int) $statsLast30 ?></span>
        </div>
        <div class="stats-row">
            <span class="stats-label"><?= htmlspecialchars(t('orders.stats.month')) ?></span>
            <span class="stats-value"><?= (int) $statsMonth ?></span>
        </div>
        <?php $chart = ordersSparkChart($dailyCounts, t('orders.stats.chart')); ?>
        <?php if ($chart !== ''): ?>
            <div class="stats-chart"><?= $chart ?></div>
        <?php endif; ?>
        <div class="stats-widget-cta">
            <?= htmlspecialchars(t('stats.widget_link')) ?>
            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg>
        </div>
    </a>
</div>
</div><!-- /orders-side-col -->

<!-- ===== Treść (filtry + lista) ===== -->
<div class="orders-main">

<?php // Okno „Dodaj skrót” i skrypt skrótów z wiersza tytułu (_shortcuts.php przed header.php). ?>
<?php require __DIR__ . '/_shortcuts_panel.php'; ?>

<?php if ($pipeCounts !== null && $ordersTotal > 0): ?>
<?php
// Pasek nad listą: najpierw to, co trzeba zrobić (do realizacji, do spakowania), potem gdzie są paczki
// z ostatnich 30 dni. Każda liczba otwiera listę z tym samym filtrem (Services\OrderPipeline).
$pipeOpen = \Pase\Services\OrderPipeline::openStatusKeys($statusList);
$pipeSub = [];
foreach ($statusList as $s) {
    if (in_array($s['status_key'], $pipeOpen, true)) { $pipeSub[] = $s['label'] . ' ' . (int) ($statusCounts[$s['status_key']] ?? 0); }
}
$pipeLink = static fn(array $qs): string => 'index.php?' . http_build_query($qs);
$pipeOn = static fn(array $qs): bool => (string) ($_GET['status'] ?? '') === (string) ($qs['status'] ?? '')
    && (string) ($_GET['need_shipping'] ?? '') === (string) ($qs['need_shipping'] ?? '');
$pipeGroups = [
    // Kolejność pracy: zamówienie w realizacji → etykieta → pakowanie (paczka z etykietą, jeszcze nie nadana) → u przewoźnika.
    // 'key' = liczba z OrderPipeline::counts(), 'label' = tekst orders.pipe.<label>.
    ['label' => t('orders.pipe.todo'), 'tiles' => [
        ['key' => 'realize', 'label' => 'realize', 'tone' => 'todo', 'qs' => ['status' => 'open'], 'sub' => implode(' · ', $pipeSub)],
        ['key' => 'pack', 'label' => 'nolabel', 'tone' => 'warn', 'qs' => ['status' => 'open', 'need_shipping' => '1'], 'sub' => t('orders.pipe.nolabel_sub')],
        ['key' => 'created', 'label' => 'pack', 'tone' => 'ready', 'qs' => ['need_shipping' => 'created', 'date_from' => $pipeSince], 'sub' => t('orders.pipe.pack_sub')],
    ]],
    ['label' => t('orders.pipe.parcels', ['days' => \Pase\Services\OrderPipeline::SHIPMENT_DAYS]), 'tiles' => [
        ['key' => 'on_the_way', 'label' => 'on_the_way', 'tone' => 'transit', 'qs' => ['need_shipping' => 'on_the_way', 'date_from' => $pipeSince], 'sub' => t('orders.pipe.on_the_way_sub')],
        ['key' => 'pickup', 'label' => 'pickup', 'tone' => 'transit', 'qs' => ['need_shipping' => 'pickup', 'date_from' => $pipeSince], 'sub' => t('orders.pipe.pickup_sub')],
        ['key' => 'problem', 'label' => 'problem', 'tone' => 'bad', 'qs' => ['need_shipping' => 'problem', 'date_from' => $pipeSince], 'sub' => t('orders.pipe.problem_sub')],
    ]],
];
?>
<section class="orders-band" aria-label="<?= htmlspecialchars(t('orders.pipe.aria')) ?>">
    <div class="band-flow">
        <?php foreach ($pipeGroups as $g): ?>
            <div class="band-group">
                <div class="band-group-label"><?= htmlspecialchars($g['label']) ?></div>
                <div class="band-tiles">
                    <?php foreach ($g['tiles'] as $tile): $n = (int) $pipeCounts[$tile['key']];
                        // Problem tylko, gdy jest - zero problemów nie musi zajmować miejsca.
                        if ($tile['key'] === 'problem' && $n === 0) { continue; } ?>
                        <?php // Ponowne kliknięcie zaznaczonego kafelka odznacza go (lista bez filtrów). ?>
                        <a href="<?= htmlspecialchars($pipeOn($tile['qs']) ? 'index.php' : $pipeLink($tile['qs'])) ?>" class="band-tile tone-<?= $tile['tone'] ?><?= $n === 0 ? ' is-zero' : '' ?><?= $pipeOn($tile['qs']) ? ' on' : '' ?>" data-pipe="<?= $tile['key'] ?>" title="<?= htmlspecialchars($pipeOn($tile['qs']) ? t('orders.pipe.off') : $tile['sub']) ?>"<?= $pipeOn($tile['qs']) ? ' aria-current="true"' : '' ?>>
                            <span class="band-tile-label"><span class="band-dot"></span><?= htmlspecialchars(t('orders.pipe.' . $tile['label'])) ?></span>
                            <b><?= $n ?></b>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <a class="band-stats" href="statistics.php" title="<?= htmlspecialchars(t('stats.widget_link')) ?>">
        <span class="band-fig"><span><?= htmlspecialchars(t('orders.stats.today')) ?></span><b><?= (int) $statsToday ?></b></span>
        <span class="band-fig"><span><?= htmlspecialchars(t('orders.stats.last30')) ?></span><b><?= (int) $statsLast30 ?></b></span>
        <span class="band-fig"><span><?= htmlspecialchars(t('orders.stats.month')) ?></span><b><?= (int) $statsMonth ?></b></span>
        <span class="band-chart"><?= ordersSparkChart($dailyCounts, t('orders.stats.chart')) ?></span>
    </a>
</section>
<?php endif; ?>

<!-- ===== Filtry ===== -->
<div class="card" id="ordersFilterBar"<?= $hasActiveFilters ? '' : ' hidden' ?>>
    <form method="get">
        <input type="hidden" name="q" id="ordersFilterFormQ" value="<?= htmlspecialchars($q) ?>">
        <?php if ($sortColumn !== null): /* filtrowanie nie gubi wybranego sortowania */ ?>
            <input type="hidden" name="sort" value="<?= htmlspecialchars($sortColumn) ?>">
            <input type="hidden" name="dir" value="<?= htmlspecialchars($sortDir) ?>">
        <?php endif; ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px">
            <div>
                <label style="font-size:12px;color:var(--ink-2);display:block"><?= htmlspecialchars(t('orders.status')) ?></label>
                <select name="status" style="width:100%">
                    <option value="">— <?= htmlspecialchars(t('common.all')) ?> —</option>
                    <option value="<?= \Pase\Services\OrderPipeline::OPEN ?>" <?= $fStatus === \Pase\Services\OrderPipeline::OPEN ? 'selected' : '' ?>><?= htmlspecialchars(t('orders.pipe.realize_option')) ?></option>
                    <?php foreach ($statusList as $s): ?>
                        <option value="<?= htmlspecialchars($s['status_key']) ?>" <?= $fStatus === $s['status_key'] ? 'selected' : '' ?>><?= htmlspecialchars($s['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <?php
                // Źródło zamówienia: najpierw cała platforma, pod nią konkretne konta.
                // Etykiety typów trzymamy zgodne z plakietką w kolumnie "Źródło"
                // (sourceBadge w _orders_table.php), żeby filtr i lista mówiły tym samym językiem.
                $sourceTypeLabels = ['woocommerce' => 'WooCommerce', 'allegro' => 'Allegro', 'wfirma' => 'wFirma'];
                $accountsByType = [];
                foreach ($sourceAccounts as $account) {
                    $accountsByType[(string) $account['type']][] = $account;
                }
                ?>
                <label style="font-size:12px;color:var(--ink-2);display:block">Źródło</label>
                <select name="source" style="width:100%">
                    <option value="">— <?= htmlspecialchars(t('common.all')) ?> —</option>
                    <?php foreach ($accountsByType as $sourceType => $accounts): ?>
                        <?php $typeLabel = $sourceTypeLabels[$sourceType] ?? ucfirst((string) $sourceType); ?>
                        <optgroup label="<?= htmlspecialchars($typeLabel) ?>">
                            <option value="type:<?= htmlspecialchars((string) $sourceType) ?>" <?= $fSource === 'type:' . $sourceType ? 'selected' : '' ?>>
                                Wszystkie: <?= htmlspecialchars($typeLabel) ?>
                            </option>
                            <?php foreach ($accounts as $account): ?>
                                <option value="acc:<?= (int) $account['id'] ?>" <?= $fSource === 'acc:' . $account['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string) $account['name']) ?><?= (int) $account['is_active'] === 0 ? ' (nieaktywne)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                    <option value="manual" <?= $fSource === 'manual' ? 'selected' : '' ?>>Dodane ręcznie w CRM</option>
                    <?php if ($hasOrdersWithoutSource): ?>
                        <option value="none" <?= $fSource === 'none' ? 'selected' : '' ?>>— bez przypisanego źródła —</option>
                    <?php endif; ?>
                </select>
            </div>
            <div>
                <label style="font-size:12px;color:var(--ink-2);display:block"><?= htmlspecialchars(t('orders.date_from')) ?></label>
                <input type="date" name="date_from" value="<?= htmlspecialchars($fDateFrom) ?>" style="width:100%">
            </div>
            <div>
                <label style="font-size:12px;color:var(--ink-2);display:block"><?= htmlspecialchars(t('orders.date_to')) ?></label>
                <input type="date" name="date_to" value="<?= htmlspecialchars($fDateTo) ?>" style="width:100%">
            </div>
            <div>
                <label style="font-size:12px;color:var(--ink-2);display:block"><?= htmlspecialchars(t('orders.total_min')) ?></label>
                <input type="number" step="0.01" name="total_min" value="<?= htmlspecialchars($fTotalMin) ?>" style="width:100%">
            </div>
            <div>
                <label style="font-size:12px;color:var(--ink-2);display:block"><?= htmlspecialchars(t('orders.total_max')) ?></label>
                <input type="number" step="0.01" name="total_max" value="<?= htmlspecialchars($fTotalMax) ?>" style="width:100%">
            </div>
        </div>
        <?php
        // Dostawa: przewoźnik („Wszystkie: InPost” - jak logo w kolumnie „Dostawa”) i pod nim metody dostawy klientów.
        $deliveryFilter = ['' => 'Wszystkie'];
        foreach ($deliveryOptions['carriers'] as $carrierKey => $carrier) {
            $group = ['c:' . $carrierKey => 'Wszystkie: ' . $carrier['label']];
            foreach ($carrier['methods'] as $method) { $group['m:' . $method] = $method; }
            $deliveryFilter[$carrier['label']] = $group;
        }
        if ($deliveryOptions['other'] !== []) {
            $otherGroup = [];
            foreach ($deliveryOptions['other'] as $method) { $otherGroup['m:' . $method] = $method; }
            $deliveryFilter['Inne'] = $otherGroup;
        }
        $deliveryFilter['none'] = 'Bez metody dostawy';
        ?>
        <div style="display:flex;flex-wrap:wrap;gap:16px;margin-top:14px">
            <?php foreach ([
                'invoice_issued' => ['Faktura', $fInvoiceIssued, ['' => 'Wszystkie', '1' => 'Wystawiona', '0' => 'Niewystawiona']],
                'receipt_issued' => ['Paragon', $fReceiptIssued, ['' => 'Wszystkie', '1' => 'Wystawiony', '0' => 'Niewystawiony']],
                'unread' => ['Wiadomości', $fUnread ? '1' : '', ['' => 'Wszystkie', '1' => 'Z nieprzeczytanymi']],
                'need_invoice' => ['Żądanie faktury', $fNeedInvoice ? '1' : '', ['' => 'Wszystkie', '1' => 'Wymagana i niewystawiona']],
                'need_shipping' => ['Wysyłka', $fShipping, ['' => 'Wszystkie', '1' => 'Wymaga wysyłki']
                    + array_map(static fn(array $f): string => $f[0], \Pase\Services\OrderIndicators::TRACKING_FILTERS)
                    + array_map(static fn(array $f): string => $f[0], \Pase\Services\OrderIndicators::TRACKING_GROUPS)],
                'delivery' => ['Dostawa', $fDelivery, $deliveryFilter],
                'unpaid' => ['Płatność', $fUnpaid ? '1' : '', ['' => 'Wszystkie', '1' => 'Nieopłacone / pobranie']],
                'need_receipt' => ['Paragon do wystawienia', $fNeedReceipt ? '1' : '', ['' => 'Wszystkie', '1' => 'Bez faktury i bez paragonu']],
            ] as $filterName => [$filterLabel, $filterValue, $filterOptions]): ?>
                <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;color:var(--ink-2)">
                    <?= htmlspecialchars($filterLabel) ?>
                    <select name="<?= $filterName ?>">
                        <?php foreach ($filterOptions as $value => $label): ?>
                            <?php if (is_array($label)): /* grupa opcji, np. przewoźnik i jego metody dostawy */ ?>
                                <optgroup label="<?= htmlspecialchars((string) $value) ?>">
                                    <?php foreach ($label as $groupValue => $groupLabel): ?>
                                        <option value="<?= htmlspecialchars((string) $groupValue) ?>" <?= (string) $groupValue === $filterValue ? 'selected' : '' ?>><?= htmlspecialchars($groupLabel) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php else: ?>
                            <option value="<?= htmlspecialchars((string) $value) ?>" <?= (string) $value === $filterValue ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endforeach; ?>
        </div>
        <p style="margin-top:14px">
            <button class="btn" type="submit"><?= htmlspecialchars(t('common.filter')) ?></button>
            <a class="btn secondary" href="index.php"><?= htmlspecialchars(t('common.clear')) ?></a>
            <span id="ordersFoundText" style="color:var(--ink-2);font-size:13px;margin-left:10px"><?= htmlspecialchars(t('common.found', ['n' => $totalRows])) ?></span>
        </p>
    </form>
</div>

<?php if ($bulkFlash): ?><div class="flash ok"><?= htmlspecialchars($bulkFlash) ?></div><?php endif; ?>

<div id="ordersListRegion">
    <?php require __DIR__ . '/_orders_table.php'; ?>
</div>

</div><!-- /orders-main -->
</div><!-- /orders-layout -->

<?php // Telefon: skrypt niżej przenosi tu „Zaznacz wszystkie”, sortowanie, filtry i statusy (komputer - bez zmian). ?>
<div class="orders-drawer-backdrop" id="ordersDrawerBackdrop" data-no-pull-refresh></div>
<aside class="orders-drawer" id="ordersDrawer" aria-label="Filtry, statusy i sortowanie" aria-hidden="true" data-no-pull-refresh>
    <div class="orders-drawer-head">
        <strong><?= htmlspecialchars($PAGE_TITLE) ?></strong>
        <button type="button" class="orders-drawer-close" id="ordersDrawerClose" aria-label="Zamknij">×</button>
    </div>
    <div class="orders-drawer-body">
        <div class="orders-drawer-row" data-drawer-slot="tools"></div>
        <div class="orders-drawer-section-flat" data-drawer-slot="filters"></div>
        <section class="orders-drawer-section" data-drawer-slot="status"><h3><?= htmlspecialchars(t('orders.side.status')) ?></h3></section>
        <?php // Pusty panel skrótów nie zajmuje miejsca nad listą na telefonie - pierwszy skrót dodaje się stąd. ?>
        <section class="orders-drawer-section"><h3><?= htmlspecialchars(t('sc.title')) ?></h3>
            <button type="button" class="btn secondary" id="scAddDrawer"><?= htmlspecialchars(t('sc.add')) ?></button></section>
    </div>
</aside>

<dialog id="orderIconsDialog" aria-labelledby="orderIconsTitle">
    <div class="oi-head">
        <h2 id="orderIconsTitle">Opis ikon zamówienia</h2>
        <a class="btn" id="orderIconsOpen" href="#">Otwórz kartę zamówienia</a>
        <button type="button" class="oi-close" data-oi-close aria-label="Zamknij">×</button>
    </div>
    <div id="orderIconsBody"></div>
    <div id="orderIconsAll" class="oi-all" hidden></div>
    <div class="oi-foot">
        <button type="button" class="btn secondary" id="orderIconsAllToggle" aria-expanded="false">Pokaż wszystkie występujące ikony</button>
        <button type="button" class="btn secondary" data-oi-close>Zamknij</button>
    </div>
</dialog>
<script>
// Klik w ikonę statusu ($ / FV / PAR / ciężarówka) otwiera okienko z legendą ikon tego zamówienia
// oraz linkami do wFirma i śledzenia przesyłki (dane: order_icons.php). Ctrl/Cmd+klik działa jak zwykły link.
(function () {
    var ICONS = <?= json_encode(\Pase\Services\OrderIconDetails::ICON_PATHS, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
    var ICON_TEXT = <?= json_encode(\Pase\Services\OrderIconDetails::ICON_TEXT, JSON_HEX_TAG) ?>;
    var KIND_TITLES = { payment: 'Płatność', invoice: 'Faktura', receipt: 'Paragon', shipping: 'Wysyłka', note: 'Uwaga klienta' };
    var dialog = document.getElementById('orderIconsDialog');
    var body = document.getElementById('orderIconsBody');
    var allBox = document.getElementById('orderIconsAll');
    var allToggle = document.getElementById('orderIconsAllToggle');
    if (!dialog || !dialog.showModal) { return; }
    var requestNo = 0;

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined && text !== null) { e.textContent = text; }
        return e;
    }
    function icon(kind, state, svg) {
        var i = el('span', 'order-indicator ' + state + (ICON_TEXT[kind] ? ' has-text' : ''));
        i.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[kind] || svg || '') + '</svg>';
        if (ICON_TEXT[kind]) { i.appendChild(el('span', 'ind-txt', ICON_TEXT[kind])); }
        return i;
    }
    function copyBtn(label, value) {
        var b = el('button', 'btn secondary', label);
        b.type = 'button';
        if (!value) { b.disabled = true; b.title = 'Brak danych do skopiowania'; return b; }
        b.addEventListener('click', function () {
            var done = function () { b.textContent = 'Skopiowano ✓'; setTimeout(function () { b.textContent = label; }, 1500); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(value).then(done, function () { window.prompt('Skopiuj:', value); });
            } else {
                var t = el('textarea'); t.value = value; document.body.appendChild(t); t.select();
                try { document.execCommand('copy'); done(); } catch (e) { window.prompt('Skopiuj:', value); }
                t.remove();
            }
        });
        return b;
    }
    function link(text, href) {
        if (!href) { return el('strong', null, text); }
        var a = el('a', null, text + ' ↗');
        a.href = href; a.target = '_blank'; a.rel = 'noopener noreferrer';
        return a;
    }
    function notes(box, list) {
        (list || []).forEach(function (n) { box.appendChild(el('div', 'oi-note', n)); });
    }
    function fromNote(box, from, what) {
        if (from) { box.appendChild(el('div', 'oi-note', what + ' z zamówienia głównego ' + from.label + ' (scalone).')); }
    }
    function docItem(d) {
        var item = el('div', 'oi-item');
        var text = el('span', 'oi-text');
        text.appendChild(document.createTextNode(d.label + ' '));
        text.appendChild(link(d.display, d.url));
        item.appendChild(text);
        var c = el('span', 'oi-copy');
        c.appendChild(copyBtn('Kopiuj numer', d.number || ''));
        c.appendChild(copyBtn('Kopiuj link', d.url || ''));
        item.appendChild(c);
        var wrap = el('div');
        wrap.appendChild(item);
        notes(wrap, d.missing);
        return wrap;
    }
    function shipItem(s) {
        var wrap = el('div');
        var item = el('div', 'oi-item');
        var text = el('span', 'oi-text');
        text.appendChild(document.createTextNode('Przesyłka: '));
        text.appendChild(s.waybill ? link(s.waybill, s.url) : el('span', 'oi-muted', 'bez numeru'));
        if (s.courier) { text.appendChild(document.createTextNode(' (' + s.courier + ')')); }
        item.appendChild(text);
        var c = el('span', 'oi-copy');
        c.appendChild(copyBtn('Kopiuj numer', s.waybill || ''));
        c.appendChild(copyBtn('Kopiuj link', s.url || ''));
        item.appendChild(c);
        wrap.appendChild(item);
        var track = el('div', 'oi-track');
        var bar = el('span', 'oi-bar ' + s.status_class);
        var fill = el('span'); fill.style.width = Math.max(0, Math.min(100, s.progress)) + '%';
        bar.appendChild(fill);
        track.appendChild(bar);
        var st = el('span', null, s.status + (s.last_event && s.last_event !== s.status ? ' — ' + s.last_event : ''));
        track.appendChild(st);
        if (s.last_at) { track.appendChild(el('span', 'oi-muted', '(' + s.last_at + ')')); }
        wrap.appendChild(track);
        notes(wrap, s.missing);
        return wrap;
    }

    function render(rowIcons, data, error) {
        body.innerHTML = '';
        var docs = data ? data.documents : [];
        var ships = data ? data.shipments : [];
        var used = { invoice: false, receipt: false, shipping: false };
        function extras(kind, main) {
            if (!data) { return; }
            if (kind === 'invoice' || kind === 'receipt') {
                docs.filter(function (d) { return d.kind === kind; }).forEach(function (d) { main.appendChild(docItem(d)); });
                if (docs.some(function (d) { return d.kind === kind; })) { fromNote(main, data.documents_from, 'Dokument'); }
            } else if (kind === 'shipping') {
                ships.forEach(function (s) { main.appendChild(shipItem(s)); });
                if (ships.length) { fromNote(main, data.shipments_from, 'Przesyłka'); }
            }
            used[kind] = true;
        }
        rowIcons.forEach(function (ri) {
            var row = el('div', 'oi-row');
            row.appendChild(icon(ri.kind, ri.state, ri.svg));
            var main = el('div', 'oi-main');
            main.appendChild(el('div', 'oi-label', ri.label));
            extras(ri.kind, main);
            row.appendChild(main);
            body.appendChild(row);
        });
        // Dokumenty / przesyłki, których ikony w wierszu nie ma (np. faktura przy ukrytej ikonie).
        ['invoice', 'receipt', 'shipping'].forEach(function (kind) {
            if (used[kind] || !data) { return; }
            var has = kind === 'shipping' ? ships.length : docs.some(function (d) { return d.kind === kind; });
            if (!has) { return; }
            var row = el('div', 'oi-row');
            row.appendChild(icon(kind, 'muted'));
            var main = el('div', 'oi-main');
            main.appendChild(el('div', 'oi-label', KIND_TITLES[kind]));
            extras(kind, main);
            row.appendChild(main);
            body.appendChild(row);
        });
        // Wysłane / w drodze, a przesyłki w CRM brak (np. nadana poza CRM) - nie ma skąd wziąć numeru.
        if (data && !ships.length && rowIcons.some(function (r) { return r.kind === 'shipping' && r.state !== 'warn' && r.state !== 'todo'; })) {
            body.appendChild(el('div', 'oi-note', 'Brak przesyłki zapisanej w CRM — nie ma numeru ani linku do śledzenia.'));
        }
        if (error) { body.appendChild(el('div', 'oi-note', error)); }
        if (!data && !error) { body.appendChild(el('div', 'oi-note', 'Wczytywanie szczegółów…')); }

        allBox.innerHTML = '';
        if (data && data.legend) {
            var lastKind = null;
            data.legend.forEach(function (l) {
                if (l.kind !== lastKind) { allBox.appendChild(el('h3', null, KIND_TITLES[l.kind] || l.kind)); lastKind = l.kind; }
                var row = el('div', 'oi-row');
                row.appendChild(icon(l.kind, l.state));
                row.appendChild(el('div', 'oi-label', l.label));
                allBox.appendChild(row);
            });
        }
    }

    function open(container) {
        var id = container.getAttribute('data-order-id');
        var rowIcons = [].map.call(container.querySelectorAll('.order-indicator'), function (a) {
            var state = ['ok', 'partial', 'transit', 'warn', 'todo', 'bad', 'info', 'note', 'muted'].filter(function (s) { return a.classList.contains(s); })[0] || 'muted';
            // svg: ikona rozszerzenia (spoza ICONS) - przenosimy ją z listy do okienka.
            var svg = a.querySelector('svg');
            return { kind: a.getAttribute('data-kind'), state: state, label: a.getAttribute('data-legend') || a.getAttribute('title') || '', svg: svg ? svg.innerHTML : '' };
        });
        document.getElementById('orderIconsOpen').href = 'order_view.php?id=' + encodeURIComponent(id);
        render(rowIcons, null, null);
        allBox.hidden = true;
        allToggle.setAttribute('aria-expanded', 'false');
        allToggle.textContent = 'Pokaż wszystkie występujące ikony';
        if (!dialog.open) { dialog.showModal(); }
        var my = ++requestNo;
        fetch('order_icons.php?id=' + encodeURIComponent(id), { headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
            .then(function (data) { if (my === requestNo) { render(rowIcons, data, null); } })
            .catch(function () { if (my === requestNo) { render(rowIcons, null, 'Nie udało się pobrać linków do dokumentów i przesyłek. Otwórz kartę zamówienia.'); } });
    }

    // Delegowane na document - działa też po podmianie tabeli przez wyszukiwanie na żywo.
    document.addEventListener('click', function (e) {
        var ind = e.target.closest('.order-indicators .order-indicator');
        if (!ind || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
        e.preventDefault();
        open(ind.closest('.order-indicators'));
    });
    dialog.addEventListener('click', function (e) {
        if (e.target.closest('[data-oi-close]')) { dialog.close(); return; }
        // Klik w tło (poza ramką okienka) zamyka - klik w margines wewnątrz nie.
        var box = dialog.getBoundingClientRect();
        if (e.target === dialog && (e.clientX < box.left || e.clientX > box.right || e.clientY < box.top || e.clientY > box.bottom)) { dialog.close(); }
    });
    allToggle.addEventListener('click', function () {
        allBox.hidden = !allBox.hidden;
        allToggle.setAttribute('aria-expanded', allBox.hidden ? 'false' : 'true');
        allToggle.textContent = allBox.hidden ? 'Pokaż wszystkie występujące ikony' : 'Ukryj pozostałe ikony';
    });
})();
</script>

<div class="peek-backdrop" id="peekBackdrop" hidden></div>
<div class="peek-pop" id="peekPop" role="dialog" aria-modal="false" aria-labelledby="peekTitle" hidden></div>
<script>
// Szybki podgląd zamówienia: klik w oko w wierszu (albo dłuższe najechanie na oko lub „Podgląd”) pokazuje okienko
// z tym, co klient zamówił (dane: order_preview.php). Na telefonie dotknięcie oka otwiera arkusz od dołu.
// „Podgląd” dalej prowadzi do karty zamówienia. Delegowane na document - działa po podmianie tabeli przez wyszukiwanie.
(function () {
    var pop = document.getElementById('peekPop');
    var backdrop = document.getElementById('peekBackdrop');
    if (!pop) { return; }
    var phone = window.matchMedia('(max-width:820px)');
    var canHover = window.matchMedia('(hover:hover) and (pointer:fine)');
    var cache = {};          // id -> {at, data}
    var current = null;      // id otwartego podglądu
    var anchor = null;       // element, przy którym stoi okienko
    var pinned = false;      // otwarte kliknięciem - nie znika po zjechaniu kursorem
    var openTimer = 0, closeTimer = 0, requestNo = 0;
    var HOVER_DELAY = 450, CLOSE_DELAY = 220, CACHE_MS = 60000;

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined && text !== null && text !== '') { e.textContent = text; }
        return e;
    }
    function num(n) { return String(n).replace('.', ','); }
    function szt(n) { return num(n) + ' szt.'; }

    function head(data, id) {
        var h = el('div', 'peek-head');
        var t = el('strong', null, 'Zamówienie ' + (data ? data.label : '#' + id));
        t.id = 'peekTitle';
        h.appendChild(t);
        h.appendChild(el('span', 'peek-cust', data ? data.customer : ''));
        var x = el('button', 'peek-close', '×');
        x.type = 'button'; x.setAttribute('aria-label', 'Zamknij podgląd');
        x.addEventListener('click', function () { close(true); });
        h.appendChild(x);
        return h;
    }
    function item(it) {
        var row = el('div', 'peek-item');
        if (it.thumb) {
            var img = el('img', 'peek-thumb');
            img.src = it.thumb; img.alt = ''; img.loading = 'lazy';
            img.addEventListener('error', function () { var e = el('span', 'peek-thumb is-empty', '—'); img.replaceWith(e); });
            row.appendChild(img);
        } else {
            row.appendChild(el('span', 'peek-thumb is-empty', '—'));
        }
        var main = el('div');
        main.appendChild(el('div', 'peek-name', it.name));
        var bits = [];
        (it.attrs || []).forEach(function (a) { bits.push([a.label, a.value]); });
        (it.details || []).forEach(function (d) {
            if (!bits.some(function (b) { return b[1] === d.value; })) { bits.push([d.label, d.value]); }
        });
        if (bits.length) {
            var sub = el('div', 'peek-sub');
            bits.forEach(function (b, i) {
                if (i) { sub.appendChild(document.createTextNode(' · ')); }
                sub.appendChild(document.createTextNode(b[0] + ': '));
                sub.appendChild(el('b', null, b[1]));
            });
            main.appendChild(sub);
        } else if (it.sku) {
            main.appendChild(el('div', 'peek-sub', 'SKU ' + it.sku));
        }
        if (it.merged_from) { main.appendChild(el('div', 'peek-from', 'z zamówienia ' + it.merged_from + ' (scalone)')); }
        row.appendChild(main);
        var q = el('div', 'peek-qty' + (it.qty > 1 ? ' many' : ''), num(it.qty) + ' ×');
        q.appendChild(el('small', null, it.total));
        row.appendChild(q);
        return row;
    }
    function render(id, data, error) {
        pop.innerHTML = '';
        pop.appendChild(head(data, id));
        var body = el('div', 'peek-body');
        if (!data) {
            body.appendChild(el('div', 'peek-state', error || 'Wczytywanie…'));
            pop.appendChild(body);
            return;
        }
        if (!data.items.length) { body.appendChild(el('div', 'peek-state', 'Brak pozycji w zamówieniu.')); }
        data.items.forEach(function (it) { body.appendChild(item(it)); });
        if (data.more > 0) { body.appendChild(el('div', 'peek-more', '+ ' + data.more + ' ' + (data.more === 1 ? 'pozycja' : 'pozycji') + ' więcej — pełna lista na karcie zamówienia')); }
        pop.appendChild(body);

        var d = data.delivery || {};
        if (d.name || d.point || d.address || data.note) {
            var info = el('dl', 'peek-info');
            if (d.name || d.point || d.address) {
                info.appendChild(el('dt', null, 'Dostawa'));
                var dd = el('dd', null, d.method && d.method !== d.name ? d.name + ' — ' + d.method : (d.name || '—'));
                if (d.point || d.address) { dd.appendChild(el('small', null, d.point || d.address)); }
                info.appendChild(dd);
            }
            if (data.note) {
                info.appendChild(el('dt', null, 'Uwaga'));
                var nd = el('dd');
                nd.appendChild(el('p', 'peek-note', data.note));
                info.appendChild(nd);
            }
            pop.appendChild(info);
        }
        var foot = el('div', 'peek-foot');
        var sum = el('span', 'peek-sum');
        sum.appendChild(document.createTextNode(szt(data.qty) + ' · '));
        sum.appendChild(el('b', null, data.total));
        foot.appendChild(sum);
        var a = el('a', null, 'Otwórz zamówienie →');
        a.href = data.order_url;
        foot.appendChild(a);
        pop.appendChild(foot);
    }

    function place() {
        if (!anchor || pop.hidden) { return; }
        if (phone.matches) { pop.style.left = pop.style.top = ''; return; }
        var r = anchor.getBoundingClientRect();
        var cell = (anchor.closest('td') || anchor).getBoundingClientRect();   // obok całej komórki akcji - oko zostaje widoczne
        var w = pop.offsetWidth, h = pop.offsetHeight, vw = window.innerWidth, vh = window.innerHeight;
        // Przycisk jest przy prawej krawędzi tabeli - okienko staje po jego lewej, na wysokości wiersza.
        var left = cell.left - w - 6;
        if (left < 8) { left = Math.min(vw - w - 8, Math.max(8, r.right + 10)); }
        var top = Math.max(8, Math.min(r.top - 16, vh - h - 8));
        pop.style.left = Math.round(left) + 'px';
        pop.style.top = Math.round(top) + 'px';
    }

    function setExpanded(id, on) {
        document.querySelectorAll('.order-peek[data-peek="' + id + '"]').forEach(function (b) { b.setAttribute('aria-expanded', on ? 'true' : 'false'); });
    }
    function open(id, from, pin) {
        clearTimeout(closeTimer); clearTimeout(openTimer);
        if (current && current !== id) { setExpanded(current, false); }
        current = id; anchor = from; pinned = !!pin || phone.matches;
        setExpanded(id, true);
        var c = cache[id];
        var fresh = c && Date.now() - c.at < CACHE_MS;
        render(id, c ? c.data : null, null);
        pop.hidden = false;
        backdrop.hidden = !phone.matches;
        pop.setAttribute('aria-modal', phone.matches ? 'true' : 'false');
        place();
        requestAnimationFrame(function () { pop.classList.add('is-open'); });
        if (phone.matches) { document.body.style.overflow = 'hidden'; }
        if (fresh) { return; }
        var my = ++requestNo;
        fetch('order_preview.php?id=' + encodeURIComponent(id), { headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
            .then(function (data) {
                cache[id] = { at: Date.now(), data: data };
                if (my === requestNo && current === id) { render(id, data, null); place(); }
            })
            .catch(function () {
                if (my === requestNo && current === id && !c) { render(id, null, 'Nie udało się wczytać podglądu. Otwórz kartę zamówienia.'); place(); }
            });
    }
    function close(returnFocus) {
        clearTimeout(openTimer); clearTimeout(closeTimer);
        if (!current) { return; }
        var id = current, a = anchor;
        setExpanded(id, false);
        current = null; anchor = null; pinned = false;
        pop.classList.remove('is-open');
        pop.hidden = true;
        backdrop.hidden = true;
        document.body.style.overflow = '';
        if (returnFocus && a && a.classList.contains('order-peek') && document.contains(a)) { a.focus(); }
    }
    function scheduleClose() {
        if (pinned) { return; }
        clearTimeout(closeTimer);
        closeTimer = setTimeout(function () { close(false); }, CLOSE_DELAY);
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest('.order-peek');
        if (b) {
            e.preventDefault();
            var id = b.getAttribute('data-peek');
            if (current === id && pinned) { close(true); } else { open(id, b, true); }
            return;
        }
        if (current && !pop.contains(e.target)) { close(false); }
    });
    backdrop.addEventListener('click', function () { close(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && current) { close(true); } });

    // Dłuższe najechanie kursorem (tylko mysz) na oko albo „Podgląd”.
    document.addEventListener('mouseover', function (e) {
        if (!canHover.matches || phone.matches) { return; }
        if (pop.contains(e.target)) { clearTimeout(closeTimer); return; }
        var t = e.target.closest('.order-peek, [data-peek-hover]');
        if (!t) { return; }
        clearTimeout(closeTimer);
        var id = t.getAttribute('data-peek') || t.getAttribute('data-peek-hover');
        if (current === id) { return; }
        clearTimeout(openTimer);
        openTimer = setTimeout(function () { if (document.contains(t) && t.matches(':hover')) { open(id, t, false); } }, HOVER_DELAY);
    });
    document.addEventListener('mouseout', function (e) {
        if (!canHover.matches || phone.matches) { return; }
        var t = e.target.closest('.order-peek, [data-peek-hover], #peekPop');
        if (!t || (e.relatedTarget && t.contains(e.relatedTarget))) { return; }
        clearTimeout(openTimer);
        if (current) { scheduleClose(); }
    });
    // Przewinięcie listy: okienko przy wierszu traci sens - zamykamy (arkusz na telefonie zostaje).
    window.addEventListener('scroll', function () { if (current && !phone.matches && !pop.matches(':hover')) { close(false); } }, { passive: true });
    window.addEventListener('resize', place);
})();
</script>

<script>
(function () {
    var sideNavToggle = document.getElementById('ordersSideNavToggle');
    if (sideNavToggle) {
        sideNavToggle.addEventListener('click', function () {
            var side = sideNavToggle.closest('.orders-side');
            var open = side.classList.toggle('nav-open');
            sideNavToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    // „Pobierz teraz”: pobieranie trwa kilka sekund - kręcąca się ikona, żeby nikt nie klikał drugi raz.
    var syncNow = document.getElementById('ordersSyncNow');
    if (syncNow) {
        syncNow.addEventListener('submit', function () {
            var b = syncNow.querySelector('button');
            b.disabled = true;
            b.querySelector('.sync-now-label').textContent = 'Pobieram…';
        });
    }

    var filterToggle = document.getElementById('ordersFilterToggle');
    var filterBar = document.getElementById('ordersFilterBar');
    if (filterToggle && filterBar) {
        filterToggle.addEventListener('click', function () {
            var show = filterBar.hidden;
            filterBar.hidden = !show;
            filterToggle.setAttribute('aria-expanded', show ? 'true' : 'false');
        });
    }

    function refreshCount() {
        var n = document.querySelectorAll('.rowcheck:checked').length;
        var el = document.getElementById('selCount');
        if (el) el.textContent = n;
        document.body.classList.toggle('orders-has-selection', n > 0);   // telefon: pasek akcji na dole ekranu
    }

    // ===== Panel wysuwany z boku (telefon) =====
    // Do 820 px statusy, filtry, „Zaznacz wszystkie” i sortowanie są przenoszone do panelu, a na górze zostaje
    // wyszukiwarka i lista. Szerzej wracają na swoje miejsca (komentarz-znacznik w miejscu, skąd je wzięto).
    // Pasek akcji zostaje w #bulkForm - na telefonie CSS pokazuje go na dole ekranu, gdy coś jest zaznaczone.
    var drawer = document.getElementById('ordersDrawer');
    var drawerBackdrop = document.getElementById('ordersDrawerBackdrop');
    var drawerOpenBtn = document.getElementById('ordersDrawerOpen');
    var phone = window.matchMedia('(max-width:820px)');
    var drawerPieces = {
        tools: ['#ordersListRegion .orders-mobile-selall', '#ordersListRegion .orders-mobile-sort', '#ordersFilterToggle'],
        filters: ['#ordersFilterBar'],
        status: ['#ordersSideNav']
    };
    var moved = [];
    function slot(name) { return drawer.querySelector('[data-drawer-slot="' + name + '"]'); }
    function mountDrawer() {
        Object.keys(drawerPieces).forEach(function (name) {
            var box = slot(name);
            drawerPieces[name].forEach(function (sel) {
                var node = document.querySelector(sel);
                if (!node) { return; }
                var mark = document.createComment('orders-drawer');
                node.parentNode.insertBefore(mark, node);
                node.__drawerHome = mark;
                box.appendChild(node);
                moved.push(node);
            });
            box.hidden = box.children.length < (box.querySelector('h3') ? 2 : 1);   // pusta sekcja (sam nagłówek)
        });
    }
    function unmountDrawer() {
        moved.forEach(function (node) {
            var mark = node.__drawerHome;
            if (mark && mark.isConnected) {
                mark.parentNode.replaceChild(node, mark);
            } else {
                node.remove();   // stara lista po wyszukiwaniu na żywo - jej miejsca już nie ma
            }
        });
        moved = [];
    }
    function setDrawer(open) {
        if (!drawer) { return; }
        drawer.classList.toggle('open', open);
        drawerBackdrop.classList.toggle('open', open);
        drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
        document.body.classList.toggle('orders-drawer-lock', open);
        if (drawerOpenBtn) { drawerOpenBtn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    }
    function placeDrawer() {
        if (!drawer) { return; }
        unmountDrawer();
        if (phone.matches) { mountDrawer(); } else { setDrawer(false); }
    }
    if (drawer) {
        placeDrawer();
        if (phone.addEventListener) { phone.addEventListener('change', placeDrawer); } else { phone.addListener(placeDrawer); }
        drawerOpenBtn && drawerOpenBtn.addEventListener('click', function () { setDrawer(true); });
        drawerBackdrop.addEventListener('click', function () { setDrawer(false); });
        document.getElementById('ordersDrawerClose').addEventListener('click', function () { setDrawer(false); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && drawer.classList.contains('open')) { setDrawer(false); } });
    }
    // Delegowane na document - działa też na wiersze podmienione przez wyszukiwanie na żywo.
    document.addEventListener('change', function (e) {
        if (e.target.classList && e.target.classList.contains('rowcheck')) refreshCount();
    });
    // Zamknij dropdown flagi po kliknięciu poza nim.
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.flag-menu')) {
            document.querySelectorAll('.flag-menu.open').forEach(function (m) { m.classList.remove('open'); });
        }
    });

    // Masowe akcje cyklu życia + akcje pojedynczego wiersza - delegowane na document
    // (nie na cache'owany element formularza), żeby działały też po podmianie tabeli
    // przez wyszukiwanie na żywo (nowe przyciski nie miałyby własnych listenerów).
    document.addEventListener('click', function (e) {
        var actSel = e.target.closest('.act-sel');
        if (actSel) {
            var form1 = actSel.closest('form');
            if (document.querySelectorAll('.rowcheck:checked').length === 0) {
                e.preventDefault();
                alert('Zaznacz przynajmniej jedno zamówienie.');
                return;
            }
            if (actSel.dataset.confirm && !confirm(actSel.dataset.confirm)) { e.preventDefault(); return; }
            form1.elements['action'].value = actSel.dataset.action;
            return;
        }
        var rowAct = e.target.closest('.row-act');
        if (rowAct) {
            var form2 = rowAct.closest('form');
            if (rowAct.dataset.confirm && !confirm(rowAct.dataset.confirm)) { e.preventDefault(); return; }
            document.querySelectorAll('.rowcheck:checked').forEach(function (c) { c.checked = false; });
            var hid = document.createElement('input');
            hid.type = 'hidden'; hid.name = 'ids[]'; hid.value = rowAct.dataset.id;
            form2.appendChild(hid);
            form2.elements['action'].value = rowAct.dataset.action;
        }
    });

    // ===== Zbiorczy druk etykiet przez agenta druku (przycisk „Drukuj etykiety”) =====
    // labels_bulk.php mówi, które przesyłki zaznaczonych zamówień mają etykietę i które były już drukowane;
    // potem każda idzie po kolei przez label_download.php?agent=1 - ten sam licznik i kolejka agenta co na karcie.
    // Już drukowane domyślnie pomijamy: ponownie tylko po zaznaczeniu kratki (wtedy again=1).
    (function () {
        var box = null, busy = false;
        function el(tag, cls, text) {
            var n = document.createElement(tag);
            if (cls) n.className = cls;
            if (text != null) n.textContent = text;
            return n;
        }
        function close() { if (box && !busy) { box.hidden = true; box.innerHTML = ''; } }
        function open() {
            if (!box) {
                box = el('div', 'lbl-bulk');
                box.setAttribute('role', 'dialog');
                box.setAttribute('aria-modal', 'true');
                box.hidden = true;
                box.addEventListener('click', function (e) { if (e.target === box) close(); });
                document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && box && !box.hidden) close(); });
                document.body.appendChild(box);
            }
            box.innerHTML = '';
            var inner = el('div', 'lbl-bulk-box');
            box.appendChild(inner);
            box.hidden = false;
            return inner;
        }
        function plural(n, one, few, many) {
            if (n === 1) return one;
            var d = n % 10, t = n % 100;
            return (d >= 2 && d <= 4 && (t < 12 || t > 14)) ? few : many;
        }
        function csrf() {
            var c = document.querySelector('#bulkForm input[name="csrf"]');
            return c ? c.value : '';
        }

        function show(data) {
            var inner = open();
            inner.appendChild(el('h3', null, 'Drukuj etykiety'));
            var all = data.shipments, fresh = all.filter(function (s) { return !s.prints; }), again = all.filter(function (s) { return s.prints > 0; });
            if (!all.length) {
                inner.appendChild(el('p', null, 'Żadne z zaznaczonych zamówień nie ma jeszcze etykiety. Najpierw nadaj przesyłki.'));
            } else {
                inner.appendChild(el('p', null, 'Do agenta druku: ' + all.length + ' ' + plural(all.length, 'etykieta', 'etykiety', 'etykiet') + ' (format ' + data.format + ').'));
            }
            var rows = {};
            if (all.length) {
                var ul = el('ul', 'lbl-bulk-list');
                all.forEach(function (s) {
                    var li = el('li', s.prints ? 'again' : '');
                    var left = el('span');
                    left.appendChild(el('strong', null, s.order));
                    left.appendChild(document.createTextNode(' ' + (s.customer || '')));
                    left.appendChild(el('div', 'lb-sub', [s.courier, s.waybill].filter(Boolean).join(' · ')));
                    li.appendChild(left);
                    li.appendChild(el('span', 'lb-state', s.prints ? 'Wydrukowano ' + s.prints + '×' : 'do druku'));
                    if (s.warning) li.title = s.warning;
                    ul.appendChild(li);
                    rows[s.id] = li;
                });
                inner.appendChild(ul);
            }
            var againCb = null;
            if (again.length) {
                var warn = el('div', 'lbl-bulk-warn');
                warn.appendChild(el('div', null, '⚠ ' + again.length + ' ' + plural(again.length,
                    'etykieta była już drukowana i zostanie pominięta', 'etykiety były już drukowane i zostaną pominięte', 'etykiet było już drukowanych i zostanie pominiętych')
                    + '. Każda paczka musi mieć własną etykietę.'));
                var lab = el('label');
                againCb = el('input');
                againCb.type = 'checkbox';
                againCb.className = 'lbl-bulk-again';
                lab.appendChild(againCb);
                lab.appendChild(document.createTextNode('Drukuj je ponownie (tylko gdy poprzedni wydruk się nie udał)'));
                warn.appendChild(lab);
                inner.appendChild(warn);
            }
            if (data.missing.length) {
                inner.appendChild(el('p', 'lbl-bulk-missing', 'Bez etykiety (pominięte): ' + data.missing.map(function (m) { return m.order; }).join(', ') + '.'));
            }
            var acts = el('div', 'lbl-bulk-acts');
            var cancel = el('button', 'btn secondary lbl-bulk-cancel', all.length ? 'Anuluj' : 'Zamknij');
            cancel.type = 'button';
            cancel.addEventListener('click', close);
            acts.appendChild(cancel);
            var go = null;
            function goLabel() {
                var n = fresh.length + (againCb && againCb.checked ? again.length : 0);
                go.textContent = 'Drukuj (' + n + ')';
                go.disabled = n === 0;
            }
            if (all.length) {
                go = el('button', 'btn lbl-bulk-go');
                go.type = 'button';
                acts.appendChild(go);
                goLabel();
                if (againCb) againCb.addEventListener('change', goLabel);
                go.addEventListener('click', function () {
                    var withAgain = !!(againCb && againCb.checked);
                    var todo = all.filter(function (s) { return !s.prints || withAgain; });
                    all.forEach(function (s) { if (todo.indexOf(s) < 0) { rows[s.id].classList.add('skip'); rows[s.id].querySelector('.lb-state').textContent = 'pominięta'; } });
                    if (againCb) againCb.disabled = true;
                    send(todo, rows, data.format, go, cancel);
                });
                go.focus();
            } else {
                cancel.focus();
            }
            inner.appendChild(acts);
        }

        function send(todo, rows, format, go, cancel) {
            busy = true;
            go.disabled = true;
            cancel.disabled = true;
            var sent = 0, failed = 0, i = 0;
            function next() {
                if (i >= todo.length) {
                    busy = false;
                    go.remove();
                    cancel.disabled = false;
                    cancel.textContent = 'Zamknij';
                    cancel.focus();
                    var msg = el('p', 'lbl-bulk-result', 'Wysłano do agenta druku: ' + sent + ' ' + plural(sent, 'etykieta', 'etykiety', 'etykiet') + '.'
                        + (failed ? ' Nie udało się: ' + failed + ' - zobacz powyżej.' : ''));
                    cancel.parentNode.parentNode.insertBefore(msg, cancel.parentNode);
                    return;
                }
                var s = todo[i++], li = rows[s.id], state = li.querySelector('.lb-state');
                go.textContent = 'Wysyłam ' + i + ' z ' + todo.length + '…';
                state.textContent = 'wysyłam…';
                fetch('label_download.php?shipment=' + s.id + '&printer=' + encodeURIComponent(format) + '&agent=1' + (s.prints ? '&again=1' : ''), {
                    method: 'POST', body: new URLSearchParams({ csrf: csrf() })
                })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        li.classList.remove('again');
                        if (d.ok) {
                            sent++;
                            li.classList.add('done');
                            state.textContent = '✓ wysłano' + (d.prints > 1 ? ' (' + d.prints + '×)' : '');
                        } else if (d.already) {
                            // W międzyczasie wydrukował ją ktoś inny (np. z karty) - bez zgody nie drukujemy drugi raz.
                            li.classList.add('skip');
                            state.textContent = 'już wydrukowana - pominięta';
                            li.title = d.warning || '';
                        } else {
                            failed++;
                            li.classList.add('err');
                            state.textContent = 'błąd';
                            li.title = d.error || 'nieznany błąd';
                        }
                    })
                    .catch(function () {
                        failed++;
                        li.classList.remove('again');
                        li.classList.add('err');
                        state.textContent = 'błąd';
                        li.title = 'Nie udało się pobrać etykiety od przewoźnika albo połączyć z serwerem.';
                    })
                    .then(next);
            }
            next();
        }

        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.btn-labels');
            if (!btn || btn.disabled) return;
            var ids = [].map.call(document.querySelectorAll('.rowcheck:checked'), function (c) { return c.value; });
            if (!ids.length) { alert('Zaznacz zamówienia, których etykiety wydrukować.'); return; }
            btn.disabled = true;
            fetch('labels_bulk.php?ids=' + ids.join(','), { headers: { Accept: 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!d.ok) { alert(d.error || 'Nie udało się sprawdzić etykiet.'); return; }
                    show(d);
                })
                .catch(function () { alert('Błąd połączenia z serwerem.'); })
                .then(function () { btn.disabled = false; });
        });
    })();

    // ===== Wyszukiwanie na żywo (AJAX) =====
    var searchInput = document.getElementById('ordersSearchInput');
    var searchClear = document.getElementById('ordersSearchClear');
    var listRegion  = document.getElementById('ordersListRegion');
    var foundText   = document.getElementById('ordersFoundText');
    var filterFormQ = document.getElementById('ordersFilterFormQ');
    var debounceTimer = null;
    var latestRequestId = 0;

    function runLiveSearch(qValue) {
        if (!listRegion) { return; }
        var requestId = ++latestRequestId;
        var params = new URLSearchParams(window.location.search);
        params.set('q', qValue);
        params.delete('p'); // nowe wyszukiwanie zawsze zaczyna od strony 1

        fetch('orders_search.php?' + params.toString(), { headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (requestId !== latestRequestId) { return; } // spóźniona odpowiedź - ignoruj
                listRegion.innerHTML = data.html;
                placeDrawer();   // nowe „Zaznacz wszystkie” i sortowanie trafiają do panelu (telefon)
                refreshCount();
                if (foundText) { foundText.textContent = data.found; }
                if (filterFormQ) { filterFormQ.value = qValue; }
                var newUrl = window.location.pathname + '?' + params.toString();
                window.history.replaceState(null, '', newUrl);
            })
            .catch(function () { /* cichy fallback - wyszukiwarka nadal działa przez Enter/klik */ });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            if (searchClear) { searchClear.hidden = searchInput.value === ''; }
            window.clearTimeout(debounceTimer);
            var val = searchInput.value;
            debounceTimer = window.setTimeout(function () { runLiveSearch(val); }, 350);
        });
    }
})();
</script>

<?php require __DIR__ . '/footer.php'; ?>
