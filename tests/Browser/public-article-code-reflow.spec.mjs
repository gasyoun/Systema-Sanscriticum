// Copy fixtures/synthetic-article-code-fixture.php into a temp directory beside
// an empty synthetic-article.sqlite. With APP_ENV=testing, DB_CONNECTION=sqlite,
// and DB_DATABASE set to that absolute database path, migrate and run the copied
// fixture from the Laravel root. Build Vite and start that isolated local app:
// BASE_URL=http://127.0.0.1:8000 node --test tests/Browser/public-article-code-reflow.spec.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');
const path = '/s/a5-synthetic-article-code';
const example = 'const note = "Sandhi joins the ending of one word and the beginning of the next"; // explanatory example: read and copy this full line';

async function measure(block) {
    return block.evaluate(element => {
        const box = element.getBoundingClientRect();
        const code = element.querySelector('code');
        const text = code.firstChild;
        const full = document.createRange();
        full.selectNodeContents(code);
        const tail = document.createRange();
        tail.setStart(text, text.length - 9);
        tail.setEnd(text, text.length);
        const end = tail.getBoundingClientRect();
        return {
            viewport: document.documentElement.clientWidth, pageWidth: document.documentElement.scrollWidth,
            width: element.clientWidth, contentWidth: element.scrollWidth,
            left: box.left, right: box.right, lastTextLeft: end.left, lastTextRight: end.right,
            overflowX: getComputedStyle(element).overflowX,
            lines: new Set([...full.getClientRects()].filter(rect => rect.width > 0).map(rect => rect.top)).size,
            scrollLeft: element.scrollLeft, pageScroll: window.scrollX,
        };
    });
}

test('long article code is readable without scrolling the whole page horizontally', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });

    try {
        for (const [width, touch] of [[320,true],[390,true],[320,false],[390,false],[1280,false]]) {
            await t.test(width + 'px ' + (touch ? 'touch' : 'keyboard'), async scenario => {
                const page = await browser.newPage({
                    viewport: { width, height: 900 }, isMobile: touch, hasTouch: touch, serviceWorkers: 'block',
                });
                try {
                    await page.route('**/*', route => {
                        const request = route.request();
                        const url = new URL(request.url());
                        return url.origin === base.origin && request.method() === 'GET'
                            && (url.pathname === path || url.pathname.startsWith('/build/') || url.pathname.startsWith('/images/'))
                            ? route.continue()
                            : route.abort();
                    });
                    const response = await page.goto(new URL(path, base).href, { waitUntil: 'domcontentloaded' });
                    assert.equal(response?.status(), 200);
                    assert.ok(await page.locator('link[rel=stylesheet][href*="/build/assets/article-"]').count() >= 1);
                    await page.evaluate(() => document.fonts.ready);

                    const block = page.locator('#fixture-long-code');
                    const short = page.locator('#fixture-short-code');
                    assert.equal(await block.textContent(), example);
                    assert.equal(await short.textContent(), 'rama');
                    assert.ok(await short.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
                    const before = await measure(block);
                    scenario.diagnostic(JSON.stringify({ width, touch, before }));
                    assert.equal(before.viewport, width);
                    assert.equal(before.lines, 1, 'The code line is not wrapped');
                    assert.ok(before.contentWidth > before.width, 'Fixture is wider than its code viewport');
                    assert.equal(before.overflowX, 'auto', 'The code block must be its own horizontal scroll area');
                    assert.equal(before.pageWidth, width, 'The page itself has no horizontal overflow');

                    if (!touch) {
                        for (let count = 0; count < 100 && !await block.evaluate(el => document.activeElement === el); count++) {
                            await page.keyboard.press('Tab');
                        }
                        assert.equal(await block.evaluate(element => element.matches(':focus-visible')), true);
                        await page.keyboard.press('ArrowRight');
                        await page.waitForFunction(() => document.querySelector('#fixture-long-code').scrollLeft > 0, null,
                            { timeout: 3000 });
                        assert.equal(await page.evaluate(() => window.scrollX), 0);
                        scenario.diagnostic(JSON.stringify({ width, keyboardScroll: (await measure(block)).scrollLeft }));
                    }

                    await block.evaluate(element => { element.scrollLeft = element.scrollWidth; });
                    const after = await measure(block);
                    scenario.diagnostic(JSON.stringify({ width, touch, after }));
                    assert.ok(after.lastTextLeft >= after.left - 1 && after.lastTextRight <= after.right + 1,
                        'The intact end of the code line can be brought into view');
                    assert.equal(after.pageScroll, 0);
                } finally {
                    await page.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
