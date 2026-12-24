import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://lila.test';
const root = new URL('../../public/', import.meta.url);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

for (const slug of ['genders', 'verb-person-number']) {
    test(slug + ': return selected card to tray with keyboard', async () => {
        const path = '/lila/sort/' + slug + '/';
        const assets = new Map([
            [path, [path.slice(1) + 'index.html', 'text/html']],
            ['/lila/sort/engine.js', ['lila/sort/engine.js', 'text/javascript']],
            ['/lila/sort/engine.css', ['lila/sort/engine.css', 'text/css']],
        ]);
        const page = await browser.newPage({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
        try {
            await page.route('**/*', async route => {
                const { origin: source, pathname } = new URL(route.request().url());
                const asset = assets.get(pathname);
                if (source !== origin || route.request().method() !== 'GET' || !asset) return route.abort();
                return route.fulfill({ contentType: asset[1] + '; charset=utf-8', body: await readFile(new URL(asset[0], root)) });
            });
            await page.goto(origin + path);
            const cards = page.locator('.tray .card');
            const total = await cards.count();
            assert.ok(total > 1);
            const card = cards.first();
            const id = await card.getAttribute('data-qid');
            await card.focus();
            await page.keyboard.press('Enter');
            await page.keyboard.press('Enter');
            const placed = page.locator('.bucket .card');
            assert.equal(await placed.count(), 1);
            assert.equal(await placed.getAttribute('data-qid'), id);
            await placed.focus();
            await page.keyboard.press('Enter');
            const target = page.getByRole('button', { name: 'Карточки · вернуть выбранную', exact: true });
            assert.equal(await target.count(), 1);
            for (let n = 0; n < 20; n++) {
                await page.keyboard.press('Tab');
                if (await target.evaluate(el => el === document.activeElement)) break;
            }
            assert.equal(await target.evaluate(el => el === document.activeElement), true);
            await page.keyboard.press('Escape');
            assert.equal(await placed.evaluate(el => el === document.activeElement), true);
            assert.equal(await page.locator('.card.selected').count(), 0);
            await page.keyboard.press('Enter');
            for (let n = 0; n < 20; n++) {
                await page.keyboard.press('Tab');
                if (await target.evaluate(el => el === document.activeElement)) break;
            }
            assert.equal(await target.evaluate(el => el === document.activeElement), true);
            await page.keyboard.press('Space');
            assert.equal(await placed.count(), 0);
            assert.equal(await cards.count(), total);
            assert.match(await page.getByRole('status').textContent(), new RegExp('возвращена в список.+Размещено 0 / ' + total));
            assert.equal(await cards.first().evaluate(el => el === document.activeElement), true);
            // Mouse still places and returns the selected card without restarting.
            await cards.first().click();
            await page.locator('.bucket .group-target').first().click();
            await placed.click();
            await target.click();
            assert.equal(await cards.count(), total);
        } finally {
            await page.close();
        }
    });
}
