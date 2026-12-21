import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const path = '/docs/lila-games-manual.html';
const html = await readFile(new URL('../../docs/lila-games-manual.html', import.meta.url));
let requests = 0;
const server = createServer((request, response) => {
    if (request.method !== 'GET' || request.url !== path) {
        response.writeHead(404).end();
        return;
    }
    requests++;
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(html);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const url = 'http://127.0.0.1:' + server.address().port + path;

let browser;
try {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
    for (const width of [390, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 850 }, javaScriptEnabled: false });
        await page.route('**/*', route =>
            route.request().url() === url ? route.continue() : route.abort()
        );
        const before = requests;
        assert.equal((await page.goto(url)).status(), 200);
        const toc = page.locator('.toc');
        const entries = toc.getByRole('link');
        assert.equal(await entries.count(), 8);

        const hrefs = await entries.evaluateAll(nodes => nodes.map(node => node.getAttribute('href')));
        assert.equal(new Set(hrefs).size, 8);
        for (const [i, href] of hrefs.entries()) {
            assert.match(href, /^#[a-z][a-z-]+$/);
            const target = page.locator(href);
            assert.equal(await target.count(), 1);
            assert.match(await target.textContent(), new RegExp('^' + (i + 1) + '\\. '));
        }

        await page.keyboard.press('Tab');
        assert.equal(await page.locator(':focus').getAttribute('href'), hrefs[0]);
        await page.keyboard.press('Enter');
        await page.waitForURL(url + hrefs[0]);

        await page.goto(url);
        for (const href of hrefs) {
            await page.keyboard.press('Tab');
            assert.equal(await page.locator(':focus').getAttribute('href'), href);
        }
        await page.keyboard.press('Enter');
        await page.waitForURL(url + hrefs[7]);
        assert.equal(requests, before + 2);

        await page.emulateMedia({ media: 'print' });
        assert.equal(await entries.first().evaluate(node => getComputedStyle(node).textDecorationLine), 'none');
        assert.equal(await toc.evaluate(node => getComputedStyle(node).breakAfter), 'page');
        await page.close();
        console.log('OK: native links, no JS, print', width + 'px');
    }
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
