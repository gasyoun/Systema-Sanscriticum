// Run with Composer/npm dependencies and Chromium:
// node --test tests/Browser/promo-video-switch-accessibility.spec.mjs
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const root = new URL('../../', import.meta.url);
const fixture = String.raw`
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo view('promo.blocks.video_block', ['data' => [
    'title' => 'Демонстрационное занятие',
    'youtube_url' => '/frame/youtube',
    'rutube_url' => '/frame/rutube',
]])->render();
`;

test('the public video switch announces the current player after a keyboard selection', async () => {
    const fragment = execFileSync(process.env.PHP_BIN || 'php', ['-r', fixture], {
        cwd: fileURLToPath(root),
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', CACHE_STORE: 'array' },
    });
    const alpine = await readFile(new URL('node_modules/alpinejs/dist/cdn.min.js', root));
    const pageHtml = '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Проверка</title>'
        + '<link rel="icon" href="data:,">'
        + '<script src="/alpine.js" defer></script><body>' + fragment + '</body></html>';
    const server = createServer((req, res) => {
        if (req.method !== 'GET') return res.writeHead(405).end();
        if (req.url === '/video') return res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end(pageHtml);
        if (req.url === '/alpine.js') return res.writeHead(200, { 'content-type': 'text/javascript' }).end(alpine);
        if (['/frame/youtube', '/frame/rutube'].includes(req.url)) {
            return res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }).end('<!doctype html>Синтетический iframe');
        }
        return res.writeHead(404).end();
    });
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');

    let browser;
    try {
        browser = await chromium.launch({ executablePath: process.env.CHROMIUM_BIN || undefined });
        const page = await browser.newPage();
        const origin = 'http://127.0.0.1:' + server.address().port;
        await page.route('**/*', route => route.request().url().startsWith(origin + '/')
            ? route.continue() : route.abort());
        const response = await page.goto(origin + '/video');
        assert.equal(response.status(), 200);

        const youtube = page.getByRole('button', { name: 'YouTube', exact: true });
        const rutube = page.getByRole('button', { name: 'RuTube', exact: true });
        await youtube.waitFor({ timeout: 5000 });
        assert.equal(await youtube.getAttribute('aria-pressed'), 'true');
        assert.equal(await rutube.getAttribute('aria-pressed'), 'false');
        const activeFrame = page.locator('iframe:visible');
        assert.equal(await activeFrame.getAttribute('title'), 'Демонстрационное занятие: YouTube');
        assert.equal(await activeFrame.getAttribute('src'), '/frame/youtube');

        await page.keyboard.press('Tab');
        assert.equal(await youtube.evaluate(el => document.activeElement === el), true);
        await page.keyboard.press('Tab');
        assert.equal(await rutube.evaluate(el => document.activeElement === el), true);
        await page.keyboard.press('Enter');

        await page.getByTitle('Демонстрационное занятие: RuTube', { exact: true }).waitFor({ state: 'visible', timeout: 5000 });
        assert.equal(await youtube.getAttribute('aria-pressed'), 'false');
        assert.equal(await rutube.getAttribute('aria-pressed'), 'true');
        assert.equal(await activeFrame.getAttribute('src'), '/frame/rutube');
        assert.equal(await rutube.evaluate(el => document.activeElement === el), true);
    } finally {
        if (browser) await browser.close();
        server.closeAllConnections();
        await new Promise(resolve => server.close(resolve));
    }
});
