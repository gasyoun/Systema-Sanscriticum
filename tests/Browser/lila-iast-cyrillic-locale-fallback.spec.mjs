import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://localhost';
const url = origin + '/lila/match/iast-cyrillic/';
const types = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css' };
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

test('a locale script error keeps the round usable and does not erase the existing EN choice', async () => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    try {
        const page = await context.newPage();
        page.setDefaultTimeout(4000);
        const errors = [];
        let blockLocale = false;
        page.on('pageerror', e => errors.push(e.message));
        await context.route('**/*', async route => {
            const req = new URL(route.request().url());
            if (req.origin !== origin || !req.pathname.startsWith('/lila/')) return route.abort();
            if (blockLocale && req.pathname === '/lila/locale.js') {
                return route.fulfill({ status: 503, body: '' });
            }
            const file = req.pathname.endsWith('/') ? req.pathname + 'index.html' : req.pathname;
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
        assert.equal(await page.locator('#app .card').count(), 20);
        await Promise.all([page.waitForEvent('load'), page.getByRole('button', { name: 'EN', exact: true }).click()]);
        assert.match(await page.locator('#app').innerText(), /Match each Sanskrit word/);
        assert.match(await page.locator('#app').innerText(), /40 words in the set and 10 per round/);

        blockLocale = true;
        await page.reload();
        assert.deepEqual(errors, [], 'An unavailable optional locale script must not crash the exercise');
        assert.equal(await page.getByRole('button', { name: 'EN', exact: true }).count(), 0);
        assert.equal(await page.locator('#app .card').count(), 20);
        assert.match(await page.locator('#app').innerText(), /Соедините санскритское слово/);
        assert.match(await page.locator('#app').innerText(), /В наборе 40 слов, по 10 за раунд/);
        await page.getByRole('button', { name: 'Заново', exact: true }).click();
        assert.equal(await page.locator('#app .card').count(), 20);

        blockLocale = false;
        await page.reload();
        assert.equal(await page.getByRole('button', { name: 'EN', exact: true }).getAttribute('aria-pressed'), 'true');
        assert.match(await page.locator('#app').innerText(), /Match each Sanskrit word/);
        assert.match(await page.locator('#app').innerText(), /40 words in the set and 10 per round/);
        assert.equal(await page.locator('#app .card').count(), 20);
    } finally {
        await context.close();
    }
});
