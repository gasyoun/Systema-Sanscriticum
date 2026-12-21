import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

// Run against a local Laravel server; the GitHub Pages mirror is served from its checked-in HTML.
const origin = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:18820');
assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname));
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
const mirror = await readFile(new URL('../../uptime/index.html', import.meta.url));
after(() => browser.close());

async function withPage(path, mode, action) {
    const context = await browser.newContext({
        viewport: { width: 320, height: 844 },
        serviceWorkers: 'block',
        javaScriptEnabled: mode !== 'no-js',
    });
    try {
        await context.addInitScript(kind => {
            const clipboard = kind === 'missing' ? undefined : {
                async writeText(text) {
                    if (kind === 'denied') throw new DOMException('Denied by browser', 'NotAllowedError');
                    window.copiedTemplate = text;
                },
            };
            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: clipboard });
        }, mode);
        await context.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin.origin || route.request().method() !== 'GET') return route.abort();
            if (url.pathname === '/local-uptime-mirror') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: mirror });
            return route.continue();
        });
        const page = await context.newPage();
        page.setDefaultTimeout(4000);
        const response = await page.goto(new URL(path, origin).href);
        assert.equal(response.status(), 200);
        await action(page);
    } finally {
        await context.close();
    }
}

for (const path of ['/uptime', '/local-uptime-mirror']) {
    for (const mode of ['denied', 'missing', 'available']) {
        test(path + ': ' + mode, async () => {
            await withPage(path, mode, async page => {
                const button = page.getByRole('button', { name: 'Скопировать текст', exact: true });
                const template = await page.locator('#tpl').textContent();
                await button.focus();
                const metrics = await button.evaluate(el => ({
                    height: el.getBoundingClientRect().height,
                    color: getComputedStyle(el).color,
                    background: getComputedStyle(el).backgroundColor,
                    outline: getComputedStyle(el).outlineStyle,
                }));
                await page.keyboard.press('Enter');
                if (mode === 'available') {
                    await page.waitForFunction(() => window.copiedTemplate);
                    assert.equal(await page.evaluate(() => window.copiedTemplate), template);
                    assert.equal(await page.locator('#copy-status').textContent(), 'Скопировано.');
                } else {
                    assert.equal(await page.evaluate(() => window.getSelection().toString()), template);
                    assert.match(await page.locator('#copy-status').textContent(), /Текст выделен/);
                }
                assert.equal(await button.evaluate(el => el === document.activeElement), true);
                assert.ok(metrics.height >= 44, 'Copy control should be easy to tap');
                assert.notEqual(metrics.outline, 'none', 'Keyboard focus should be visible');
                const luma = rgb => rgb.match(/\d+/g).slice(0, 3).map(Number)
                    .map(v => ((v /= 255) <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4))
                    .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
                const [a, b] = [luma(metrics.color), luma(metrics.background)].sort((x, y) => y - x);
                assert.ok((a + 0.05) / (b + 0.05) >= 4.5, 'Copy text must have enough contrast');
            });
        });
    }
    test(path + ': without JavaScript', async () => {
        await withPage(path, 'no-js', async page => {
            assert.match(await page.locator('#tpl').innerText(), /сайт не открывается/);
            assert.equal(await page.getByRole('button', { name: 'Скопировать текст' }).count(), 0);
        });
    });
}
