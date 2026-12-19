'use strict';
// Zbiorczy druk etykiet z listy zamówień. Uruchamiany przez tests/labels_bulk_http.php.
// 551 ma nową etykietę, 552 już raz drukowaną, 553 bez etykiety. Pierwszy druk: tylko 551.
// Drugi raz z kratką „Drukuj je ponownie”: obie z again=1.
const { chromium } = require('playwright');
const fs = require('fs');

const BASE = process.env.BASE;
const SHOTS = process.env.SHOT_DIR || '';
const pass = (m) => console.log('OK (browser): ' + m);
const fail = (m) => { throw new Error('FAIL (browser): ' + m); };

async function selectRows(page, ids) {
    for (const id of ids) {
        await page.locator('.rowcheck[value="' + id + '"]').check({ force: true });
    }
}

(async () => {
    const browser = await chromium.launch({ executablePath: fs.existsSync('/opt/pw-browsers/chromium') ? '/opt/pw-browsers/chromium' : undefined });
    const errors = [];
    try {
        for (const mobile of [true, false]) {
            const ctx = await browser.newContext(mobile
                ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: SHOTS ? 2 : 1 }
                : { viewport: { width: 1400, height: 900 }, deviceScaleFactor: SHOTS ? 2 : 1 });
            const page = await ctx.newPage();
            page.on('pageerror', (e) => errors.push(e.message));
            page.on('dialog', (d) => { errors.push('unexpected dialog: ' + d.message()); d.dismiss(); });
            await page.goto(BASE + 'admin/login.php');
            await page.fill('#username', 'boss');
            await page.fill('#password', 'Only-Test-Password-42');
            await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
            await page.goto(BASE + 'admin/index.php');

            const agent = [];
            page.on('request', (r) => { if (r.url().includes('label_download.php')) agent.push(r.url()); });

            await selectRows(page, [551, 552, 553]);
            await page.locator('.actionbar > .btn-labels').click();
            await page.waitForSelector('.lbl-bulk:not([hidden]) .lbl-bulk-box');
            const dlg = await page.evaluate(() => {
                const b = document.querySelector('.lbl-bulk-box'), r = b.getBoundingClientRect();
                return {
                    text: b.innerText, go: b.querySelector('.lbl-bulk-go').textContent,
                    rows: [...b.querySelectorAll('.lbl-bulk-list li')].map((li) => li.innerText.replace(/\s+/g, ' ').trim()),
                    l: r.left, r: r.right, vw: innerWidth,
                };
            });
            if (dlg.rows.length !== 2 || !dlg.rows.some((r) => /#551.*WB000071 do druku/.test(r)) || !dlg.rows.some((r) => /#552.*WB000072 Wydrukowano 1×/.test(r))) fail('dialog rows: ' + JSON.stringify(dlg.rows));
            if (!/1 etykieta była już drukowana i zostanie pominięta\. Każda paczka musi mieć własną etykietę\./.test(dlg.text)) fail('no reprint warning: ' + dlg.text);
            if (!/Bez etykiety \(pominięte\): #553/.test(dlg.text)) fail('missing orders not listed: ' + dlg.text);
            if (dlg.go !== 'Drukuj (1)') fail('go button: ' + dlg.go);
            if (dlg.l < 0 || dlg.r > dlg.vw) fail('dialog wider than the screen');
            pass((mobile ? 'phone' : 'desktop') + ': dialog lists labels, the already printed one and the order without a label');
            if (SHOTS) await page.screenshot({ path: SHOTS + '/' + (mobile ? 'telefon' : 'komputer') + '-okno.png' });

            if (!mobile) {
                // Pierwszy druk: tylko nowa etykieta, bez again=1.
                await page.click('.lbl-bulk-go');
                await page.waitForSelector('.lbl-bulk-result');
                const res = await page.evaluate(() => ({
                    result: document.querySelector('.lbl-bulk-result').textContent,
                    rows: [...document.querySelectorAll('.lbl-bulk-list li')].map((li) => li.querySelector('strong').textContent + ' ' + li.className + ':' + li.querySelector('.lb-state').textContent).sort(),
                }));
                if (!/Wysłano do agenta druku: 1 etykieta\./.test(res.result)) fail('result: ' + res.result);
                if (res.rows[0] !== '#551 done:✓ wysłano' || res.rows[1] !== '#552 again skip:pominięta') fail('row states: ' + JSON.stringify(res.rows));
                if (agent.length !== 1 || !/shipment=71&printer=A4&agent=1$/.test(agent[0])) fail('agent requests: ' + JSON.stringify(agent));
                pass('desktop: only the new label goes to the agent, the printed one is skipped');
                if (SHOTS) await page.screenshot({ path: SHOTS + '/komputer-wynik.png' });
                await page.click('.lbl-bulk-cancel');
                if (await page.isVisible('.lbl-bulk')) fail('dialog did not close');
                agent.length = 0;

                // Drugi raz: obie są już drukowane - „Drukuj (0)” dopóki nie zaznaczysz kratki.
                await page.locator('.actionbar > .btn-labels').click();
                await page.waitForSelector('.lbl-bulk:not([hidden]) .lbl-bulk-go');
                if (!(await page.isDisabled('.lbl-bulk-go')) || (await page.textContent('.lbl-bulk-go')) !== 'Drukuj (0)') fail('go should be disabled with nothing new');
                await page.check('.lbl-bulk-again');
                if ((await page.textContent('.lbl-bulk-go')) !== 'Drukuj (2)') fail('ticking reprint does not count both');
                await page.click('.lbl-bulk-go');
                await page.waitForSelector('.lbl-bulk-result');
                if (agent.length !== 2 || !agent.every((u) => u.endsWith('&again=1'))) fail('reprint requests: ' + JSON.stringify(agent));
                const res2 = await page.textContent('.lbl-bulk-result');
                if (!/Wysłano do agenta druku: 2 etykiety\./.test(res2)) fail('result 2: ' + res2);
                pass('desktop: reprint only after ticking the box, sent with again=1');
            } else {
                await page.click('.lbl-bulk-cancel');
                if (agent.length) fail('cancel sent something: ' + JSON.stringify(agent));
                pass('phone: cancel sends nothing');
            }
            await ctx.close();
        }
        if (errors.length) fail('page errors: ' + errors.join(' | '));
    } finally {
        await browser.close();
    }
})().catch((e) => { console.error(e.message || e); process.exit(1); });
