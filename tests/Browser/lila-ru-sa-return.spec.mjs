import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const catalogue = '/lila/match/';
const exercise = catalogue + 'ru-sa-sentences/';
const pages = new Map(await Promise.all([catalogue, exercise].map(async url => [
    url, await readFile(new URL('../../public' + url + 'index.html', import.meta.url)),
])));
const server = createServer((request, response) => {
    const page = pages.get(request.url);
    if (!page || request.method !== 'GET') return response.writeHead(404).end();
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(page);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const origin = 'http://127.0.0.1:' + server.address().port;

let browser;
try {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
    for (const [width, colorScheme] of [[390, 'dark'], [1280, 'light']]) {
        const page = await browser.newPage({ viewport: { width, height: 800 }, colorScheme, javaScriptEnabled: false });
        await page.route('**/*', route =>
            pages.has(new URL(route.request().url()).pathname) && route.request().url().startsWith(origin + '/')
                ? route.continue()
                : route.abort()
        );
        assert.equal((await page.goto(origin + exercise)).status(), 200);
        const back = page.getByRole('link', { name: 'Упражнения на пары', exact: true });
        assert.equal(await back.count(), 1);
        assert.equal(await back.getAttribute('href'), '../');
        const box = await back.boundingBox();
        assert.ok(box.x >= 0 && box.x + box.width <= width);
        await page.keyboard.press('Tab');
        assert.equal(await back.evaluate(a => document.activeElement === a), true);
        assert.notEqual(await back.evaluate(a => getComputedStyle(a).outlineStyle), 'none');
        const [result] = await Promise.all([
            page.waitForResponse(response => response.url() === origin + catalogue && response.request().isNavigationRequest()),
            page.keyboard.press('Enter'),
        ]);
        assert.equal(result.status(), 200);
        const card = page.locator('a[href="ru-sa-sentences/"]');
        await card.focus();
        const [returnResult] = await Promise.all([
            page.waitForResponse(response => response.url() === origin + exercise && response.request().isNavigationRequest()),
            page.keyboard.press('Enter'),
        ]);
        assert.equal(returnResult.status(), 200);
        await page.getByRole('heading', { name: 'Перевод с русского' }).waitFor();
        await page.close();
        console.log(width + 'px', colorScheme, 'native keyboard round trip');
    }
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
