import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const exercise = '/lila/match/kochergina-l1/';
const files = new Map([
    [exercise, [exercise + 'index.html', 'text/html']],
    ['/lila/match/engine.css', ['/lila/match/engine.css', 'text/css']],
    ['/lila/match/engine.js', ['/lila/match/engine.js', 'text/javascript']],
    ['/lila/gate.js', ['/lila/gate.js', 'text/javascript']],
    ['/lila/locale.js', ['/lila/locale.js', 'text/javascript']],
]);
const server = createServer(async (req, res) => {
    const file = files.get(req.url);
    if (!file || req.method !== 'GET') return res.writeHead(404).end();
    const body = await readFile(new URL('../../public' + file[0], import.meta.url));
    res.writeHead(200, { 'Content-Type': file[1] + '; charset=utf-8' }).end(body);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const origin = 'http://127.0.0.1:' + server.address().port;

let browser;
try {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
    for (const width of [320, 390, 1280]) {
        const page = await browser.newPage({ viewport: { width, height: 800 }, locale: 'ru-RU' });
        await page.route('**/*', route => {
            const req = route.request();
            return req.method() === 'GET' && req.url().startsWith(origin + '/') && files.has(new URL(req.url()).pathname)
                ? route.continue()
                : route.abort();
        });
        assert.equal((await page.goto(origin + exercise)).status(), 200);
        const word = page.locator('#app .side-r .card .word').filter({ hasText: 'пространство,' });
        await word.waitFor({ timeout: 5000 });
        const metric = await word.evaluate(el => {
            const box = el.getBoundingClientRect();
            const card = el.closest('.card').getBoundingClientRect();
            const range = document.createRange();
            range.selectNodeContents(el);
            const runs = [...range.getClientRects()].filter(r => r.width > 0);
            const overflow = b => Math.max(0, ...runs.map(r => Math.max(b.left - r.left, r.right - b.right)));
            return { text: el.textContent, cardOverflow: overflow(card), wordOverflow: overflow(box), wrap: getComputedStyle(el).overflowWrap };
        });
        assert.equal(metric.text, 'воздушное пространство, небо');
        assert.equal(await page.locator('#app .side-r .card').count(), 20);
        assert.ok(metric.wordOverflow <= 1, JSON.stringify({ width, ...metric }));
        assert.equal(metric.wrap, width < 621 ? 'anywhere' : 'normal');
        console.log(width + 'px', JSON.stringify(metric));
        await page.close();
    }
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
