// node tests/Browser/sanskrit-for-adults-contents.spec.mjs
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const path = '/articles/sanskrit-for-adults.html';
const article = await readFile(new URL('../../public' + path, import.meta.url));
const links = [
    ['#s1', '1Тренажёр для мозга'],
    ['#s2', '2Работа с подсознанием'],
    ['#s3', '3Машина времени'],
    ['#s4', '4Путь к себе'],
    ['#s5', '?Частые вопросы'],
];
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
const url = 'http://127.0.0.1:' + server.address().port + path;

let browser;
try {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
    for (const width of [320, 390, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 844 } });
        await page.route('**/*', route =>
            route.request().url() === url ? route.continue() : route.abort()
        );
        const before = requests;
        assert.equal((await page.goto(url)).status(), 200);
        const toc = page.locator('.toc-card');
        const stats = page.locator('.article-sidebar .stat-card');
        const aside = page.locator('.article-sidebar');
        const mobile = width !== 1280;
        assert.equal(await toc.isVisible(), true, width + 'px: contents visible');
        assert.equal(await stats.isVisible(), !mobile, width + 'px: community card visibility');
        assert.equal(await page.getByRole('navigation', { name: 'Содержание' }).count(), 1);
        assert.deepEqual(await page.locator('.toc-list a').evaluateAll(nodes =>
            nodes.map(node => [node.getAttribute('href'), node.textContent.trim()])), links);
        for (const [href] of links) assert.equal(await page.locator(href).count(), 1);

        const tocBox = await toc.boundingBox();
        const bodyBox = await page.locator('.article-body').boundingBox();
        if (mobile) {
            assert.ok(tocBox.y + tocBox.height <= bodyBox.y);
            assert.ok(tocBox.x >= 0 && tocBox.x + tocBox.width <= width);
            await page.locator('.header-cta').focus();
            for (const [href] of links.slice(0, 3)) {
                await page.keyboard.press('Tab');
                assert.equal(await page.locator(':focus').getAttribute('href'), href);
            }
            await page.keyboard.press('Enter');
            await page.waitForURL(url + '#s3');
            await page.waitForFunction(() => {
                const top = document.querySelector('#s3 h2').getBoundingClientRect().top;
                const header = document.querySelector('.site-header').getBoundingClientRect();
                return top >= header.bottom && top < window.innerHeight;
            });
        } else {
            const asideBox = await aside.boundingBox();
            const statBox = await stats.boundingBox();
            assert.equal(asideBox.width, 280);
            assert.ok(asideBox.x >= bodyBox.x + bodyBox.width);
            assert.ok(statBox.y + statBox.height <= tocBox.y);
            assert.equal(await aside.evaluate(node => getComputedStyle(node).position), 'sticky');
        }
        assert.equal(requests, before + 1);
        await page.close();
        console.log('OK:', width + 'px');
    }
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
