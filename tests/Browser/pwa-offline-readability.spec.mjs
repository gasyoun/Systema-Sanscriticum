import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const staticFiles = new Map([
    ['/sw.js', 'text/javascript'], ['/offline.html', 'text/html'],
    ['/manifest.webmanifest', 'application/manifest+json'],
    ['/favicon.ico', 'image/x-icon'], ['/images/logo.png', 'image/png'],
]);

let online = true;
const server = createServer(async (request, response) => {
    if (request.method !== 'GET') return response.writeHead(405).end();
    if (request.url === '/dvaram') {
        if (!online) return request.socket.destroy();
        return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' })
            .end('<!doctype html><h1>Тестовый кабинет</h1><script>navigator.serviceWorker.register("/sw.js");</script>');
    }
    const contentType = staticFiles.get(request.url);
    if (!contentType) return response.writeHead(404).end();
    const body = await readFile(new URL('../../public' + request.url, import.meta.url));
    response.writeHead(200, { 'Content-Type': contentType }).end(body);
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const origin = 'http://127.0.0.1:' + server.address().port;

function luminance(color) {
    const channels = color.match(/\d+/g).slice(0, 3).map(x => Number(x) / 255);
    return channels.map(x => x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4)
        .reduce((sum, value, i) => sum + value * [0.2126, 0.7152, 0.0722][i], 0);
}

function contrast([text, background]) {
    const l1 = luminance(text);
    const l2 = luminance(background);
    return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

let browser;
try {
    browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
    for (const width of [320, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 800 } });
        const url = origin + '/dvaram';
        await page.goto(url);
        await page.waitForFunction(() => !!navigator.serviceWorker.controller);
        online = false;
        await page.reload();
        await page.getByRole('heading', { name: 'Нет подключения' }).waitFor();
        const main = page.getByRole('main');
        assert.equal(await main.count(), 1);
        const status = main.getByRole('status');
        assert.equal(await status.count(), 1);
        assert.match(await status.textContent(), /сейчас недоступен без сети/);
        assert.equal(await status.getByRole('button').count(), 0);
        const retry = main.getByRole('button', { name: 'Обновить' });
        const hint = page.locator('.hint');
        const buttonRatio = contrast(await retry.evaluate(node => {
            const style = getComputedStyle(node);
            return [style.color, style.backgroundColor];
        }));
        const hintRatio = contrast(await hint.evaluate(node => [
            getComputedStyle(node).color,
            getComputedStyle(node.closest('.card')).backgroundColor,
        ]));
        assert.ok(buttonRatio >= 4.5, 'Retry button contrast: ' + buttonRatio.toFixed(2));
        assert.ok(hintRatio >= 4.5, 'Hint contrast: ' + hintRatio.toFixed(2));
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));

        online = true;
        await page.keyboard.press('Tab');
        assert.equal(await retry.evaluate(node => node === document.activeElement), true);
        await page.keyboard.press('Enter');
        await page.getByRole('heading', { name: 'Тестовый кабинет' }).waitFor();
        console.log(width + 'px', buttonRatio.toFixed(2), hintRatio.toFixed(2));
        await page.close();
    }
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
