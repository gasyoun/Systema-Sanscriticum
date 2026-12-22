import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const url = 'http://lila.test/lila/sort/genders/';
const publicRoot = new URL('../../public/', import.meta.url);
const assets = new Map([
    ['/lila/sort/genders/', ['lila/sort/genders/index.html', 'text/html']],
    ['/lila/sort/engine.js', ['lila/sort/engine.js', 'text/javascript']],
    ['/lila/sort/engine.css', ['lila/sort/engine.css', 'text/css']],
]);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

try {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    await context.route('**/*', async route => {
        const { origin, pathname } = new URL(route.request().url());
        const asset = assets.get(pathname);
        if (origin !== 'http://lila.test' || !asset) {
            await route.abort();
            return;
        }
        await route.fulfill({ contentType: asset[1] + '; charset=utf-8', body: await readFile(new URL(asset[0], publicRoot)) });
    });
    const page = await context.newPage();
    await page.goto(url);
    const targets = page.locator('.group-target');
    const card = page.locator('.tray .card').first();
    const status = page.getByRole('status');
    const active = () => page.locator(':focus');
    const check = () => page.getByRole('button', { name: 'Проверить', exact: true });

    assert.equal(await page.locator('.tray .card').count(), 18);
    await card.focus();
    await page.keyboard.press('Enter');
    assert.equal(await active().getAttribute('class'), 'group-target');
    await page.keyboard.press('Escape');
    assert.equal(await active().getAttribute('role'), 'button');
    assert.equal(await page.locator('.card.selected').count(), 0);

    await page.keyboard.press('Space');
    await page.keyboard.press('Tab');
    assert.equal(await active().getAttribute('aria-label'), await targets.nth(1).getAttribute('aria-label'));
    await page.keyboard.press('Space');
    assert.equal(await page.locator('.bucket').nth(1).locator('.card').count(), 1);
    assert.match(await status.textContent(), /Женский род.+Размещено 1 \/ 18/);
    assert.equal(await active().getAttribute('draggable'), 'true');

    for (let i = 1; i < 18; i++) {
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
    }

    assert.match(await status.textContent(), /Размещено 18 \/ 18/);
    assert.equal(await check().evaluate(el => el === document.activeElement), true);
    await page.getByRole('button', { name: 'Заново', exact: true }).click();
    assert.equal(await status.textContent(), '');
    await page.locator('.tray .card').first().click();
    await targets.first().click();
    await page.locator('.tray .card').first().dragTo(page.locator('.bucket .drop').nth(1));
    assert.equal(await page.locator('.bucket .card').count(), 2);

    console.log('Keyboard placement, focus, reset, click and drag/drop passed.');
} finally {
    await browser.close();
}
