import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const blade = await readFile(new URL('../../resources/views/articles/show.blade.php', import.meta.url), 'utf8');
const script = blade.match(/@push\('scripts'\)\s*<script>([\s\S]*?)<\/script>/)[1];
const url = 'http://fixture.test/article';
const target = 'http://fixture.test/ku';
const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });

try {
    for (const mode of ['absent', 'no-data-function', 'uninitialized', 'ready']) {
        const page = await browser.newPage({ serviceWorkers: 'block' });
        await page.route('**/*', route => {
            if (route.request().method() !== 'GET') return route.abort();
            if (route.request().url() === url) {
                return route.fulfill({
                    contentType: 'text/html; charset=utf-8',
                    body: '<!doctype html><body x-data="{isTrialModalOpen:false}"><main class="article-body"><a class="article-cta__btn" href="/ku">Записаться</a><a href="/ordinary">Обычная ссылка</a></main><div x-show="isTrialModalOpen" role="dialog" style="display:none">Пробное занятие</div><script>'+script+'</script></body>',
                });
            }
            if ([target, 'http://fixture.test/ordinary'].includes(route.request().url())) {
                return route.fulfill({ contentType: 'text/html', body: '<h1>Fallback fixture</h1>' });
            }
            return route.abort();
        });
        await page.goto(url);
        if (mode === 'ready') {
            await page.addScriptTag({ path: 'node_modules/alpinejs/dist/cdn.min.js' });
            await page.waitForFunction(() => window.Alpine.$data(document.body)?.isTrialModalOpen === false);
        } else if (mode === 'no-data-function') {
            await page.evaluate(() => { window.Alpine = {}; });
        } else if (mode === 'uninitialized') {
            await page.evaluate(() => { window.Alpine = { $data: () => ({}) }; });
        }

        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        const link = page.getByRole('link', { name: 'Записаться' });
        if (mode === 'ready') {
            await link.press('Enter');
            await page.getByRole('dialog').waitFor();
            assert.equal(page.url(), url);
            await page.keyboard.press('Escape');
            await page.getByRole('dialog').evaluate(el => { window.Alpine.$data(document.body).isTrialModalOpen = false; });
            await Promise.all([page.waitForURL('http://fixture.test/ordinary'), page.getByRole('link', { name: 'Обычная ссылка' }).press('Enter')]);
        } else {
            // Observe cancellation directly so the regression fails immediately, not by timeout.
            const allowed = await link.evaluate(el => el.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
            assert.equal(allowed, true, mode);
            await page.waitForURL(target);
        }
        assert.deepEqual(errors, []);
        await page.close();
    }
    console.log('Article CTA: fallback navigation in 3 unavailable states and Alpine modal in ready state.');
} finally {
    await browser.close();
}
