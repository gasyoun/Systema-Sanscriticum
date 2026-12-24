import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://lila.test';
const root = new URL('../../public/', import.meta.url);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

for (const [slug, count] of [['masc-i-nominative', 9], ['verb-conjugation-grid', 20]]) {
    for (const colorScheme of ['light', 'dark']) {
        test(slug + ' keyboard placement (' + colorScheme + ')', async () => {
            const path = '/lila/table/' + slug + '/';
            const assets = new Map([
                [path, [path.slice(1) + 'index.html', 'text/html']],
                ['/lila/table/engine.js', ['lila/table/engine.js', 'text/javascript']],
                ['/lila/table/engine.css', ['lila/table/engine.css', 'text/css']],
            ]);
            const page = await browser.newPage({ viewport: { width: 390, height: 844 }, colorScheme, serviceWorkers: 'block' });
            try {
                await page.route('**/*', async route => {
                    const { origin: source, pathname } = new URL(route.request().url());
                    const asset = assets.get(pathname);
                    if (source !== origin || route.request().method() !== 'GET' || !asset) return route.abort();
                    return route.fulfill({ contentType: asset[1] + '; charset=utf-8', body: await readFile(new URL(asset[0], root)) });
                });
                await page.goto(origin + path);
                const cards = page.locator('.pool .card');
                const slots = page.locator('td.fillable');
                assert.equal(await slots.count(), count);
                assert.equal(await page.locator('td.fixed[tabindex]').count(), 0);
                assert.equal(await page.locator('td.fillable[tabindex="0"]').count(), count);
                const first = cards.first();
                const id = await first.getAttribute('data-id');
                // Reach both the card and the destination using only sequential focus.
                for (let n = 0; n < count + 6; n++) {
                    await page.keyboard.press('Tab');
                    if (await first.evaluate(el => document.activeElement === el)) break;
                }
                assert.equal(await first.evaluate(el => document.activeElement === el), true);
                await page.keyboard.press('Enter');
                assert.equal(await first.evaluate(el => el.classList.contains('selected')), true);
                for (let n = 0; n < count + 3; n++) {
                    await page.keyboard.press('Tab');
                    if (await slots.first().evaluate(el => document.activeElement === el)) break;
                }
                assert.equal(await slots.first().evaluate(el => document.activeElement === el), true);
                assert.equal(await slots.first().evaluate(el => getComputedStyle(el).outlineStyle), 'solid');
                await page.keyboard.press('Space');
                const placed = slots.first().locator('.card');
                assert.equal(await placed.getAttribute('data-id'), id);
                assert.equal(await cards.count(), count - 1);
                // The nested button selects the placed card, without activating its cell.
                await page.keyboard.press('Tab');
                assert.equal(await placed.evaluate(el => document.activeElement === el), true);
                await page.keyboard.press('Enter');
                assert.equal(await placed.evaluate(el => el.classList.contains('selected')), true);
                await page.keyboard.press('Tab');
                assert.equal(await slots.nth(1).evaluate(el => document.activeElement === el), true);
                await page.keyboard.press('Enter');
                assert.equal(await slots.first().locator('.card').count(), 0);
                assert.equal(await slots.nth(1).locator('.card').getAttribute('data-id'), id);
                // Mouse placement still uses the same handler.
                await cards.first().click();
                await slots.first().click();
                assert.equal(await slots.first().locator('.card').count(), 1);
                assert.equal(await cards.count(), count - 2);
            } finally {
                await page.close();
            }
        });
    }
}
