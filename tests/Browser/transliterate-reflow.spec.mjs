// Run against a local Laravel server with HUB_TRANSLITERATE=true and npm run build.
// BASE_URL=http://127.0.0.1:18809 node tests/Browser/transliterate-reflow.spec.mjs
import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:18809');
assert.ok(['http:', 'https:'].includes(base.protocol));
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');
const target = new URL('/transliterate', base).href;
const canonical = new URL('/sanskritorium', base).href;
const cases = ['rāma', 'bhagavadgītātātparyanirṇaya', 'dharmakṣetrekurukṣetresamavetāyuyutsavaḥ'];
const failures = [];

for (const [defaultFont, widths] of [[16, [320, 390, 1280]], [24, [320, 390]]]) {
    const browser = await chromium.launch({
        executablePath: process.env.CHROMIUM_EXECUTABLE_PATH,
        args: ['--blink-settings=defaultFontSize=' + defaultFont],
    });
    try {
        for (const width of widths) {
            const context = await browser.newContext({
                viewport: { width, height: 820 }, serviceWorkers: 'block',
            });
            await context.route('**/*', route => {
                const req = route.request();
                const localGet = req.method() === 'GET' && new URL(req.url()).origin === base.origin;
                return localGet ? route.continue() : route.abort();
            });
            const page = await context.newPage();
            const response = await page.goto(target, { waitUntil: 'load' });
            assert.equal(response?.status(), 200);
            assert.equal(page.url(), target, 'Expected the guest pilot without a redirect');
            await page.getByRole('heading', { name: 'Транслитерация', level: 1, exact: true })
                .waitFor({ state: 'visible' });
            assert.ok(await page.evaluate(() => Array.from(document.styleSheets)
                .some(s => s.href && new URL(s.href).pathname.startsWith('/build/assets/app-'))),
            'Build and serve the real app stylesheet');
            assert.equal(await page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize)),
            defaultFont);

            const input = page.getByLabel('Введите слово или имя (IAST)');
            const first = page.locator('#hub-diacritics').getByRole('button', { name: 'ā', exact: true });
            await first.waitFor({ state: 'visible' });
            await input.focus();
            await page.keyboard.press('Tab');
            assert.equal(await first.evaluate(el => document.activeElement === el), true);

            const deva = page.locator('#hub-result-deva');
            const iast = page.locator('#hub-result-iast');
            const slp1 = page.locator('#hub-result-slp1');
            for (const sample of cases) {
                await input.click();
                await page.keyboard.press('Control+a');
                await page.keyboard.press('Backspace');
                await page.keyboard.type(sample);
                assert.equal(await input.inputValue(), sample);
                await page.evaluate(() => document.fonts.ready);

                const outputs = { deva: await deva.textContent(), iast: await iast.textContent(), slp1: await slp1.textContent() };
                assert.match(outputs.deva, /\p{Script=Devanagari}/u);
                assert.equal(outputs.iast, sample);
                assert.notEqual(outputs.slp1, '—');
                if (sample === 'rāma') assert.deepEqual(outputs, { deva: 'राम', iast: 'rāma', slp1: 'rAma' });

                const sizes = await deva.evaluate(p => {
                    const card = p.closest('section').getBoundingClientRect();
                    const range = document.createRange();
                    range.selectNodeContents(p);
                    const rects = Array.from(range.getClientRects());
                    const panel = Math.max(0, ...rects.map(r => Math.max(r.right - card.right, card.left - r.left)));
                    const viewport = Math.max(0, ...rects.map(r => Math.max(r.right - innerWidth, -r.left)));
                    return {
                        lines: new Set(rects.map(r => Math.round(r.top))).size,
                        panel: Math.round(panel * 10) / 10,
                        viewport: Math.round(viewport * 10) / 10,
                    };
                });
                const result = { width, defaultFont, sample, outputs, ...sizes };
                console.log(JSON.stringify(result));
                if (sizes.panel > 0.5 || sizes.viewport > 0.5) failures.push(result);
            }

            if (width === 320) {
                const link = page.getByRole('contentinfo').getByRole('link', { name: 'Транслитерация', exact: true });
                assert.equal(new URL(await link.getAttribute('href'), base).href, canonical);
                await link.focus();
                const [navigation] = await Promise.all([
                    page.waitForResponse(r => r.url() === canonical && r.request().isNavigationRequest()),
                    page.keyboard.press('Enter'),
                ]);
                assert.equal(navigation.status(), 200);
                await page.getByRole('heading', { name: 'Транслитерация санскрита', level: 1, exact: true })
                    .waitFor({ state: 'visible' });
                await page.locator('#hub-diacritics button').first().waitFor({ state: 'visible' });
                await input.pressSequentially(cases.at(-1));
                assert.equal(await iast.textContent(), cases.at(-1));
                assert.match(await deva.textContent(), /\p{Script=Devanagari}/u);
                assert.ok(await deva.evaluate(p => p.scrollWidth <= p.clientWidth + 1));

            }
            await context.close();
        }
    } finally {
        await browser.close();
    }
}

assert.deepEqual(failures, [], 'Rendered Devanagari escaped its result card');
