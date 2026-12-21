// node tests/Browser/why-sanskrit-contents.spec.mjs
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const path = '/articles/why-sanskrit.html';
const article = await readFile(new URL('../../public' + path, import.meta.url));
let requests = 0;
const server = createServer((request, response) => {
    if (request.method !== 'GET' || request.url !== path) {
        response.writeHead(404).end();
        return;
    }
    requests++;
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(article);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const origin = 'http://127.0.0.1:' + server.address().port;
const hrefs = ['#s1', '#s2', '#s3', '#s4', '#s5'];

let browser;
try {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined });
    for (const width of [390, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 844 } });
        await page.route('**/*', route =>
            route.request().url() === origin + path ? route.continue() : route.abort()
        );
        const before = requests;
        const response = await page.goto(origin + path);
        assert.equal(response.status(), 200);

        const sidebar = page.locator('.article-sidebar');
        assert.equal(await sidebar.isVisible(), true, width + 'px: contents must be visible');
        assert.equal(await page.getByRole('navigation', { name: 'Содержание' }).count(), 1);
        assert.deepEqual(await page.locator('.toc-list a').evaluateAll(nodes =>
            nodes.map(node => node.getAttribute('href'))), hrefs);
        for (const href of hrefs) assert.equal(await page.locator(href).count(), 1);

        const toc = await sidebar.boundingBox();
        const body = await page.locator('.article-body').boundingBox();
        if (width === 390) {
            assert.ok(toc.y + toc.height <= body.y);
            assert.ok(toc.x >= 0 && toc.x + toc.width <= width);
            await page.locator('.header-cta').focus();
            for (const href of hrefs.slice(0, 3)) {
                await page.keyboard.press('Tab');
                assert.equal(await page.locator(':focus').getAttribute('href'), href);
            }
            await page.keyboard.press('Enter');
            await page.waitForURL(origin + path + '#s3', { timeout: 5000 });
            await page.waitForFunction(() => {
                const top = document.querySelector('#s3 h2').getBoundingClientRect().top;
                const header = document.querySelector('.site-header').getBoundingClientRect();
                return top >= header.bottom && top < window.innerHeight;
            }, null, { timeout: 5000 });
        } else {
            assert.equal(toc.width, 280);
            assert.ok(toc.x >= body.x + body.width);
            assert.equal(await sidebar.evaluate(node => getComputedStyle(node).position), 'sticky');
        }
        assert.equal(requests, before + 1);
        await page.close();
    }
    console.log('OK: one reachable contents list at 390px, native #s3 jump and unchanged 1280px sidebar');
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
