// npm run build, start the local Laravel app, then run:
// BASE_URL=http://127.0.0.1:8000 node --test tests/Browser/public-beginner-pilot-free-cta-contrast.spec.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:8000');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Use a local Laravel server');

function luminance(value) {
    const channels = value.match(/^rgb\(\s*(\d+),\s*(\d+),\s*(\d+)\s*\)$/);
    assert.ok(channels, 'Expected an opaque sRGB color, received ' + value);
    const linear = channels.slice(1).map(channel => {
        const s = Number(channel) / 255;
        return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
}

async function measure(link) {
    const colors = await link.evaluate(element => {
        const style = getComputedStyle(element);
        return {
            text: style.color, fill: style.backgroundColor,
            hover: element.matches(':hover'), keyboard: element.matches(':focus-visible'),
        };
    });
    const radiance = [luminance(colors.text), luminance(colors.fill)];
    return { ...colors, ratio: (Math.max(...radiance) + 0.05) / (Math.min(...radiance) + 0.05) };
}

test('the free beginner CTA remains readable without opening its destination', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN });

    try {
        for (const [width, touch] of [[320, true], [390, true], [320, false], [390, false], [1280, false]]) {
            await t.test(width + 'px ' + (touch ? 'touch' : 'pointer and keyboard'), async scenario => {
                const page = await browser.newPage({
                    viewport: { width, height: 900 }, isMobile: touch, hasTouch: touch, serviceWorkers: 'block',
                });
                try {
                    const destination = '/online/konsultaciya';
                    await page.route('**/*', route => {
                        const request = route.request();
                        const url = new URL(request.url());
                        return url.origin === base.origin && request.method() === 'GET' && url.pathname !== destination
                            ? route.continue()
                            : route.abort();
                    });
                    const guest = new URL('/online/poprobovat', base).href;
                    const response = await page.goto(guest, { waitUntil: 'domcontentloaded' });
                    assert.equal(response?.status(), 200);
                    assert.ok(await page.locator('link[rel="stylesheet"][href*="/build/assets/app-"]').count() >= 1);
                    await page.evaluate(() => document.fonts.ready);

                    const link = page.getByRole('link', { name: 'Начать бесплатно →', exact: true });
                    assert.equal(await link.getAttribute('href'), new URL(destination + '#marathon-form', base).href);
                    const box = await link.boundingBox();
                    assert.ok(box && box.x >= 0 && box.x + box.width <= width + 1);

                    const states = { normal: await measure(link) };
                    if (!touch) {
                        for (let i = 0; i < 100 && !await link.evaluate(a => document.activeElement === a); i++) {
                            await page.keyboard.press('Tab');
                        }
                        states.focus = await measure(link);
                        assert.equal(states.focus.keyboard, true);
                        await link.hover();
                        await link.evaluate(element => Promise.all(element.getAnimations().map(anim => anim.finished)));
                        states.hoverAndFocus = await measure(link);
                        assert.equal(states.hoverAndFocus.hover && states.hoverAndFocus.keyboard, true);
                        await page.keyboard.press('Tab');
                        states.hover = await measure(link);
                        assert.equal(states.hover.hover && !states.hover.keyboard, true);
                    }
                    assert.equal(page.url(), guest);
                    scenario.diagnostic(JSON.stringify({ width, touch, states }));
                    for (const [state, { ratio }] of Object.entries(states)) {
                        assert.ok(ratio >= 4.5, state + ': expected 4.5:1 or better, received ' + ratio.toFixed(3));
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
