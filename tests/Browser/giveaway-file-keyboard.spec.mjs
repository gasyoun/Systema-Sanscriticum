import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const path = '/gift/giveaway.html';
const html = await readFile(new URL('../../public' + path, import.meta.url));
const server = createServer((request, response) => {
    if (request.method !== 'GET' || request.url !== path) return response.writeHead(404).end();
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(html);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const url = 'http://127.0.0.1:' + server.address().port + path;

let browser;
try {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
    for (const width of [390, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 800 } });
        await page.route('**/*', route =>
            route.request().method() === 'GET' && route.request().url() === url ? route.continue() : route.abort()
        );
        let fileChoosers = 0;
        page.on('filechooser', () => fileChoosers++);
        assert.equal((await page.goto(url)).status(), 200);
        const fileTab = page.getByRole('button', { name: /Файлом/u });
        const input = page.locator('#file-input');
        assert.equal(await input.isVisible(), false, 'Inactive panel hides the file field');

        await page.keyboard.press('Tab');
        await page.keyboard.press('Tab');
        assert.ok(await fileTab.evaluate(node => document.activeElement === node));
        await page.keyboard.press('Enter');
        await page.locator('#file-drop').waitFor({ state: 'visible' });

        await page.keyboard.press('Tab');
        assert.ok(await input.evaluate(node => document.activeElement === node));
        const outline = await page.locator('#file-drop').evaluate(async node => {
            void getComputedStyle(node).outlineWidth;
            await Promise.allSettled(node.getAnimations().map(animation => animation.finished));
            const style = getComputedStyle(node);
            return [style.outlineStyle, style.outlineWidth];
        });
        assert.deepEqual(outline, ['solid', '2px']);
        assert.equal(await input.evaluate(node => node.files.length), 0);
        assert.equal(fileChoosers, 0);
        await page.close();
        console.log(width + 'px', 'focus reaches native file field with visible outline');
    }
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
