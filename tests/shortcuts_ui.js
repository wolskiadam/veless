'use strict';
// Skróty na ekranie głównym w przeglądarce (komputer 1440 px i telefon 390 px).
// Uruchamiany przez tests/shortcuts_http.php (BASE = adres serwera testowego, SHOTS = katalog na zrzuty, opcjonalnie).
const { chromium } = require('playwright');
const fs = require('fs');

const BASE = process.env.BASE;
const SHOTS = process.env.SHOTS || '';
const pass = (m) => console.log('OK (browser): ' + m);
const fail = (m) => { throw new Error('FAIL (browser): ' + m); };

async function login(ctx) {
    const page = await ctx.newPage();
    await page.goto(BASE + 'admin/login.php');
    await page.fill('#username', 'boss');
    await page.fill('#password', 'Only-Test-Password-42');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    return page;
}
const chips = (page) => page.$$eval('#scList .sc-chip', (els) => els.map((e) => (e.querySelector('input') ? e.querySelector('input').value : e.textContent).trim()));
const saved = (page) => page.waitForResponse((r) => r.url().includes('shortcuts_save.php'));

(async () => {
    const browser = await chromium.launch({ executablePath: fs.existsSync('/opt/pw-browsers/chromium') ? '/opt/pw-browsers/chromium' : undefined });
    const errors = [];
    try {
        const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: SHOTS ? 2 : 1 });
        const page = await login(ctx);
        page.on('pageerror', (e) => errors.push(e.message));
        await page.goto(BASE + 'admin/index.php');
        if (!(await page.locator('#shortcuts .sc-empty').isVisible())) fail('empty panel shows the hint');
        const pos = await page.evaluate(() => ({ sc: document.getElementById('shortcuts').getBoundingClientRect().bottom, band: document.querySelector('.orders-band').getBoundingClientRect().top }));
        if (!(pos.sc <= pos.band)) fail('panel sits above the "Do zrobienia" band');
        pass('empty panel above the band');

        // Dodawanie z listy stron menu (z wyszukiwarką).
        await page.click('#scAdd');
        if (!(await page.locator('#scDialog').isVisible())) fail('"Dodaj skrót" opens the window');
        await page.fill('#scSearch', 'odbiory');
        const rows = await page.$$eval('#scPages .sc-page', (els) => els.map((e) => e.dataset.href));
        if (!rows.includes('courier_pickups.php') || rows.includes('packing.php')) fail('search narrows the list to "Odbiory kurierów" (' + rows.join(',') + ')');
        await Promise.all([saved(page), page.click('#scPages .sc-page[data-href="courier_pickups.php"]')]);
        if ((await page.textContent('#scPages .sc-page[data-href="courier_pickups.php"] .sc-page-state')) !== 'Dodany') fail('added page is marked "Dodany"');
        await page.fill('#scSearch', '');
        for (const href of ['packing.php', 'products.php']) {
            await Promise.all([saved(page), page.click('#scPages .sc-page[data-href="' + href + '"]')]);
        }
        pass('pages added from the menu list');

        // Własny link: pełny adres z przeglądarki zostaje skrócony do strony panelu; obcy adres - komunikat.
        await page.fill('#scCustom input[name=label]', 'Zły');
        await page.fill('#scCustom input[name=href]', 'https://evil.example/strona');
        await Promise.all([saved(page), page.click('#scCustom button[type=submit]')]);
        await page.waitForFunction(() => document.getElementById('scMsg').textContent !== '');
        pass('foreign address refused with a message');
        await page.fill('#scCustom input[name=label]', 'Wysłane');
        await page.fill('#scCustom input[name=href]', BASE + 'admin/index.php?status=shipped');
        await Promise.all([saved(page), page.click('#scCustom button[type=submit]')]);
        if (SHOTS) {
            await page.fill('#scSearch', '');
            await page.screenshot({ path: SHOTS + '/2-komputer-dodawanie.png' });
        }
        await page.click('#scClose');
        let names = await chips(page);
        if (names.join('|') !== 'Odbiory kurierów|Pakowanie|Produkty|Wysłane') fail('four shortcuts in order of adding (' + names.join('|') + ')');
        if ((await page.getAttribute('#scList .sc-chip:last-child', 'href')) !== 'index.php?status=shipped') fail('own link points to the panel page');
        if (SHOTS) await page.screenshot({ path: SHOTS + '/1-komputer-skroty.png' });
        pass('own link added; chips are links in order');

        // Układanie: strzałka, zmiana nazwy, usuwanie, przeciąganie.
        await page.click('#scEdit');
        if ((await page.textContent('#scEdit .sc-tool-label')).trim() !== 'Gotowe') fail('arrange mode button says "Gotowe"');
        await Promise.all([saved(page), page.click('#scList .sc-chip:nth-child(2) [data-move="-1"]')]);
        names = await chips(page);
        if (names[0] !== 'Pakowanie') fail('left arrow moves "Pakowanie" first (' + names.join('|') + ')');
        await page.fill('#scList .sc-chip:nth-child(2) .sc-name', 'Odbiory');
        await saved(page);
        await Promise.all([saved(page), page.click('#scList .sc-chip:nth-child(3) .sc-del')]);
        await page.dragAndDrop('#scList .sc-chip:nth-child(3)', '#scList .sc-chip:nth-child(1)', { targetPosition: { x: 4, y: 10 } });
        await saved(page);
        if (SHOTS) await page.screenshot({ path: SHOTS + '/3-komputer-ukladanie.png', clip: { x: 0, y: 80, width: 1440, height: 260 } });
        await page.click('#scEdit');
        await page.reload();
        names = await chips(page);
        if (names.join('|') !== 'Wysłane|Pakowanie|Odbiory') fail('order, new name and removal kept after reload (' + names.join('|') + ')');
        pass('arrange: arrow, rename, remove and drag saved');

        // „Ten widok”: bieżące filtry listy jako skrót.
        await page.goto(BASE + 'admin/index.php?status=processing');
        await page.click('#scAdd');
        const first = page.locator('#scPages .sc-page').first();
        if ((await first.getAttribute('data-href')) !== 'index.php?status=processing' || !(await first.textContent()).includes('Zamówienia: W realizacji')) fail('"this view" offered first');
        await Promise.all([saved(page), first.click()]);
        await page.click('#scClose');
        if (!(await chips(page)).includes('Zamówienia: W realizacji')) fail('"this view" added');
        pass('"this view" with filters added');
        await page.close();

        // Telefon: jeden rząd przewijany w bok, okno jako arkusz od dołu.
        const mctx = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: SHOTS ? 3 : 1, isMobile: true, hasTouch: true });
        const m = await login(mctx);
        m.on('pageerror', (e) => errors.push(e.message));
        await m.goto(BASE + 'admin/index.php');
        const lay = await m.evaluate(() => {
            const r = document.getElementById('shortcuts').getBoundingClientRect();
            const l = document.getElementById('scList');
            return { h: r.height, right: r.right, vw: document.documentElement.clientWidth, sw: document.documentElement.scrollWidth, scroll: l.scrollWidth > l.clientWidth };
        });
        if (lay.h > 48 || lay.right > lay.vw + 1 || lay.sw > lay.vw) fail('one row, no page scroll on the phone (' + JSON.stringify(lay) + ')');
        if (SHOTS) await m.screenshot({ path: SHOTS + '/4-telefon-skroty.png' });
        await m.click('#scAdd');
        const sheet = await m.locator('#scDialog').boundingBox();
        if (Math.abs(sheet.y + sheet.height - 844) > 2 || sheet.width < 380) fail('window is a bottom sheet on the phone (' + JSON.stringify(sheet) + ')');
        if (SHOTS) await m.screenshot({ path: SHOTS + '/5-telefon-dodawanie.png' });
        await m.click('#scClose');
        // Panel filtrów (☰) też ma „Dodaj skrót” - tak dodaje się pierwszy skrót, gdy pustego paska nie widać.
        await m.click('#ordersDrawerOpen');
        await m.click('#scAddDrawer');
        if (!(await m.locator('#scDialog').isVisible()) || await m.locator('#ordersDrawer.open').count()) fail('"Dodaj skrót" in the filter panel opens the window');
        await m.click('#scClose');
        await m.click('#scEdit');
        if (SHOTS) await m.screenshot({ path: SHOTS + '/6-telefon-ukladanie.png', clip: { x: 0, y: 0, width: 390, height: 360 } });
        pass('phone: single row and bottom sheet');

        if (errors.length) fail('no JS errors: ' + errors.join(' | '));
    } finally {
        await browser.close();
    }
})().catch((e) => { console.error(e.message); process.exit(1); });
