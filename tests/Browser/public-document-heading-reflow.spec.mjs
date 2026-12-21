// Build with npm run build, start the local Laravel app, then run:
// BASE_URL=http://127.0.0.1:8000 node --test tests/Browser/public-document-heading-reflow.spec.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');

const titles = {
    oferta: 'Публичная оферта',
    privacy: 'Политика конфиденциальности (PDF)',
    'soglasie-media': 'Согласие на использование фото- и видеоматериалов',
};
const cases = [
    ['privacy', 320, 16],
    ['privacy', 320, 20],
    ['privacy', 320, 24],
    ['privacy', 320, 32],
    ['privacy', 390, 24],
    ['privacy', 390, 32],
    ['privacy', 640, 32],
    ['privacy', 1280, 16],
    ['soglasie-media', 320, 24],
    ['soglasie-media', 390, 32],
    ['oferta', 320, 32],
    ['oferta', 1280, 16],
];

async function withDocument(browser, slug, width, textSize, check) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, serviceWorkers: 'block' });

    try {
        await page.route('**/*', route => {
            const request = route.request();
            return new URL(request.url()).origin === base.origin && request.method() === 'GET'
                ? route.continue()
                : route.abort();
        });

        const response = await page.goto(new URL('/dokumenty/' + slug, base).href, { waitUntil: 'domcontentloaded' });
        assert.equal(response?.status(), 200);
        if (textSize !== 16) {
            await page.addStyleTag({ content: 'html { font-size: ' + textSize + 'px !important; }' });
        }
        await page.evaluate(() => document.fonts.ready);

        const title = page.getByRole('heading', { level: 1, name: titles[slug], exact: true });
        const download = page.getByRole('link', { name: 'Скачать PDF', exact: true });
        const pdf = new URL('/docs/' + slug + '.pdf', base).href;
        assert.equal(await download.getAttribute('href'), pdf);
        assert.equal(await download.getAttribute('download'), '');
        assert.equal(await page.locator('iframe').evaluateAll((frames, url) => frames.some(frame => frame.src === url), pdf), true);
        await check({ page, title, download, pdf });
    } finally {
        await page.close();
    }
}

test('document headings reflow next to the unchanged PDF download', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });

    try {
        for (const [slug, width, textSize] of cases) {
            await t.test(slug + ' at ' + width + 'px / ' + textSize + 'px', async scenario => {
                await withDocument(browser, slug, width, textSize, async ({ title, download }) => {
                    const box = await title.evaluate(element => {
                        const parent = element.parentElement;
                        const range = document.createRange();
                        range.selectNodeContents(element);
                        const text = [...range.getClientRects()].filter(rect => rect.width > 0);
                        const container = parent.getBoundingClientRect();
                        const viewportRight = document.documentElement.clientWidth;
                        const boundary = Math.min(container.right, viewportRight);
                        return {
                            viewportRight,
                            direction: getComputedStyle(parent).flexDirection,
                            left: container.left,
                            right: boundary,
                            titleRight: Math.max(...text.map(rect => rect.right)),
                            titleLeft: Math.min(...text.map(rect => rect.left)),
                            lines: new Set(text.map(rect => rect.top)).size,
                        };
                    });

                    assert.equal(box.viewportRight, width);
                    // Ensure the real Vite stylesheet, not just unstyled markup, was loaded.
                    assert.equal(box.direction, width < 640 ? 'column' : 'row');
                    assert.ok(box.lines >= 1);
                    assert.ok(box.titleLeft >= box.left - 1 && box.titleRight <= box.right + 1,
                        'Heading text must fit: ' + JSON.stringify(box));
                    const button = await download.boundingBox();
                    assert.ok(button && button.x >= box.left - 1 && button.x + button.width <= box.right + 1);
                    if (slug === 'oferta' && width === 1280) {
                        assert.equal(box.lines, 1, 'A short desktop heading stays on one line');
                    }
                    scenario.diagnostic(JSON.stringify({ slug, width, textSize, ...box }));
                });
            });
        }

        await t.test('Tab and Enter open the same public PDF', async () => {
            await withDocument(browser, 'oferta', 390, 24, async ({ page, download, pdf }) => {
                for (let i = 0; i < 80 && !await download.evaluate(link => link === document.activeElement); i++) {
                    await page.keyboard.press('Tab');
                }
                assert.equal(await download.evaluate(link => link.matches(':focus-visible')), true);
                const [file] = await Promise.all([page.waitForEvent('download'), page.keyboard.press('Enter')]);
                assert.equal(file.url(), pdf);
                assert.equal(file.suggestedFilename(), 'oferta.pdf');
                await file.cancel();
            });
        });
    } finally {
        await browser.close();
    }
});
