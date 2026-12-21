// npm run build, start the local Laravel app, then run:
// BASE_URL=http://127.0.0.1:8000 node --test tests/Browser/public-privacy-footer-contrast.spec.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');
const address = 'rusamskrtam@yandex.ru';

function readColors(footer) {
    return footer.evaluate(container => {
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 1;
        const context = canvas.getContext('2d', { willReadFrequently: true });
        function rgba(color) {
            context.clearRect(0, 0, 1, 1);
            context.fillStyle = color;
            context.fillRect(0, 0, 1, 1);
            return [...context.getImageData(0, 0, 1, 1).data];
        }
        function luminance(rgb) {
            const linear = rgb.map(value => {
                const s = value / 255;
                return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
            });
            return 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
        }
        return [...container.querySelectorAll('a')].filter(link => link.textContent.trim()).map(link => {
            const fg = rgba(getComputedStyle(link).color);
            let bg = rgba(getComputedStyle(link).backgroundColor);
            for (let ancestor = link.parentElement; bg[3] < 255 && ancestor; ancestor = ancestor.parentElement) {
                bg = rgba(getComputedStyle(ancestor).backgroundColor);
            }
            const lights = [luminance(fg), luminance(bg)];
            return { label: link.textContent.trim(), fg, bg,
                ratio: (Math.max(...lights) + 0.05) / (Math.min(...lights) + 0.05),
                hover: link.matches(':hover'), focus: link.matches(':focus-visible') };
        });
    });
}

test('the text links in the public privacy footer keep readable contrast', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });

    try {
        for (const [width, touch] of [[320, true], [390, true], [320, false], [390, false], [1280, false]]) {
            await t.test(width + 'px ' + (touch ? 'touch' : 'pointer and keyboard'), async scenario => {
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
                    const privacy = new URL('/privacy', base).href;
                    const response = await page.goto(privacy, { waitUntil: 'domcontentloaded' });
                    assert.equal(response?.status(), 200);
                    assert.equal(page.url(), privacy);
                    assert.ok(await page.locator('link[rel="stylesheet"][href*="/build/assets/app-"]').count() >= 1);
                    await page.evaluate(() => document.fonts.ready);

                    const footer = page.locator('footer');
                    const label = 'Политика конфиденциальности';
                    const doc = footer.getByRole('link', { name: label, exact: true });
                    const mail = footer.getByRole('link', { name: address, exact: true });
                    assert.equal(await doc.getAttribute('href'), privacy);
                    assert.equal(await mail.getAttribute('href'), 'mailto:' + address);

                    const normal = await readColors(footer);
                    assert.ok(normal.length >= 11, 'Expected the text links, not just social icons');
                    scenario.diagnostic(JSON.stringify({ width, touch, normal }));
                    const unreadable = normal.filter(link => link.ratio < 4.5);
                    assert.equal(unreadable.length, 0, 'Low-contrast footer links: ' + JSON.stringify(unreadable));

                    if (!touch) {
                        for (let i = 0; i < 100 && !await doc.evaluate(el => document.activeElement === el); i++) {
                            await page.keyboard.press('Tab');
                        }
                        const focused = (await readColors(footer)).find(link => link.label === label);
                        assert.equal(focused?.focus, true, 'Tab reaches the first document link');
                        assert.ok(focused.ratio >= 4.5);

                        for (const [locator, name] of [[doc, label], [mail, address]]) {
                            await locator.hover();
                            await locator.evaluate(link => Promise.all(link.getAnimations().map(anim => anim.finished)));
                            const active = (await readColors(footer)).find(link => link.label === name);
                            scenario.diagnostic(JSON.stringify({ width, hover: active }));
                            assert.equal(active?.hover, true);
                            assert.ok(active.ratio >= 4.5, 'Hovered link remains readable');
                        }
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
