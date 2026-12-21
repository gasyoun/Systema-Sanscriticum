import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const url = 'http://localhost/lila/ligatures/top-50/';
const types = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css' };
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

try {
    for (const failingAsset of ['/lila/ligatures/data.js', '/lila/match/engine.js']) {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        const page = await context.newPage();
        const errors = [];
        let assetAvailable = false;
        page.on('pageerror', error => errors.push(error.message));
        await context.route('**/*', async route => {
            const request = new URL(route.request().url());
            if (request.origin !== new URL(url).origin || !request.pathname.startsWith('/lila/')) {
                return route.abort();
            }
            if (request.pathname === failingAsset && !assetAvailable) {
                return route.fulfill({ status: 503, body: '' });
            }
            const file = request.pathname.endsWith('/') ? request.pathname + 'index.html' : request.pathname;
            const type = types[file.split('.').at(-1)];
            if (!type) return route.abort();
            try {
                return await route.fulfill({ body: await readFile(new URL('../../public' + file, import.meta.url)), contentType: type });
            } catch (error) {
                if (error.code !== 'ENOENT') throw error;
                return route.abort();
            }
        });
        await page.goto(url);
        assert.deepEqual(errors, [], 'An unavailable exercise asset must not crash the page');
        assert.match(await page.locator('#ligatures-load-status').innerText(), /Не удалось загрузить карточки/);
        const retry = page.getByRole('button', { name: 'Повторить загрузку' });
        await retry.waitFor({ state: 'visible' });
        for (let n = 0; n < 8; n++) {
            await page.keyboard.press('Tab');
            if (await retry.evaluate(el => document.activeElement === el)) break;
        }
        assert.equal(await retry.evaluate(el => document.activeElement === el), true);

        assetAvailable = true;
        await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.keyboard.press('Enter')]);
        assert.equal(page.url(), url);
        assert.equal(await retry.count(), 0);
        assert.equal(await page.locator('#app .card').count(), 20);
        await page.getByRole('button', { name: 'Заново', exact: true }).click();
        assert.equal(await page.locator('#app .card').count(), 20);
        assert.deepEqual(errors, []);
        await context.close();
    }
} finally {
    await browser.close();
}
