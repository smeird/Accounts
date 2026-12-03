// Run against a local server with Playwright installed. APIs are mocked;
// this test never accesses or changes the user's ledger.
const { chromium, webkit } = require('playwright');
const assert = require('node:assert/strict');
(async () => {
    for (const [name, engine] of Object.entries({ chromium, webkit })) {
        const browser = await engine.launch({ headless: true });
        try {
            for (const paper of [false, true]) {
                const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
                await page.route('https://code.highcharts.com/**', route => route.abort());
                await page.route('**/php_backend/public/**', route => {
                    const path = new URL(route.request().url()).pathname;
                    let json = {};
                    if (path.endsWith('/current_user.php')) json = { username: 'Preview' };
                    if (path.endsWith('/search_transactions.php')) json = { results: Array.from({ length: 100 }, (_, i) => ({
                        id: i + 1, date: '2026-10-01', amount: -25, description: `Example purchase ${i + 1}`,
                        category_name: 'Shopping', tag_name: 'Shop', segment_name: 'Living'
                    })) };
                    return route.fulfill({ json });
                });
                await page.goto((process.env.ACCOUNTS_TEST_URL || 'http://localhost:8000') + '/frontend/search.html', { waitUntil: 'domcontentloaded' });
                await page.waitForFunction(() => document.getElementById('search-status').textContent === '100 results found');
                await page.waitForFunction(() => document.querySelector('.app-shell-main') && document.getElementById('theme-professional-css')?.sheet);
                // Switch theme the way the sidebar's Paper view switch does, including its event.
                await page.evaluate(value => { document.body.classList.toggle('theme-professional', value); document.dispatchEvent(new CustomEvent('theme-changed', { detail: { professional: value } })); }, paper);
                const main = page.locator('main');
                // An overflowing root (e.g. a hidden chart description positioned against
                // <body>) makes Safari send wheel gestures to the root instead of the panel.
                assert.equal(await page.evaluate(() => document.documentElement.scrollHeight), 900, 'Nothing stretches the root beyond the shell');
                assert.ok(await main.evaluate(el => el.firstElementChild.getBoundingClientRect().top <= 13), 'Compact top gutter in both themes');
                // Allow the table's first layout and the shell's font pass to settle.
                await page.waitForTimeout(500);
                await page.mouse.move(1150, 700);
                // WebKit animates wheel scrolling, so measure only once the panel has settled.
                const settle = () => main.evaluate(el => new Promise(resolve => {
                    let last = el.scrollTop, stable = 0, ticks = 0;
                    const timer = setInterval(() => {
                        ticks++;
                        stable = el.scrollTop === last ? stable + 1 : 0;
                        last = el.scrollTop;
                        if (stable >= 4 || ticks >= 60) { clearInterval(timer); resolve(last); }
                    }, 50);
                }));
                // A settled table must not keep rebuilding itself (a redraw loop pins the
                // workspace scroll position in WebKit's Paper view).
                const rebuilds = await page.evaluate(() => new Promise(resolve => {
                    let count = 0;
                    const observer = new MutationObserver(list => { count += list.filter(m => m.target.classList && m.target.classList.contains('tabulator-table')).length; });
                    observer.observe(document.querySelector('main'), { subtree: true, childList: true });
                    setTimeout(() => { observer.disconnect(); resolve(count); }, 1000);
                }));
                assert.equal(rebuilds, 0, 'The settled results table does not keep redrawing');
                await page.mouse.wheel(0, 8000);
                await page.waitForTimeout(300);
                const bottom = await settle();
                assert.ok(bottom > 700, 'Wheel scrolling reaches the lower workspace');
                // WebKit may start an animated scroll late: allow up to 3s for the panel to move.
                const movedAbove = limit => page.waitForFunction(value => document.querySelector('main').scrollTop < value, limit, { timeout: 3000 }).then(() => true, () => false);
                // WebKit keeps a finished wheel gesture latched to its scroll target for a
                // short while; start the reverse gesture as a fresh one, as a person would.
                await page.waitForTimeout(700);
                await page.mouse.move(1100, 650);
                await page.mouse.wheel(0, -400);
                const leftBottom = await movedAbove(bottom - 100);
                if (!leftBottom) console.error('Scroll diagnostics:', JSON.stringify(await page.evaluate(() => {
                    const out = [{ at: (el => el && el.tagName + '.' + String(el.className).slice(0, 60))(document.elementFromPoint(1100, 650)) }];
                    for (let el = document.elementFromPoint(1100, 650); el; el = el.parentElement) {
                        const cs = getComputedStyle(el);
                        if (/(auto|scroll|hidden)/.test(cs.overflowY + cs.overflowX) || el.tagName === 'MAIN') {
                            out.push({ el: el.tagName + '.' + String(el.className).slice(0, 60), oy: cs.overflowY, ox: cs.overflowX, st: el.scrollTop, sh: el.scrollHeight, ch: el.clientHeight, sl: el.scrollLeft, sw: el.scrollWidth, cw: el.clientWidth });
                        }
                    }
                    return out;
                })));
                if (!leftBottom) console.error('Tabulator activity at bottom:', JSON.stringify(await page.evaluate(() => new Promise(resolve => {
                    const table = Tabulator.findTable(document.querySelector('.tabulator'))[0];
                    const counts = {}, sizes = [];
                    const wrap = (obj, name, label) => { if (!obj || typeof obj[name] !== 'function') return; const orig = obj[name]; obj[name] = function () { counts[label] = (counts[label] || 0) + 1; if (sizes.length < 12) sizes.push(label + ':' + table.element.offsetHeight + 'x' + table.element.offsetWidth + '/' + (table.element.parentNode && table.element.parentNode.offsetHeight)); return orig.apply(this, arguments); }; };
                    const rt = table.modules.resizeTable;
                    wrap(rt, 'redrawTable', 'resize.redrawTable'); wrap(rt, 'visibilityChanged', 'resize.visibility');
                    wrap(table, 'redraw', 'table.redraw'); wrap(table.rowManager, 'redraw', 'rows.redraw'); wrap(table.rowManager, 'reRenderInPosition', 'rows.reRenderInPosition');
                    wrap(table.rowManager, 'adjustTableSize', 'rows.adjustTableSize'); wrap(table.rowManager, 'renderTable', 'rows.renderTable');
                    wrap(table.columnManager, 'redraw', 'cols.redraw'); wrap(table.columnManager, 'rerenderColumns', 'cols.rerender');
                    const r = table.rowManager.renderer; ['rerenderRows', 'renderRows', 'scrollRows', 'resize', 'clearRows'].forEach(n => wrap(r, n, 'renderer.' + n));
                    const lm = table.modules.layout; wrap(lm, 'layout', 'layout.layout');
                    setTimeout(() => resolve({ counts, sizes, mode: table.rowManager.getRenderMode(), fixedHeight: table.rowManager.fixedHeight, vis: !!rt.visibilityObserver, cont: !!rt.containerObserver, minH: getComputedStyle(table.element).minHeight, maxH: getComputedStyle(table.element).maxHeight, holder: [table.rowManager.element.scrollHeight, table.rowManager.element.clientHeight, table.rowManager.element.scrollWidth, table.rowManager.element.clientWidth] }), 1000);
                }))));
                assert.ok(leftBottom, 'Upward wheel scrolling leaves the bottom');
                await settle();
                await page.mouse.wheel(0, -400);
                assert.ok(await movedAbove(bottom - 500), 'Further upward scrolling stays responsive');
                await page.close();
                console.log(`PASS: ${name}, ${paper ? 'Paper' : 'Glass'} reverses wheel scrolling from the bottom`);
            }
        } finally { await browser.close(); }
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
