import assert from 'node:assert/strict';
import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { chromium } from 'playwright';

const exercise = '/lila/sort/vowel-length/';
const files = new Map([
    [exercise, [exercise + 'index.html', 'text/html']],
    ['/lila/sort/engine.css', ['/lila/sort/engine.css', 'text/css']],
    ['/lila/sort/engine.js', ['/lila/sort/engine.js', 'text/javascript']],
    ['/lila/locale.js', ['/lila/locale.js', 'text/javascript']],
    ['/lila/gate.js', ['/lila/gate.js', 'text/javascript']],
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
    for (const [width, lang] of [[390, 'ru'], [1280, 'en']]) {
        const page = await browser.newPage({ viewport: { width, height: 800 }, serviceWorkers: 'block' });
        await page.route('**/*', route => {
            const req = route.request();
            return req.method() === 'GET' && req.url().startsWith(origin + '/') && files.has(new URL(req.url()).pathname)
                ? route.continue()
                : route.abort();
        });
        assert.equal((await page.goto(origin + exercise)).status(), 200);
        if (lang === 'en') {
            const english = page.getByRole('button', { name: 'EN', exact: true });
            await Promise.all([page.waitForEvent('load'), english.press('Enter')]);
            assert.equal(await english.getAttribute('aria-pressed'), 'true');
        }
        const task = await page.locator('#app .task').evaluate(el => ({
            text: el.textContent,
            own: el.getAttribute('lang'),
            effective: el.closest('[lang]').lang,
            document: document.documentElement.lang,
            toolbar: document.querySelector('#app .toolbar').closest('[lang]').lang,
        }));
        assert.match(task.text, lang === 'en' ? /^Sort each syllable/u : /^Распределите слоги/u);
        assert.equal(task.own, lang === 'en' ? 'en' : null);
        assert.equal(task.effective, lang);
        assert.equal(task.document, 'ru');
        assert.equal(task.toolbar, 'ru');
        console.log(width + 'px', lang, 'instruction language verified');
        await page.close();
    }
} finally {
    await browser?.close();
    await new Promise(resolve => server.close(resolve));
}
