import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const shell = new Map(await Promise.all(Object.entries({
    '/sw.js': 'text/javascript', '/offline.html': 'text/html; charset=utf-8',
    '/manifest.webmanifest': 'application/manifest+json', '/favicon.ico': 'image/x-icon', '/images/logo.png': 'image/png',
}).map(async ([path, mime]) => [path, [mime, await readFile(new URL('../../public' + path, import.meta.url))]])));
const lessonPath = '/synthetic/deep-reading?lesson=2&mode=guest';
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH, args: [
    '--dns-prefetch-disable', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1',
] });
after(() => browser.close());

for (const width of [320, 1280]) {
    for (const mode of ['script', 'blocked-inline', 'disabled']) {
        for (const hash of ['', '#topic']) {
            test(width + 'px ' + mode + ' ' + (hash || '(no fragment)'), { timeout: 10000 }, async t => {
                let online = false;
                let retries = 0;
                const landing = '<!doctype html><meta charset=utf-8><h1 id="topic">Local reading</h1>';
                const server = createServer((request, response) => {
                    const path = request.url;
                    if (request.method !== 'GET') return response.writeHead(405).end();
                    if (path === '/setup') return response.writeHead(200, { 'Content-Type': 'text/html' }).end(landing);
                    if (path === lessonPath) {
                        if (!online) return request.socket.destroy();
                        retries++;
                        return response.writeHead(200, { 'Content-Type': 'text/html', 'Cache-Control': 'no-store' }).end(landing);
                    }
                    const asset = shell.get(path);
                    if (!asset) return response.writeHead(404).end();
                    const headers = { 'Content-Type': asset[0] };
                    if (path === '/offline.html' && mode === 'blocked-inline') headers['Content-Security-Policy'] = "script-src 'none'";
                    return response.writeHead(200, headers).end(asset[1]);
                });
                server.listen(0, '127.0.0.1');
                await once(server, 'listening');
                t.after(() => new Promise(resolve => server.close(resolve)));
                const origin = 'http://127.0.0.1:' + server.address().port;
                const context = await browser.newContext({ viewport: { width, height: 800 }, serviceWorkers: 'allow' });
                try {
                    const page = await context.newPage();
                    await page.goto(origin + '/setup');
                    await page.evaluate(async () => {
                        await navigator.serviceWorker.register('/sw.js');
                        await navigator.serviceWorker.ready;
                    });
                    await page.waitForFunction(() => !!navigator.serviceWorker.controller);
                    if (mode === 'disabled') {
                        const cdp = await context.newCDPSession(page);
                        await cdp.send('Emulation.setScriptExecutionDisabled', { value: true });
                    }
                    const offline = await page.goto(origin + lessonPath + hash);
                    assert.equal(offline.status(), 200);
                    assert.equal(offline.fromServiceWorker(), true);
                    assert.equal(await page.getByRole('heading', { name: 'Нет подключения' }).count(), 1);
                    assert.equal(page.url(), origin + lessonPath + hash);

                    const withScript = mode === 'script';
                    const retry = page.getByRole(withScript ? 'button' : 'link', { name: 'Обновить' });
                    const inactive = page.getByRole(withScript ? 'link' : 'button', { name: 'Обновить' });
                    assert.equal(await retry.count(), 1);
                    assert.equal(await inactive.count(), 0);
                    await page.keyboard.press('Tab');
                    assert.equal(await retry.evaluate(node => node === document.activeElement), true);
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
                    online = true;
                    await page.keyboard.press(withScript && width === 320 ? 'Space' : 'Enter');
                    await page.getByRole('heading', { name: 'Local reading' }).waitFor();
                    assert.equal(retries, 1);
                    // A plain link cannot reconstruct a fragment without script; keep the exact path and query.
                    assert.equal(page.url(), origin + lessonPath + (withScript ? hash : ''));
                } finally {
                    await context.close();
                }
            });
        }
    }
}
