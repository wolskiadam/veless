<?php
declare(strict_types=1);

/**
 * Panel „Skróty” na ekranie głównym (lista zamówień, index.php): własne linki użytkownika do najczęściej
 * używanych miejsc systemu. Dodawanie z listy stron menu, „ten widok listy” (bieżące filtry) albo własny
 * adres; w trybie „Układaj” zmiana nazwy, kolejność (przeciąganie albo strzałki - telefon) i usuwanie.
 * Zapis: shortcuts_save.php → Support\Shortcuts (user_layouts, per konto).
 *
 * Wymaga: $pdo; z nav.php (dołączanego w header.php) $menuGroups i $navUserGroups;
 * opcjonalnie $scThisView = ['href' => ..., 'label' => ...] - bieżący widok listy z filtrami.
 */

use Pase\Support\AdminMenu;
use Pase\Support\Shortcuts;

/** @var PDO $pdo */
$scUserId = currentUserId();
if ($scUserId === null) { return; }
$scItems = Shortcuts::load($pdo, $scUserId);
// Skróty do stron, do których konto straciło dostęp, nie są pokazywane, ale zostają w zapisie (wrócą z uprawnieniem).
$scAllGroups = AdminMenu::build(true, true);
$scVisibleHrefs = array_column(Shortcuts::visible($scItems, $scAllGroups, $navUserGroups ?? $scAllGroups), 'href');
$scData = [
    'items' => array_map(static fn(array $s): array => $s + ['hidden' => !in_array($s['href'], $scVisibleHrefs, true)], $scItems),
    'pages' => Shortcuts::menuPages($menuGroups ?? []),
    'thisView' => $scThisView ?? null,
    'max' => Shortcuts::MAX,
];
$scShown = array_values(array_filter($scData['items'], static fn(array $s): bool => !$s['hidden']));
$scE = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<style>
    .shortcuts { display:flex; align-items:center; gap:12px; margin:0 0 16px; min-width:0; }
    .sc-title { font-size:12px; color:var(--ink-3); flex:none; }
    .sc-list { display:flex; align-items:center; gap:6px; flex-wrap:wrap; min-width:0; }
    .sc-chip { display:inline-flex; align-items:center; gap:6px; height:32px; padding:0 12px; border-radius:8px; background:var(--surface);
        box-shadow:inset 0 0 0 1px var(--line); color:var(--ink); font-size:13px; font-weight:500; text-decoration:none; white-space:nowrap;
        transition:background .15s cubic-bezier(.22,1,.36,1), box-shadow .15s cubic-bezier(.22,1,.36,1); }
    a.sc-chip:hover { background:var(--surface-2); box-shadow:inset 0 0 0 1px var(--ink-3); }
    .sc-empty { font-size:13px; color:var(--ink-3); }
    .sc-tool { display:inline-flex; align-items:center; gap:6px; height:32px; padding:0 10px; border:0; border-radius:8px; background:transparent;
        color:var(--ink-2); font:inherit; font-size:13px; cursor:pointer; white-space:nowrap; flex:none; }
    .sc-tool:hover { background:var(--surface-2); color:var(--ink); }
    .sc-tool[aria-pressed="true"] { background:var(--ink); color:var(--surface); }
    .sc-tools { display:flex; gap:2px; flex:none; margin-left:auto; }
    /* Tryb „Układaj”: nazwa do edycji, strzałki, usuń; przeciąganie na komputerze. */
    .shortcuts.is-edit .sc-chip { padding:0 4px 0 2px; gap:0; cursor:grab; background:var(--surface-2); }
    .shortcuts.is-edit .sc-chip.dragging { opacity:.4; }
    .sc-name { width:auto; min-width:3ch; height:26px; padding:0 6px; border:0; border-radius:6px; background:transparent; font:inherit; color:inherit; field-sizing:content; max-width:24ch; }
    .sc-name:focus { background:var(--surface); box-shadow:0 0 0 2px var(--accent-soft); }
    .sc-btn { display:inline-flex; align-items:center; justify-content:center; width:24px; height:24px; padding:0; border:0; border-radius:6px; background:transparent;
        color:var(--ink-3); cursor:pointer; font-size:15px; line-height:1; }
    .sc-btn:hover { background:var(--surface); color:var(--ink); }
    .sc-btn.sc-del:hover { color:#b3261e; }
    .sc-btn[disabled] { visibility:hidden; }
    /* Okno „Dodaj skrót” */
    .sc-dialog { width:520px; max-width:calc(100vw - 32px); max-height:min(640px, calc(100vh - 48px)); padding:0; border:0; border-radius:14px;
        background:var(--surface); color:var(--ink); box-shadow:0 0 0 1px var(--line), 0 24px 64px -16px rgba(20,18,12,.35); }
    .sc-dialog[open] { display:flex; flex-direction:column; }
    .sc-dialog::backdrop { background:rgba(20,18,12,.36); }
    .sc-dhead { display:flex; align-items:center; gap:12px; padding:16px 18px 12px; }
    .sc-dhead h2 { margin:0; font-size:16px; font-weight:600; flex:1; }
    .sc-close { width:32px; height:32px; border:0; border-radius:8px; background:transparent; color:var(--ink-2); font-size:20px; cursor:pointer; }
    .sc-close:hover { background:var(--surface-2); color:var(--ink); }
    .sc-search { margin:0 18px 8px; width:auto; }
    .sc-pages { overflow-y:auto; padding:0 10px 8px; overscroll-behavior:contain; flex:1 1 auto; min-height:120px; }
    .sc-group-title { font-size:12px; color:var(--ink-3); padding:12px 8px 4px; }
    .sc-page { display:flex; align-items:center; gap:12px; width:100%; padding:8px; border:0; border-radius:8px; background:transparent; color:var(--ink);
        font:inherit; text-align:left; cursor:pointer; }
    .sc-page:hover { background:var(--surface-2); }
    .sc-page-text { flex:1; min-width:0; display:flex; flex-direction:column; gap:2px; }
    .sc-page-label { font-size:14px; font-weight:500; }
    .sc-page-desc { font-size:12px; color:var(--ink-2); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .sc-page-state { font-size:12px; color:var(--ink-3); flex:none; }
    .sc-page.is-added .sc-page-state { color:#2f8f5b; }
    .sc-nores { padding:16px 8px; font-size:13px; color:var(--ink-2); }
    .sc-custom { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.4fr) auto; gap:8px; padding:12px 18px 16px; border-top:1px solid var(--line); background:var(--surface-2); border-radius:0 0 14px 14px; }
    .sc-custom-title { grid-column:1 / -1; font-size:12px; color:var(--ink-2); }
    .sc-custom input { min-width:0; }
    .sc-custom .btn { padding:8px 14px; }
    .sc-msg { grid-column:1 / -1; font-size:12px; color:#b3261e; }
    .sc-msg:empty { display:none; }
    @media (max-width:820px) {
        /* Telefon: jeden rząd przewijany w bok, narzędzia jako małe przyciski na końcu. */
        .shortcuts { gap:6px; margin:0 0 10px; }
        .sc-title { display:none; }
        .sc-list { flex-wrap:nowrap; overflow-x:auto; scrollbar-width:none; flex:1 1 auto; padding:2px 0; }
        .sc-list::-webkit-scrollbar { display:none; }
        .sc-chip { height:36px; border-radius:10px; padding:0 14px; }
        .shortcuts.is-edit .sc-chip { border-radius:10px; }
        .sc-tool { height:36px; }
        .sc-tool .sc-tool-label { display:none; }
        .sc-tools { margin-left:0; }
        /* Bez skrótów pasek nie zajmuje miejsca nad listą - „Dodaj skrót” jest w panelu filtrów (☰ obok „+”). */
        .shortcuts.is-empty:not(.is-edit) { display:none; }
        .sc-dialog { width:auto; max-width:none; margin:auto 0 0; max-height:85vh; border-radius:16px 16px 0 0; padding-bottom:env(safe-area-inset-bottom); }
        .sc-dialog[open] { inset:auto 0 0 0; }
        .sc-page { padding:10px 8px; }
        .sc-custom { grid-template-columns:minmax(0,1fr); }
        .sc-custom input { font-size:16px; }
        .sc-search { font-size:16px; }
    }
</style>
<section class="shortcuts<?= $scShown ? '' : ' is-empty' ?>" id="shortcuts" aria-label="<?= $scE(t('sc.title')) ?>">
    <span class="sc-title"><?= $scE(t('sc.title')) ?></span>
    <div class="sc-list" id="scList">
        <?php foreach ($scShown as $s): ?>
            <a class="sc-chip" href="<?= $scE($s['href']) ?>"><?= $scE($s['label']) ?></a>
        <?php endforeach; ?>
        <?php if (!$scShown): ?><span class="sc-empty"><?= $scE(t('sc.empty')) ?></span><?php endif; ?>
    </div>
    <div class="sc-tools">
        <button type="button" class="sc-tool" id="scAdd" title="<?= $scE(t('sc.add')) ?>" aria-label="<?= $scE(t('sc.add')) ?>">
            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            <span class="sc-tool-label"><?= $scE(t('sc.add')) ?></span>
        </button>
        <button type="button" class="sc-tool" id="scEdit" aria-pressed="false" title="<?= $scE(t('sc.edit')) ?>" aria-label="<?= $scE(t('sc.edit')) ?>"<?= $scShown ? '' : ' hidden' ?>>
            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
            <span class="sc-tool-label"><?= $scE(t('sc.edit')) ?></span>
        </button>
    </div>
</section>
<dialog class="sc-dialog" id="scDialog" aria-labelledby="scDialogTitle">
    <div class="sc-dhead">
        <h2 id="scDialogTitle"><?= $scE(t('sc.add_title')) ?></h2>
        <button type="button" class="sc-close" id="scClose" aria-label="<?= $scE(t('sc.close')) ?>">&times;</button>
    </div>
    <input type="search" class="sc-search" id="scSearch" placeholder="<?= $scE(t('sc.search')) ?>" autocomplete="off">
    <div class="sc-pages" id="scPages"></div>
    <form class="sc-custom" id="scCustom">
        <div class="sc-custom-title"><?= $scE(t('sc.custom')) ?></div>
        <input type="text" name="label" maxlength="<?= Shortcuts::LABEL_MAX ?>" placeholder="<?= $scE(t('sc.custom_label')) ?>" required>
        <input type="text" name="href" placeholder="<?= $scE(t('sc.custom_href')) ?>" required>
        <button type="submit" class="btn"><?= $scE(t('sc.custom_add')) ?></button>
        <div class="sc-msg" id="scMsg" role="status"></div>
    </form>
</dialog>
<script>
(function () {
    var D = <?= json_encode($scData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var T = <?= json_encode([
        'empty' => t('sc.empty'), 'added' => t('sc.added'), 'addit' => t('sc.add_short'), 'thisView' => t('sc.this_view'),
        'thisViewDesc' => t('sc.this_view_desc'), 'nores' => t('sc.nores'), 'bad' => t('sc.bad_href'), 'full' => t('sc.full', ['n' => \Pase\Support\Shortcuts::MAX]),
        'saveErr' => t('sc.save_err'), 'left' => t('sc.left'), 'right' => t('sc.right'), 'remove' => t('sc.remove'), 'done' => t('sc.done'), 'edit' => t('sc.edit'),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var CSRF = <?= json_encode(csrfToken()) ?>;
    var root = document.getElementById('shortcuts');
    var list = document.getElementById('scList');
    var editBtn = document.getElementById('scEdit');
    var dlg = document.getElementById('scDialog');
    var pagesBox = document.getElementById('scPages');
    var search = document.getElementById('scSearch');
    var custom = document.getElementById('scCustom');
    var msg = document.getElementById('scMsg');
    var items = D.items.slice();
    var editing = false;
    var saveTimer = null;

    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
    function shown() { return items.filter(function (s) { return !s.hidden; }); }
    function has(href) { return items.some(function (s) { return s.href === href; }); }
    // Po zapisie lista przychodzi z serwera jako nowe obiekty - pozycje szukamy po adresie, nie po obiekcie.
    function at(href) { for (var k = 0; k < items.length; k++) { if (items[k].href === href) return k; } return -1; }

    function save(then) {
        clearTimeout(saveTimer);
        var sent = items.map(function (s) { return { href: s.href, label: s.label }; });
        return fetch('shortcuts_save.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF },
            body: JSON.stringify({ items: sent })
        }).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); }).then(function (res) {
            var hidden = {};
            items.forEach(function (s) { if (s.hidden) hidden[s.href] = true; });
            items = (res.items || []).map(function (s) { return { href: s.href, label: s.label, hidden: !!hidden[s.href] }; });
            if (then) then();
            if (!editing) render();
        }).catch(function () { msg.textContent = T.saveErr; root.dataset.error = '1'; });
    }
    function saveSoon() { clearTimeout(saveTimer); saveTimer = setTimeout(save, 600); }

    function move(i, d) {
        var vis = shown(), a = vis[i], b = vis[i + d];
        if (!a || !b) return;
        var ia = at(a.href), ib = at(b.href);
        items[ia] = b; items[ib] = a;
        render(); save();
        var chips = list.querySelectorAll('.sc-chip');
        var btn = chips[i + d] && chips[i + d].querySelector('[data-move="' + d + '"]');
        if (btn && !btn.disabled) btn.focus();
    }

    function render() {
        list.textContent = '';
        var vis = shown();
        root.classList.toggle('is-edit', editing);
        root.classList.toggle('is-empty', vis.length === 0);
        editBtn.hidden = vis.length === 0 && !editing;
        editBtn.setAttribute('aria-pressed', editing ? 'true' : 'false');
        editBtn.title = editing ? T.done : T.edit;
        editBtn.querySelector('.sc-tool-label').textContent = editing ? T.done : T.edit;
        if (!vis.length) { list.appendChild(el('span', 'sc-empty', T.empty)); return; }
        vis.forEach(function (s, i) {
            if (!editing) {
                var a = el('a', 'sc-chip', s.label);
                a.href = s.href;
                list.appendChild(a);
                return;
            }
            var chip = el('span', 'sc-chip');
            chip.draggable = true;
            chip.dataset.i = i;
            var left = el('button', 'sc-btn', '‹'); left.type = 'button'; left.dataset.move = '-1'; left.title = T.left; left.setAttribute('aria-label', T.left + ': ' + s.label); left.disabled = i === 0;
            var name = el('input', 'sc-name'); name.value = s.label; name.maxLength = 40; name.setAttribute('aria-label', s.label); name.size = Math.max(3, s.label.length);
            var right = el('button', 'sc-btn', '›'); right.type = 'button'; right.dataset.move = '1'; right.title = T.right; right.setAttribute('aria-label', T.right + ': ' + s.label); right.disabled = i === vis.length - 1;
            var del = el('button', 'sc-btn sc-del', '×'); del.type = 'button'; del.title = T.remove; del.setAttribute('aria-label', T.remove + ': ' + s.label);
            left.onclick = function () { move(i, -1); };
            right.onclick = function () { move(i, 1); };
            del.onclick = function () { var k = at(s.href); if (k !== -1) { items.splice(k, 1); } render(); save(); };
            name.oninput = function () {
                name.size = Math.max(3, name.value.length);
                var k = at(s.href);
                if (name.value.trim() !== '' && k !== -1) { items[k].label = name.value.trim(); saveSoon(); }
            };
            name.onblur = function () { var k = at(s.href); if (name.value.trim() === '' && k !== -1) name.value = items[k].label; };
            name.onkeydown = function (e) { if (e.key === 'Enter') { e.preventDefault(); name.blur(); } };
            name.addEventListener('mousedown', function (e) { e.stopPropagation(); });
            chip.appendChild(left); chip.appendChild(name); chip.appendChild(right); chip.appendChild(del);
            list.appendChild(chip);
        });
    }

    // Przeciąganie (komputer): upuszczenie na innym skrócie wstawia przed nim albo za nim.
    var dragFrom = null;
    list.addEventListener('dragstart', function (e) {
        var chip = e.target.closest && e.target.closest('.sc-chip');
        if (!editing || !chip) return;
        dragFrom = +chip.dataset.i; chip.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        try { e.dataTransfer.setData('text/plain', String(dragFrom)); } catch (err) {}
    });
    list.addEventListener('dragover', function (e) { if (dragFrom !== null) e.preventDefault(); });
    list.addEventListener('drop', function (e) {
        var chip = e.target.closest && e.target.closest('.sc-chip');
        if (dragFrom === null || !chip) return;
        e.preventDefault();
        var to = +chip.dataset.i, rect = chip.getBoundingClientRect();
        if (e.clientX > rect.left + rect.width / 2) to += 1;
        var vis = shown(), it = vis[dragFrom];
        if (to > dragFrom) to -= 1;
        if (to !== dragFrom) {
            items.splice(at(it.href), 1);
            var anchor = shown()[to];
            items.splice(anchor ? at(anchor.href) : items.length, 0, it);
            save();
        }
        dragFrom = null; render();
    });
    list.addEventListener('dragend', function () { dragFrom = null; render(); });

    editBtn.addEventListener('click', function () {
        editing = !editing;
        if (!editing) { save(); }
        render();
    });

    // Okno „Dodaj skrót”: strony z menu (z wyszukiwarką), ten widok listy, własny adres.
    function addItem(href, label) {
        if (has(href)) return true;
        if (items.length >= D.max) { msg.textContent = T.full; return false; }
        items.push({ href: href, label: label, hidden: false });
        return true;
    }
    function pageRow(p) {
        var b = el('button', 'sc-page' + (has(p.href) ? ' is-added' : ''));
        b.type = 'button';
        b.dataset.href = p.href;
        var txt = el('span', 'sc-page-text');
        txt.appendChild(el('span', 'sc-page-label', p.label));
        if (p.desc) txt.appendChild(el('span', 'sc-page-desc', p.desc));
        b.appendChild(txt);
        b.appendChild(el('span', 'sc-page-state', has(p.href) ? T.added : T.addit));
        b.onclick = function () {
            msg.textContent = '';
            if (has(p.href)) { items = items.filter(function (s) { return s.href !== p.href; }); }
            else if (!addItem(p.href, p.label)) { return; }
            save(drawPages);
            drawPages();
        };
        return b;
    }
    function drawPages() {
        pagesBox.scrollTop = 0;
        var q = search.value.trim().toLowerCase();
        var match = function (p) { return !q || (p.label + ' ' + (p.desc || '')).toLowerCase().indexOf(q) !== -1; };
        pagesBox.textContent = '';
        var any = false;
        if (D.thisView && match({ label: T.thisView + ' ' + D.thisView.label, desc: '' })) {
            any = true;
            pagesBox.appendChild(pageRow({ href: D.thisView.href, label: D.thisView.label, desc: T.thisViewDesc }));
        }
        D.pages.forEach(function (g) {
            var rows = g.items.filter(match);
            if (!rows.length) return;
            any = true;
            pagesBox.appendChild(el('div', 'sc-group-title', g.group));
            rows.forEach(function (p) { pagesBox.appendChild(pageRow(p)); });
        });
        if (!any) pagesBox.appendChild(el('div', 'sc-nores', T.nores));
    }
    // Przycisk w panelu filtrów na telefonie (jest niżej na stronie, więc nasłuch na dokumencie).
    document.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('#scAddDrawer')) return;
        var close = document.getElementById('ordersDrawerClose');
        if (close) close.click();
        document.getElementById('scAdd').click();
    });
    document.getElementById('scAdd').addEventListener('click', function () {
        search.value = ''; msg.textContent = '';
        drawPages();
        if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
        if (window.matchMedia('(min-width:821px)').matches) search.focus();
    });
    document.getElementById('scClose').addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
    dlg.addEventListener('close', function () { if (!editing) render(); });
    search.addEventListener('input', drawPages);
    custom.addEventListener('submit', function (e) {
        e.preventDefault();
        msg.textContent = '';
        var label = custom.label.value.trim(), href = custom.href.value.trim();
        if (!label || !href) return;
        var before = items.length;
        if (!addItem(href, label)) return;
        save(function () {
            // Serwer zostawia tylko adresy stron panelu - jeśli odrzucił, lista się nie wydłużyła.
            if (items.length <= before) { msg.textContent = T.bad; return; }
            custom.reset();
            drawPages();
        });
    });
})();
</script>
