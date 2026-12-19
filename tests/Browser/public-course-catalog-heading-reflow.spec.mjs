// npm run build; start local Laravel with SQLite and the two public labels below.
// BASE_URL=http://127.0.0.1:8000 node --test tests/Browser/public-course-catalog-heading-reflow.spec.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');

const titles = {
    '/online': 'Курсы санскрита и хинди онлайн',
    '/online/kategoriya/recitaciia': 'Курсы санскрита: Рецитация',
    '/online/kategoriya/kalligrafiya-devanagari': 'Курсы санскрита: Каллиграфия деванагари',
};
const settings = [
    { textSize: 16, widths: [320, 390, 1280] },
    { textSize: 24, widths: [320] },
    { textSize: 32, widths: [320, 390, 1280] },
];

async function headingMetrics(page, path, title) {
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        return request.method() === 'GET' && url.origin === base.origin &&
            (url.pathname === path || /^\/(?:build\/|fonts\/|images\/|favicon\.ico$)/.test(url.pathname))
            ? route.continue()
            : route.abort();
    });

    const response = await page.goto(new URL(path, base).href, { waitUntil: 'domcontentloaded' });
    assert.equal(response?.status(), 200);
    await page.evaluate(() => document.fonts.ready);

    const heading = page.getByRole('heading', { level: 1, name: title, exact: true });
    assert.equal(await heading.count(), 1);
    return heading.evaluate(element => {
        const range = document.createRange();
        range.selectNodeContents(element);
        const lines = [...range.getClientRects()].filter(rect => rect.width > 0);
        const box = element.getBoundingClientRect();
        // Measure the heading itself. Overflow elsewhere in the shared layout is unrelated.
        return {
            left: box.left,
            right: Math.min(box.right, document.documentElement.clientWidth),
            textLeft: Math.min(...lines.map(rect => rect.left)),
            textRight: Math.max(...lines.map(rect => rect.right)),
            lineCount: new Set(lines.map(rect => rect.top)).size,
            headingSize: parseFloat(getComputedStyle(element).fontSize),
            rootSize: parseFloat(getComputedStyle(document.documentElement).fontSize),
        };
    });
}

test('public catalog headings fit when visitors enlarge text', async t => {
    for (const { textSize, widths } of settings) {
        const browser = await chromium.launch({
            executablePath: process.env.CHROMIUM_BIN,
            args: ['--blink-settings=defaultFontSize=' + textSize],
        });
        try {
            for (const width of widths) {
                for (const [path, title] of Object.entries(titles)) {
                    await t.test(path + ' at ' + width + 'px / ' + textSize + 'px', async scenario => {
                        const page = await browser.newPage({
                            viewport: { width, height: 900 },
                            javaScriptEnabled: false,
                            serviceWorkers: 'block',
                        });
                        try {
                            const metrics = await headingMetrics(page, path, title);
                            scenario.diagnostic(JSON.stringify({ path, width, textSize, ...metrics }));
                            assert.equal(metrics.rootSize, textSize);
                            assert.ok(metrics.headingSize > metrics.rootSize, 'Compiled Vite styles must be loaded');
                            assert.ok(metrics.lineCount > 0);
                            assert.ok(metrics.textLeft >= metrics.left - 1 && metrics.textRight <= metrics.right + 1,
                                'Heading text must stay inside its column');
                            if (textSize === 16 && width === 1280 && path === '/online') {
                                assert.equal(metrics.lineCount, 1, 'Default desktop title remains a single line');
                            }
                        } finally {
                            await page.close();
                        }
                    });
                }
            }
        } finally {
            await browser.close();
        }
    }
});
