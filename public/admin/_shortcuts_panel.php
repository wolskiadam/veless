<?php
declare(strict_types=1);

/**
 * Skróty na ekranie głównym - część w treści strony: wygląd, okno „Dodaj skrót” i skrypt (dodawanie z listy
 * stron menu, „ten widok listy”, własny adres; tryb „Układaj”: nazwa, kolejność - przeciąganie albo strzałki - i usuwanie).
 * Dane przygotowuje _shortcuts.php (przed header.php).
 */

use Pase\Support\Shortcuts;

if (empty($scData)) { return; }
$scE = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<style>
    /* Pasek ikon w wierszu tytułu, za „Pobierz teraz”: mała ikona na skrót, nazwa w dymku. */
    .page-title-row .sync-now-form { margin-right:0; }
    .shortcuts { display:flex; align-items:center; gap:4px; min-width:0; margin-right:auto; padding-left:12px; border-left:1px solid var(--line); }
    .sc-list { display:flex; align-items:center; gap:4px; flex-wrap:wrap; min-width:0; }
    .sc-chip { position:relative; display:inline-flex; align-items:center; justify-content:center; width:34px; height:34px; border-radius:9px;
        background:var(--surface); box-shadow:inset 0 0 0 1px var(--line); color:var(--ink-2); text-decoration:none; flex:none;
        transition:background .15s cubic-bezier(.22,1,.36,1), color .15s, box-shadow .15s; }
    a.sc-chip:hover, a.sc-chip:focus-visible { background:var(--surface-2); color:var(--ink); box-shadow:inset 0 0 0 1px var(--ink-3); }
    .sc-ini { font-size:11px; font-weight:600; letter-spacing:.02em; line-height:1; }
    .sc-tool { position:relative; display:inline-flex; align-items:center; justify-content:center; gap:6px; width:34px; height:34px; padding:0; border:0; border-radius:9px;
        background:transparent; color:var(--ink-3); font:inherit; font-size:13px; cursor:pointer; flex:none; }
    .sc-tool:hover { background:var(--surface-2); color:var(--ink); }
    .sc-tool[hidden] { display:none; }
    .sc-add { box-shadow:inset 0 0 0 1px var(--line); border:1px dashed transparent; }
    .shortcuts:not(.is-empty) .sc-add { box-shadow:none; }
    .sc-tool-label { display:none; }
    .sc-tool[aria-pressed="true"] { width:auto; padding:0 12px; background:var(--ink); color:var(--surface); }
    .sc-tool[aria-pressed="true"] .sc-ic-edit { display:none; }
    .sc-tool[aria-pressed="true"] .sc-tool-label { display:inline; }
    /* Dymek z nazwą (urządzenia z myszą). */
    @media (hover:hover) {
        .sc-chip[data-tip]::after, .sc-tool[data-tip]:not([aria-pressed="true"])::after { content:attr(data-tip); position:absolute; top:calc(100% + 6px); left:50%; z-index:30;
            transform:translate(-50%, -2px); padding:5px 9px; border-radius:6px; background:var(--ink); color:var(--surface); font-size:12px; font-weight:500;
            line-height:1.2; white-space:nowrap; pointer-events:none; opacity:0; transition:opacity .12s, transform .12s cubic-bezier(.22,1,.36,1); }
        .sc-chip[data-tip]:hover::after, .sc-chip[data-tip]:focus-visible::after,
        .sc-tool[data-tip]:hover::after, .sc-tool[data-tip]:focus-visible::after { opacity:1; transform:translate(-50%, 0); }
    }
    /* Tryb „Układaj”: ikona + nazwa do edycji, strzałki, usuń; przeciąganie na komputerze. */
    .shortcuts.is-edit .sc-chip { width:auto; padding:0 4px 0 8px; gap:2px; cursor:grab; background:var(--surface-2); color:var(--ink); }
    .shortcuts.is-edit .sc-chip.dragging { opacity:.4; }
    /* Układanie zajmuje na chwilę osobny rząd pod tytułem, żeby nie ściskać przycisków obok. */
    .page-title-row:has(.shortcuts.is-edit) { flex-wrap:wrap; }
    .shortcuts.is-edit { order:5; flex:1 0 100%; flex-wrap:wrap; margin:0; padding:0; border:0; }
    .shortcuts.is-edit .sc-list { flex-wrap:wrap; overflow:visible; }
    .sc-name { width:auto; min-width:3ch; height:26px; padding:0 6px; border:0; border-radius:6px; background:transparent; font:inherit; font-size:13px; color:inherit; field-sizing:content; max-width:24ch; }
    .sc-name:focus { background:var(--surface); box-shadow:0 0 0 2px var(--accent-soft); }
    .sc-icbtn { display:inline-flex; align-items:center; justify-content:center; width:28px; height:28px; padding:0; border:0; border-radius:7px;
        background:transparent; color:var(--ink-2); cursor:pointer; }
    .sc-icbtn:hover { background:var(--surface); color:var(--ink); box-shadow:inset 0 0 0 1px var(--line); }
    .sc-icpop { position:fixed; z-index:1200; display:grid; grid-template-columns:repeat(6, 36px); gap:4px; padding:8px; border-radius:12px;
        background:var(--surface); box-shadow:0 0 0 1px var(--line), 0 16px 40px -12px rgba(20,18,12,.3); }
    .sc-icpop[hidden] { display:none; }
    .sc-icopt { display:inline-flex; align-items:center; justify-content:center; width:36px; height:36px; padding:0; border:0; border-radius:8px;
        background:transparent; color:var(--ink-2); cursor:pointer; }
    .sc-icopt:hover { background:var(--surface-2); color:var(--ink); }
    .sc-icopt.on { background:var(--ink); color:var(--surface); }
    .sc-btn { display:inline-flex; align-items:center; justify-content:center; width:22px; height:24px; padding:0; border:0; border-radius:6px; background:transparent;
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
    .sc-page-ic { display:inline-flex; align-items:center; justify-content:center; width:32px; height:32px; border-radius:8px; flex:none;
        box-shadow:inset 0 0 0 1px var(--line); color:var(--ink-2); background:var(--surface); }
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
        /* Telefon: ikony w osobnym rzędzie pod tytułem (przewijanym w bok); bez skrótów pasek jest ukryty,
           a „Dodaj skrót” jest w panelu filtrów (☰ obok „+”). */
        .page-title-row { flex-wrap:wrap; }
        .page-title-row .sync-now-form { margin-right:auto; }
        .shortcuts { order:4; flex:1 0 100%; margin:-4px 0 0; padding:0; border:0; }
        .shortcuts.is-empty:not(.is-edit) { display:none; }
        .sc-list { flex-wrap:nowrap; overflow-x:auto; scrollbar-width:none; flex:0 1 auto; padding:2px; }
        .sc-list::-webkit-scrollbar { display:none; }
        .sc-chip, .sc-tool { width:40px; height:40px; border-radius:11px; }
        .sc-chip svg { width:20px; height:20px; }
        .sc-dialog { width:auto; max-width:none; margin:auto 0 0; max-height:85vh; border-radius:16px 16px 0 0; padding-bottom:env(safe-area-inset-bottom); }
        .sc-dialog[open] { inset:auto 0 0 0; }
        .sc-page { padding:10px 8px; }
        .sc-custom { grid-template-columns:minmax(0,1fr); }
        .sc-custom input { font-size:16px; }
        .sc-search { font-size:16px; }
    }
</style>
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
        'added' => t('sc.added'), 'addit' => t('sc.add_short'), 'thisView' => t('sc.this_view'),
        'thisViewDesc' => t('sc.this_view_desc'), 'nores' => t('sc.nores'), 'bad' => t('sc.bad_href'), 'full' => t('sc.full', ['n' => \Pase\Support\Shortcuts::MAX]),
        'icon' => t('sc.icon'), 'saveErr' => t('sc.save_err'), 'left' => t('sc.left'), 'right' => t('sc.right'), 'remove' => t('sc.remove'), 'done' => t('sc.done'), 'edit' => t('sc.edit'),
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

    // Ikona skrótu z serwera (Support\Shortcuts::icon); zanim zapis ją zwróci - inicjały.
    function icon(s) {
        if (s.icon) { var t = document.createElement('template'); t.innerHTML = s.icon; return t.content.firstChild; }
        var w = s.label.split(/[\s:\-]+/).filter(Boolean);
        return el('span', 'sc-ini', (w.length > 1 ? w[0][0] + w[1][0] : (w[0] || '?').slice(0, 2)).toUpperCase());
    }
    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
    function shown() { return items.filter(function (s) { return !s.hidden; }); }
    function has(href) { return items.some(function (s) { return s.href === href; }); }
    // Po zapisie lista przychodzi z serwera jako nowe obiekty - pozycje szukamy po adresie, nie po obiekcie.
    function at(href) { for (var k = 0; k < items.length; k++) { if (items[k].href === href) return k; } return -1; }

    function save(then) {
        clearTimeout(saveTimer);
        var sent = items.map(function (s) { return { href: s.href, label: s.label, ic: s.ic || '' }; });
        return fetch('shortcuts_save.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF },
            body: JSON.stringify({ items: sent })
        }).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); }).then(function (res) {
            var hidden = {};
            items.forEach(function (s) { if (s.hidden) hidden[s.href] = true; });
            items = (res.items || []).map(function (s) { return { href: s.href, label: s.label, ic: s.ic || '', icon: s.icon, hidden: !!hidden[s.href] }; });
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
        editBtn.dataset.tip = editing ? T.done : T.edit;
        editBtn.setAttribute('aria-label', editing ? T.done : T.edit);
        if (!vis.length) { return; }
        vis.forEach(function (s, i) {
            if (!editing) {
                var a = el('a', 'sc-chip');
                a.href = s.href;
                a.dataset.tip = s.label;
                a.setAttribute('aria-label', s.label);
                a.appendChild(icon(s));
                list.appendChild(a);
                return;
            }
            var chip = el('span', 'sc-chip');
            chip.draggable = true;
            chip.dataset.i = i;
            var left = el('button', 'sc-btn', '‹'); left.type = 'button'; left.dataset.move = '-1'; left.title = T.left; left.setAttribute('aria-label', T.left + ': ' + s.label); left.disabled = i === 0;
            var name = el('input', 'sc-name'); name.value = s.label; name.maxLength = 40; name.setAttribute('aria-label', s.label);
            var right = el('button', 'sc-btn', '›'); right.type = 'button'; right.dataset.move = '1'; right.title = T.right; right.setAttribute('aria-label', T.right + ': ' + s.label); right.disabled = i === vis.length - 1;
            var del = el('button', 'sc-btn sc-del', '×'); del.type = 'button'; del.title = T.remove; del.setAttribute('aria-label', T.remove + ': ' + s.label);
            left.onclick = function () { move(i, -1); };
            right.onclick = function () { move(i, 1); };
            del.onclick = function () { var k = at(s.href); if (k !== -1) { items.splice(k, 1); } render(); save(); };
            name.oninput = function () {
                var k = at(s.href);
                if (name.value.trim() !== '' && k !== -1) { items[k].label = name.value.trim(); saveSoon(); }
            };
            name.onblur = function () { var k = at(s.href); if (name.value.trim() === '' && k !== -1) name.value = items[k].label; };
            name.onkeydown = function (e) { if (e.key === 'Enter') { e.preventDefault(); name.blur(); } };
            name.addEventListener('mousedown', function (e) { e.stopPropagation(); });
            // Ikona to przycisk: wybór innej ikony (np. gdy dwa skróty dostały tę samą).
            var icb = el('button', 'sc-icbtn'); icb.type = 'button'; icb.title = T.icon; icb.setAttribute('aria-label', T.icon + ': ' + s.label);
            icb.appendChild(icon(s));
            icb.onclick = function (e) { e.stopPropagation(); openIcons(icb, s.href); };
            chip.appendChild(icb); chip.appendChild(left); chip.appendChild(name); chip.appendChild(right); chip.appendChild(del);
            list.appendChild(chip);
        });
    }

    // Wybór ikony (tryb „Układaj”): siatka ikon pod skrótem.
    var pop = el('div', 'sc-icpop'); pop.hidden = true; pop.setAttribute('role', 'listbox'); pop.setAttribute('aria-label', T.icon);
    document.body.appendChild(pop);
    function closeIcons() { pop.hidden = true; }
    function openIcons(anchor, href) {
        pop.textContent = '';
        var k = at(href);
        Object.keys(D.icons).forEach(function (name) {
            var b = el('button', 'sc-icopt' + (k !== -1 && items[k].ic === name ? ' on' : '')); b.type = 'button'; b.dataset.ic = name;
            var t = document.createElement('template'); t.innerHTML = D.icons[name]; b.appendChild(t.content.firstChild);
            b.onclick = function () {
                var j = at(href);
                if (j !== -1) { items[j].ic = name; items[j].icon = D.icons[name]; }
                closeIcons(); render(); save();
            };
            pop.appendChild(b);
        });
        var r = anchor.getBoundingClientRect();
        pop.hidden = false;
        var w = pop.offsetWidth;
        pop.style.left = Math.max(8, Math.min(r.left, document.documentElement.clientWidth - w - 8)) + 'px';
        pop.style.top = (r.bottom + 6) + 'px';
    }
    document.addEventListener('click', function (e) { if (!pop.hidden && !pop.contains(e.target)) closeIcons(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeIcons(); });
    window.addEventListener('scroll', closeIcons, { passive: true });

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
        var page = null;
        D.pages.forEach(function (g) { g.items.forEach(function (p) { if (p.href === href) page = p; }); });
        items.push({ href: href, label: label, icon: page ? page.icon : (D.thisView && D.thisView.href === href ? D.thisView.icon : ''), hidden: false });
        return true;
    }
    function pageRow(p) {
        var b = el('button', 'sc-page' + (has(p.href) ? ' is-added' : ''));
        b.type = 'button';
        b.dataset.href = p.href;
        var ic = el('span', 'sc-page-ic');
        ic.appendChild(icon(p));
        b.appendChild(ic);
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
            pagesBox.appendChild(pageRow({ href: D.thisView.href, label: D.thisView.label, icon: D.thisView.icon, desc: T.thisViewDesc }));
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
