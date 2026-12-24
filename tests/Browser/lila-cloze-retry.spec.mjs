import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://lila.test';
const publicRoot = new URL('../../public/', import.meta.url);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

for (const [level, count, colorScheme] of [
    ['verb-fill', 11, 'light'], ['verb-fill', 11, 'dark'],
    ['demonstrative-pronouns', 12, 'light'], ['demonstrative-pronouns', 12, 'dark'],
    ['interrogative-accusative', 16, 'light'], ['interrogative-accusative', 16, 'dark'],
]) {
    test(level + ' ' + colorScheme + ' recovers from missing engine', async () => {
        const path = '/lila/cloze/' + level + '/';
        const url = origin + path;
        const assets = new Map([
            [path, [path.slice(1) + 'index.html', 'text/html']],
            ['/lila/cloze/engine.js', ['lila/cloze/engine.js', 'text/javascript']],
            ['/lila/cloze/engine.css', ['lila/cloze/engine.css', 'text/css']],
        ]);
        const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block', colorScheme });
        try {
            let fail = false;
            const errors = [];
            const page = await context.newPage();
            page.on('pageerror', e => errors.push(e.message));
            await context.route('**/*', async route => {
                const { origin: source, pathname } = new URL(route.request().url());
                const asset = assets.get(pathname);
                if (source !== origin || route.request().method() !== 'GET' || !asset) return route.abort();
                if (fail && pathname === '/lila/cloze/engine.js') return route.fulfill({ status: 503, body: '' });
                return route.fulfill({ contentType: asset[1] + '; charset=utf-8', body: await readFile(new URL(asset[0], publicRoot)) });
            });
            await page.goto(url);
            const heading = await page.locator('h1').innerText();
            assert.equal(await page.getByRole('combobox').count(), count);
            fail = true;
            await page.reload();
            assert.deepEqual(errors, [], 'An unavailable engine must not crash the page');
            const status = page.getByRole('status');
            assert.match(await status.innerText(), /Не удалось загрузить задание/);
            assert.equal(await status.evaluate(el => getComputedStyle(el).color), colorScheme === 'dark' ? 'rgb(179, 164, 136)' : 'rgb(107, 93, 71)');
            const retry = page.getByRole('button', { name: 'Повторить загрузку' });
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
            assert.equal(await page.getByRole('combobox').count(), count);
            await page.getByRole('button', { name: 'Заново', exact: true }).click();
            assert.equal(await page.getByRole('combobox').count(), count);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}
