import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://localhost';
const types = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css' };
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

for (const [drill, level, language, expectedCards] of [
    ['ligatures', 'top-10', 'ru', 20], ['ligatures', 'top-10', 'en', 20], ['ligatures', 'top-200', 'ru', 20],
    ['roots', 'top-25', 'ru', 50], ['roots', 'top-50', 'ru', 20], ['roots', 'top-100', 'ru', 20],
]) {
    const dataAsset = '/lila/' + drill + '/data.js';
    const cases = [[dataAsset, '503'], ['/lila/match/engine.js', '503']];
    if (drill === 'roots') cases.push([dataAsset, 'empty']);
    for (const [asset, failure] of cases) {
        test([drill, level, language, asset, failure].join(' '), async () => {
            const url = origin + '/lila/' + drill + '/' + level + '/';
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
                    if (route.request().method() !== 'GET') return route.abort();
                    if (request.pathname === asset && fail) {
                        if (failure === 'empty') {
                            return route.fulfill({ body: 'window.ROOT_BANDS = {top25: [], top50: [], top100: []};', contentType: types.js });
                        }
                        return route.fulfill({ status: 503, body: '' });
                    }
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
                assert.equal(await page.locator('#app .card').count(), expectedCards);
                const heading = await page.locator('h1').innerText();
                if (drill === 'roots' && level === 'top-25') {
                    assert.equal(await page.evaluate(() => window.SGX_SEEN_ITEMS.length), 25);
                }
                fail = true;
                await page.reload();
                assert.deepEqual(errors, [], 'An unavailable exercise asset must not crash the page');
                if (drill === 'roots') assert.equal(await page.evaluate(() => window.SGX_SEEN_ITEMS), undefined);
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
                assert.equal(await page.locator('#app .card').count(), expectedCards);
                await page.getByRole('button', { name: /^(Заново|Reset)$/ }).click();
                assert.equal(await page.locator('#app .card').count(), expectedCards);
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        });
    }
}
