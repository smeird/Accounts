// Run against a local server with Playwright installed. APIs are mocked;
// this test never accesses or changes the user's ledger.
const { chromium, webkit } = require('playwright');
const assert = require('node:assert/strict');
(async () => {
    for (const [name, engine] of Object.entries({ chromium, webkit })) {
        const browser = await engine.launch({ headless: true });
        try {
            for (const paper of (process.env.SCROLL_ORDER === 'paper-first' ? [true, false] : [false, true])) {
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
                await page.evaluate(() => { window.__wheels = []; document.addEventListener('wheel', e => window.__wheels.push([Math.round(e.deltaY), e.target.tagName + '.' + String(e.target.className).slice(0, 40), e.defaultPrevented, document.querySelector('main').scrollTop]), { capture: true, passive: true }); });
                await page.mouse.wheel(0, -400);
                const leftBottom = await movedAbove(bottom - 100);
                if (!leftBottom) console.error('Scroll diagnostics:', JSON.stringify(await page.evaluate(() => {
                    const out = [{ wheels: window.__wheels, at: (el => el && el.tagName + '.' + String(el.className).slice(0, 60))(document.elementFromPoint(1100, 650)) }];
                    for (let el = document.elementFromPoint(1100, 650); el; el = el.parentElement) {
                        const cs = getComputedStyle(el);
                        if (/(auto|scroll|hidden)/.test(cs.overflowY + cs.overflowX) || el.tagName === 'MAIN') {
                            out.push({ el: el.tagName + '.' + String(el.className).slice(0, 60), oy: cs.overflowY, ox: cs.overflowX, st: el.scrollTop, sh: el.scrollHeight, ch: el.clientHeight, sl: el.scrollLeft, sw: el.scrollWidth, cw: el.clientWidth });
                        }
                    }
                    return out;
                })));
                if (!leftBottom) {
                    const top = () => page.evaluate(() => document.querySelector('main').scrollTop);
                    const probe = async (label, fn) => { const before = await top(); await fn(); await page.waitForTimeout(1200); console.error('probe', label, before, '->', await top()); };
                    console.error('activity', JSON.stringify(await page.evaluate(() => new Promise(resolve => {
                        let mutations = 0, resizes = 0, frames = 0, scrolls = 0; const seen = {};
                        const mo = new MutationObserver(list => { mutations += list.length; list.forEach(m => { const k = (m.target.className || m.target.nodeName) + ':' + m.type + ':' + (m.attributeName || ''); seen[k] = (seen[k] || 0) + 1; }); });
                        mo.observe(document.body, { subtree: true, childList: true, attributes: true, characterData: true });
                        const ro = new ResizeObserver(e => { resizes += e.length; }); document.querySelectorAll('main, main *').forEach(el => ro.observe(el));
                        const main = document.querySelector('main'); main.addEventListener('scroll', () => scrolls++);
                        main.scrollTop = 0;
                        const tick = () => { frames++; if (frames < 1e6) requestAnimationFrame(tick); }; requestAnimationFrame(tick);
                        setTimeout(() => { mo.disconnect(); ro.disconnect(); resolve({ mutations, resizes, frames, scrolls, top: main.scrollTop, anchor: getComputedStyle(main).overflowAnchor, seen: Object.entries(seen).sort((a, b) => b[1] - a[1]).slice(0, 6) }); }, 1000);
                    }))));
                    await probe('anchor none + programmatic', () => page.evaluate(() => { const m = document.querySelector('main'); m.style.overflowAnchor = 'none'; m.scrollTop = 200; }));
                    await probe('same point again', () => page.mouse.wheel(0, -400));
                    await probe('header area', async () => { await page.mouse.move(700, 120); await page.mouse.wheel(0, -400); });
                    await probe('sidebar edge of main', async () => { await page.mouse.move(300, 500); await page.mouse.wheel(0, -400); });
                    await probe('nudge down then up', async () => { await page.mouse.move(1100, 650); await page.mouse.wheel(0, 50); await page.waitForTimeout(500); await page.mouse.wheel(0, -400); });
                    await probe('programmatic', () => page.evaluate(() => { document.querySelector('main').scrollTop -= 400; }));
                    await probe('wheel after programmatic', () => page.mouse.wheel(0, -400));
                }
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
