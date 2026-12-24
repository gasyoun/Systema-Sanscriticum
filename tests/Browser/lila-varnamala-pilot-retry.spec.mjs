import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://lila.test';
const path = '/lila/varnamala/pilot/';
const url = origin + path;
const publicRoot = new URL('../../public/', import.meta.url);
const assets = new Map([
    [path, [path.slice(1) + 'index.html', 'text/html']],
    ['/lila/varnamala/engine.js', ['lila/varnamala/engine.js', 'text/javascript']],
    ['/lila/varnamala/engine.css', ['lila/varnamala/engine.css', 'text/css']],
    ['/lila/varnamala/data.js', ['lila/varnamala/data.js', 'text/javascript']],
    ['/lila/locale.js', ['lila/locale.js', 'text/javascript']],
]);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

for (const language of ['ru', 'en', 'no-locale']) {
    for (const failure of ['engine', 'data', 'empty']) {
        test(language + ' ' + failure, async () => {
            const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
            try {
                await context.addInitScript(value => localStorage.setItem('sgx_locale_v1', value), language === 'en' ? 'en' : 'ru');
                let fail = false;
                const errors = [];
                const page = await context.newPage();
                page.setDefaultTimeout(2500);
                page.on('pageerror', e => errors.push(e.message));
                await context.route('**/*', async route => {
                    const { origin: source, pathname } = new URL(route.request().url());
                    const asset = assets.get(pathname);
                    // The optional Rive runtime and bridge are not required for this fallback.
                    if (source !== origin || route.request().method() !== 'GET' || !asset) return route.abort();
                    if (language === 'no-locale' && pathname === '/lila/locale.js') return route.abort();
                    if (fail && failure === 'engine' && pathname === '/lila/varnamala/engine.js') return route.fulfill({ status: 503, body: '' });
                    if (fail && failure === 'data' && pathname === '/lila/varnamala/data.js') return route.fulfill({ status: 503, body: '' });
                    if (fail && failure === 'empty' && pathname === '/lila/varnamala/data.js') return route.fulfill({ body: 'window.VARNAMALA_PILOT = {aksaras: []};', contentType: asset[1] });
                    return route.fulfill({ contentType: asset[1] + '; charset=utf-8', body: await readFile(new URL(asset[0], publicRoot)) });
                });
                await page.goto(url);
                const heading = language === 'en' ? 'Living akṣaras' : 'Живые акшары';
                assert.equal(await page.locator('h1').innerText(), heading);
                const buttons = page.locator('.vm-strip button');
                assert.equal(await buttons.count(), 10);
                fail = true;
                await page.reload();
                assert.deepEqual(errors, [], 'An unavailable asset must not crash the page');
                assert.equal(await page.locator('h1').innerText(), heading);
                const status = page.locator('#vm-load-status');
                assert.match(await status.innerText(), language === 'en' ? /Could not load the exercise/ : /Не удалось загрузить задание/);
                assert.equal(await status.getAttribute('lang'), language === 'en' ? 'en' : 'ru');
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
                assert.equal(await buttons.count(), 10);
                await buttons.nth(1).click();
                assert.equal(await buttons.nth(1).getAttribute('aria-current'), 'true');
                assert.deepEqual(errors, []);
            } finally {
                await context.close();
            }
        });
    }
}
