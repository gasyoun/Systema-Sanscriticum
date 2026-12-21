// npm run build, start the local Laravel app, then run:
// BASE_URL=http://127.0.0.1:8000 node --test tests/Browser/public-refund-email-reflow.spec.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');

const address = 'rusamskrtam@yandex.ru';
const cases = [
    [320, 16], [320, 20], [320, 24], [320, 32],
    [390, 16], [390, 24], [390, 32],
    [1280, 16],
    [320, 32, true], [390, 32, true],
];

test('the public refund email stays visible at larger text sizes', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });

    try {
        for (const [width, textSize, touch = false] of cases) {
            await t.test(width + 'px / ' + textSize + 'px' + (touch ? ' touch' : ''), async scenario => {
                const page = await browser.newPage({
                    viewport: { width, height: 900 }, isMobile: touch, hasTouch: touch, serviceWorkers: 'block',
                });
                try {
                    await page.route('**/*', route => {
                        const request = route.request();
                        return new URL(request.url()).origin === base.origin && request.method() === 'GET'
                            ? route.continue()
                            : route.abort();
                    });

                    const response = await page.goto(new URL('/vozvrat', base).href, { waitUntil: 'domcontentloaded' });
                    assert.equal(response?.status(), 200);
                    if (textSize !== 16) {
                        await page.addStyleTag({ content: 'html { font-size: ' + textSize + 'px !important; }' });
                    }
                    await page.evaluate(() => document.fonts.ready);

                    const content = page.getByRole('heading', { name: 'Возврат денег', level: 1 }).locator('..');
                    const link = content.getByRole('link', { name: address, exact: true });
                    const href = await link.getAttribute('href');
                    const url = new URL(href);
                    assert.equal(url.protocol, 'mailto:');
                    assert.equal(url.pathname, address);
                    assert.equal(await content.getByRole('link', { name: 'Написать заявление', exact: true })
                        .getAttribute('href'), href);
                    assert.ok(await page.locator('link[rel="stylesheet"][href*="/build/assets/app-"]').count() >= 1);

                    const box = await link.evaluate(element => {
                        const parent = element.parentElement.getBoundingClientRect();
                        const range = document.createRange();
                        range.selectNodeContents(element);
                        const text = [...range.getClientRects()].filter(rect => rect.width > 0);
                        const viewport = document.documentElement.clientWidth;
                        return {
                            viewport,
                            paragraphLeft: parent.left,
                            rightLimit: Math.min(parent.right, viewport),
                            textLeft: Math.min(...text.map(rect => rect.left)),
                            textRight: Math.max(...text.map(rect => rect.right)),
                            lines: new Set(text.map(rect => rect.top)).size,
                        };
                    });
                    scenario.diagnostic(JSON.stringify({ width, textSize, touch, ...box }));
                    assert.equal(box.viewport, width);
                    assert.ok(box.lines >= 1 && box.textLeft >= box.paragraphLeft - 1 && box.textRight <= box.rightLimit + 1,
                        'Email text must stay inside the paragraph: ' + JSON.stringify(box));
                    if (textSize === 16) {
                        assert.equal(box.lines, 1, 'Ordinary text keeps the email on one line');
                    }
                    if (width === 390 && textSize === 24 && !touch) {
                        for (let i = 0; i < 80 && !await link.evaluate(a => document.activeElement === a); i++) {
                            await page.keyboard.press('Tab');
                        }
                        assert.equal(await link.evaluate(a => a.matches(':focus-visible')), true);
                    }
                } finally {
                    await page.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
