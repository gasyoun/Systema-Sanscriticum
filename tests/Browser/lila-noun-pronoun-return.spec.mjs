import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';

const catalogue = '/lila/sort/';
const exercise = catalogue + 'noun-pronoun/';
const files = new Map([
    [catalogue, [catalogue + 'index.html', 'text/html']],
    [exercise, [exercise + 'index.html', 'text/html']],
    [catalogue + 'engine.css', [catalogue + 'engine.css', 'text/css']],
    [catalogue + 'engine.js', [catalogue + 'engine.js', 'text/javascript']],
    ['/lila/locale.js', ['/lila/locale.js', 'text/javascript']],
]);

let browser;
let server;
let origin;
before(async () => {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
    server = createServer(async (req, res) => {
        const file = files.get(new URL(req.url, 'http://localhost').pathname);
        if (!file || req.method !== 'GET') return res.writeHead(404).end();
        try {
            const body = await readFile(new URL('../../public' + file[0], import.meta.url));
            res.writeHead(200, {
                'Content-Type': file[1] + '; charset=utf-8',
                'Content-Security-Policy': "default-src 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'",
            }).end(body);
        } catch {
            res.writeHead(404).end();
        }
    });
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    origin = 'http://127.0.0.1:' + server.address().port;
});
after(async () => {
    await browser?.close();
    if (server) await new Promise(resolve => server.close(resolve));
});

for (const mobile of [false, true]) {
    const viewport = mobile ? { width: 390, height: 844 } : { width: 1280, height: 800 };
    test('direct exercise has native return navigation on ' + (mobile ? 'mobile' : 'desktop'), async () => {
        const context = await browser.newContext({ viewport, isMobile: mobile, hasTouch: mobile });
        try {
            const page = await context.newPage();
            page.setDefaultTimeout(4000);
            const activate = locator => mobile ? locator.tap() : locator.click();
            assert.equal((await page.goto(origin + exercise)).status(), 200);
            const back = page.getByRole('link', { name: 'Все упражнения-сортировки', exact: true });
            assert.equal(await back.getAttribute('href'), '../');
            const bounds = await back.boundingBox();
            assert.ok(bounds && bounds.x >= 0 && bounds.x + bounds.width <= viewport.width && bounds.height >= 44);
            if (!mobile) {
                await page.keyboard.press('Tab');
                assert.ok(await back.evaluate(link => link === document.activeElement));
            }

            const first = page.locator('#app .tray .card').first();
            const group = Number(await first.getAttribute('data-gi'));
            await activate(first);
            await activate(page.locator('#app .bucket').nth(group).locator('h2'));
            assert.equal(await page.locator('#app .score').textContent(), 'Размещено 1 / 12');

            const [catalogueResponse] = await Promise.all([
                page.waitForResponse(response => response.url() === origin + catalogue && response.request().isNavigationRequest()),
                mobile ? back.tap() : back.press('Enter'),
            ]);
            assert.equal(catalogueResponse.status(), 200);
            await page.waitForURL(origin + catalogue);
            const card = page.locator('a[href="noun-pronoun/"]');
            await Promise.all([page.waitForURL(origin + exercise), activate(card)]);
            assert.equal(await page.locator('#app .tray .card').count(), 12);
        } finally {
            await context.close();
        }
    });
}
