import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://localhost';
const types = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css' };
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

for (const [level, language] of [['top-10', 'ru'], ['top-10', 'en'], ['top-200', 'ru']]) {
    for (const asset of ['/lila/ligatures/data.js', '/lila/match/engine.js']) {
        test([level, language, asset].join(' '), async () => {
            const url = origin + '/lila/ligatures/' + level + '/';
            const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
            try {
                let fail = false;
                const errors = [];
                const page = await context.newPage();
                page.setDefaultTimeout(4000);
                page.on('pageerror', e => errors.push(e.message));
                await context.route('**/*', async route => {
                    const request = new URL(route.request().url());
                    if (request.origin !== origin || !request.pathname.startsWith('/lila/')) return route.abort();
                    if (request.pathname === asset && fail) return route.fulfill({ status: 503, body: '' });
                    const file = request.pathname.endsWith('/') ? request.pathname + 'index.html' : request.pathname;
                    const contentType = types[file.split('.').at(-1)];
                    if (!contentType) return route.abort();
                    let body;
                    try {
                        body = await readFile(new URL('../../public' + file, import.meta.url));
                    } catch (error) {
                        if (error.code !== 'ENOENT') throw error;
                        return route.abort();
                    }
                    return route.fulfill({ body, contentType });
                });
                await page.goto(url);
                if (language === 'en') {
                    await Promise.all([
                        page.waitForEvent('load'),
                        page.getByRole('button', { name: 'EN', exact: true }).click(),
                    ]);
                    assert.equal(await page.locator('h1').innerText(), 'Top-10 ligatures');
                }
                assert.equal(await page.locator('#app .card').count(), 20);
                const heading = await page.locator('h1').innerText();
                fail = true;
                await page.reload();
                assert.deepEqual(errors, [], 'An unavailable exercise asset must not crash the page');
                assert.match(await page.getByRole('status').innerText(), language === 'en'
                    ? /Could not load the cards/ : /Не удалось загрузить карточки/);
                const retry = page.getByRole('button', { name: language === 'en' ? 'Retry loading' : 'Повторить загрузку' });
                await retry.waitFor({ state: 'visible' });
                for (let n = 0; n < 8; n++) {
                    await page.keyboard.press('Tab');
                    if (await retry.evaluate(el => document.activeElement === el)) break;
                }
                assert.equal(await retry.evaluate(el => document.activeElement === el), true);

                fail = false;
                await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.keyboard.press('Enter')]);
                assert.equal(page.url(), url);
                assert.equal(await retry.count(), 0);
                assert.equal(await page.locator('h1').innerText(), heading);
                assert.equal(await page.locator('#app .card').count(), 20);
                await page.getByRole('button', { name: /^(Заново|Reset)$/ }).click();
                assert.equal(await page.locator('#app .card').count(), 20);
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        });
    }
}
