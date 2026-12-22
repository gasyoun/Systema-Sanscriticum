import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const origin = 'http://lila.test';
const path = '/lila/match/ru-sa-pairs-short/';
const root = new URL('../../public/', import.meta.url);
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
after(() => browser.close());

test('pair selection, connection, check, unlink and reset expose the same state as the board', async () => {
    const assets = new Map([
        [path, [path.slice(1) + 'index.html', 'text/html']],
        ['/lila/match/engine.js', ['lila/match/engine.js', 'text/javascript']],
        ['/lila/match/engine.css', ['lila/match/engine.css', 'text/css']],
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
        const card = text => page.locator('.card').filter({ has: page.getByText(text, { exact: true }) });
        const left = card('Этот слон видит кувшин.');
        const right = card('अयं गजः पात्रं पश्यति ।');
        const wrongLeft = card('Ты пишешь, я читаю.');
        const wrongRight = card('तौ अश्वौ फलानि खादतः');
        assert.equal(await page.locator('.card[aria-pressed="false"]').count(), 12);
        await left.focus();
        await page.keyboard.press('Enter');
        assert.equal(await left.getAttribute('aria-pressed'), 'true');
        await right.focus();
        await page.keyboard.press('Space');
        assert.equal(await left.getAttribute('aria-pressed'), 'false');
        assert.equal(await right.getAttribute('aria-pressed'), 'false');
        for (const c of [left, right]) {
            assert.match(await c.getAttribute('aria-label'), / — связь 1$/);
            assert.equal(await c.locator('.badge').textContent(), '1');
        }
        await wrongLeft.click();
        await wrongRight.click();
        await page.getByRole('button', { name: 'Проверить', exact: true }).click();
        assert.equal(await page.locator('.score').textContent(), 'Верно 1 / 6');
        for (const c of [left, right]) {
            assert.match(await c.getAttribute('aria-label'), / — связь 1 — верно$/);
            assert.equal(await c.locator('.mark').textContent(), '✓');
        }
        for (const c of [wrongLeft, wrongRight]) {
            assert.match(await c.getAttribute('aria-label'), / — связь 2 — неверно$/);
            assert.equal(await c.locator('.mark').textContent(), '✕');
        }
        await left.focus();
        await page.keyboard.press('Enter');
        assert.equal(await left.getAttribute('aria-label'), 'Этот слон видит кувшин.');
        assert.equal(await right.getAttribute('aria-label'), 'अयं गजः पात्रं पश्यति ।');
        assert.match(await wrongLeft.getAttribute('aria-label'), / — связь 2$/);
        assert.equal(await wrongLeft.locator('.mark').textContent(), '');
        assert.equal(await page.locator('.score').textContent(), 'Соединено 1 / 6');
        await page.getByRole('button', { name: 'Заново', exact: true }).click();
        assert.equal(await page.locator('.card[aria-pressed="false"]').count(), 12);
        assert.equal(await page.locator('.card[aria-label*=" — связь "]').count(), 0);
        assert.equal(await page.locator('.score').textContent(), 'Соединено 0 / 6');
    } finally {
        await page.close();
    }
});
