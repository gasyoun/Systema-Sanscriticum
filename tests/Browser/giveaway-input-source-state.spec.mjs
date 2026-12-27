import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const html = await readFile(new URL('../../public/gift/giveaway.html', import.meta.url), 'utf8');
const url = 'http://fixture.invalid/gift/giveaway.html';
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
after(() => browser.close());

for (const width of [390, 1280]) {
    test(width + 'px: the active input-source button announces its pressed state', async t => {
        const page = await browser.newPage({ viewport: { width, height: 800 }, serviceWorkers: 'block' });
        t.after(() => page.close());
        await page.route('**/*', route => route.request().method() === 'GET' && route.request().url() === url
            ? route.fulfill({ contentType: 'text/html; charset=utf-8', body: html })
            : route.abort());
        let fileChoosers = 0;
        page.on('filechooser', () => fileChoosers++);
        assert.equal((await page.goto(url)).status(), 200);

        const text = page.getByRole('button', { name: /Текстом/u });
        const file = page.getByRole('button', { name: /Файлом/u });
        const checkSource = async active => {
            assert.equal(await page.getByRole('button', { name: /Текстом/u, pressed: active === 'text' }).count(), 1);
            assert.equal(await page.getByRole('button', { name: /Файлом/u, pressed: active === 'file' }).count(), 1);
            assert.equal(await page.locator('#tab-text').isVisible(), active === 'text');
            assert.equal(await page.locator('#tab-file').isVisible(), active === 'file');
        };

        await checkSource('text');
        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        assert.equal(await file.evaluate(e => e === document.activeElement), true);
        await page.keyboard.press('Enter');
        await checkSource('file');
        await page.keyboard.press('Enter');
        await checkSource('file');
        await page.keyboard.press('Shift+Tab');
        assert.equal(await text.evaluate(e => e === document.activeElement), true);
        await page.keyboard.press('Space');
        await checkSource('text');
        await file.click();
        await checkSource('file');
        await text.click();
        await checkSource('text');
        assert.equal(fileChoosers, 0);
        assert.equal(await page.locator('#file-input').evaluate(node => node.files.length), 0);
        assert.equal(await page.locator('#text-input').inputValue(), '');
    });
}
