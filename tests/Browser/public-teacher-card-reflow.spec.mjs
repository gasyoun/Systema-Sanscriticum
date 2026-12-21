// With APP_ENV=testing and a newly migrated temporary SQLite database, run:
// php tests/fixtures/public-teacher-card-reflow-fixture.php
// Then run npm run build and start the local Laravel server with the same test environment.
// BASE_URL=http://127.0.0.1:18809 node tests/Browser/public-teacher-card-reflow.spec.mjs
import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:18809');
assert.ok(['http:', 'https:'].includes(base.protocol));
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');
const index = new URL('/prepodavately', base).href;
const profile = new URL('/prepodavately/audit-long-name', base).href;
const longName = 'Алексей Пантелеймонович Кондратьев';
const sizes = new Map([[16, [320, 390, 1280]], [24, [320, 390]], [32, [390]]]);
const failures = [];

for (const [font, widths] of sizes) {
    const browser = await chromium.launch({
        executablePath: process.env.CHROMIUM_EXECUTABLE_PATH,
        args: ['--blink-settings=defaultFontSize=' + font],
    });
    try {
        for (const width of widths) {
            const context = await browser.newContext({
                viewport: { width, height: 820 }, serviceWorkers: 'block',
            });
            await context.route('**/*', route => {
                const request = route.request();
                const localGet = request.method() === 'GET'
                    && new URL(request.url()).origin === base.origin;
                return localGet ? route.continue() : route.abort();
            });
            const page = await context.newPage();
            const response = await page.goto(index, { waitUntil: 'load' });
            assert.equal(response?.status(), 200);
            assert.equal(page.url(), index);
            await page.evaluate(() => document.fonts.ready);
            assert.ok(await page.evaluate(() => Array.from(document.styleSheets)
                .some(s => s.href && new URL(s.href).pathname.startsWith('/build/assets/app-'))),
            'Build and serve the real app stylesheet');

            const title = page.getByRole('heading', { name: longName, level: 2, exact: true });
            const card = page.getByRole('link').filter({ has: title });
            await title.waitFor({ state: 'visible' });
            assert.equal(new URL(await card.getAttribute('href'), index).href, profile);
            const measured = await title.evaluate(h => {
                const link = h.closest('a');
                const left = link.getBoundingClientRect().left + link.clientLeft;
                const right = left + link.clientWidth;
                const range = document.createRange();
                range.selectNodeContents(h);
                const clipped = Math.max(0, ...Array.from(range.getClientRects(),
                    r => Math.max(left - r.left, r.right - right)));
                return {
                    defaultFont: parseFloat(getComputedStyle(document.documentElement).fontSize),
                    height: h.offsetHeight, clipped: Math.round(clipped * 10) / 10,
                    clipping: getComputedStyle(link).overflowX,
                };
            });
            assert.equal(measured.defaultFont, font, 'Chromium did not apply the default font size');
            assert.equal(measured.clipping, 'hidden', 'Load the actual compiled card styles');
            const metric = { width, font, ...measured };
            console.log(JSON.stringify(metric));
            if (measured.clipped > 0.5) failures.push(metric);

            if (width === 320) {
                await page.getByRole('link', { name: /Ирина Лебедева/ }).focus();
                await page.keyboard.press('Tab');
                assert.equal(await card.evaluate(a => document.activeElement === a), true);
                const [navigation] = await Promise.all([
                    page.waitForNavigation({ url: profile, waitUntil: 'domcontentloaded' }),
                    page.keyboard.press('Enter'),
                ]);
                assert.equal(navigation?.status(), 200);
                assert.equal(page.url(), profile);
                await page.getByRole('heading', { name: longName, level: 1, exact: true })
                    .waitFor({ state: 'visible' });
            }
            await context.close();
        }
    } finally {
        await browser.close();
    }
}

assert.deepEqual(failures, [], 'Synthetic teacher name was clipped');
