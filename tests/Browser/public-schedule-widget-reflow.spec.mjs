// node tests/Browser/public-schedule-widget-reflow.spec.mjs (Playwright Chromium).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const blade = readFileSync(new URL('../../resources/views/widgets/schedule.blade.php', import.meta.url), 'utf8');
const css = blade.match(/<style>.*?<\/style>/s)?.[0];
const noScriptStyle = blade.match(/<noscript>.*?<\/noscript>/s)?.[0] ?? '';
const schedule = blade.match(/<body>([\s\S]*?)@if/)?.[1]
    .replace("{{ route('schedule.page', [], false) }}", '/raspisanie');
assert.ok(css && schedule, 'Widget styles and schedule markup are present');
const script = readFileSync(new URL('../../public/widgets/schedule.js', import.meta.url), 'utf8');
const pageHtml = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">${css}${noScriptStyle}</head><body>${schedule}<script src="/widgets/schedule.js"></script></body></html>`;
const origin = 'http://127.0.0.1:8137';
const long = 'Śrīmadbhāgavatamahāpurāṇadaśamaskandhaḥ — читаем десятую книгу';
const short = 'Читаем тексты';
const titles = [long, short];
const courseHref = `${origin}/k/synthetic-0`;
const mockData = titles.map((title, index) => ({
    weekday: 1,
    time: ['19:30', '10:00'][index],
    teacher: 'Тестовый преподаватель',
    group: { status: index === 0 ? 'forming' : 'active' },
    course: { title, url: `${origin}/k/synthetic-${index}` },
    bookable: false,
}));
const customChromium = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE;
const browser = await chromium.launch(customChromium ? { executablePath: customChromium } : {});
try {
    for (const width of [320, 390, 1280]) {
        const context = await browser.newContext({ viewport: { width, height: 900 }, serviceWorkers: 'block' });
        const requests = [];
        await context.route('**/*', route => {
            const request = route.request();
            const url = new URL(request.url());
            requests.push([request.method(), url.origin, url.pathname]);
            if (request.method() !== 'GET' || url.origin !== origin) return route.abort();
            if (url.pathname === '/widgets/schedule') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: pageHtml });
            if (url.pathname === '/widgets/schedule.js') return route.fulfill({ contentType: 'text/javascript; charset=utf-8', body: script });
            if (url.pathname === '/api/public/schedule') return route.fulfill({ json: { data: mockData } });
            if (url.href === courseHref) return route.fulfill({ contentType: 'text/html', body: '<title>Synthetic course</title>' });
            return route.abort();
        });
        const page = await context.newPage();
        assert.equal((await page.goto(`${origin}/widgets/schedule`)).status(), 200);
        const firstLink = page.getByRole('link', { name: long, exact: true });
        await firstLink.waitFor();
        assert.deepEqual(await page.locator('.sw-title > a').allTextContents(), titles);
        assert.deepEqual(await page.locator('.sw-time').allTextContents(), ['19:30', '10:00']);
        assert.equal(await page.locator('.sw-book, form').count(), 0);
        const bounds = await firstLink.evaluate(el => {
            const range = document.createRange();
            range.selectNodeContents(el);
            return {
                viewport: document.documentElement.clientWidth,
                page: document.documentElement.scrollWidth,
                right: Math.max(...[...range.getClientRects()].map(rect => rect.right)),
            };
        });
        assert.equal(bounds.page, bounds.viewport, `${width}px widget must not scroll horizontally`);
        assert.ok(bounds.right <= bounds.viewport - 8 + 1, `${width}px keeps the complete title within the schedule padding`);
        assert.equal(await firstLink.getAttribute('href'), courseHref);
        const controls = [page.getByRole('combobox', { name: 'Направление' }), page.getByRole('combobox', { name: 'Преподаватель' }), firstLink];
        for (const control of controls) {
            await page.keyboard.press('Tab');
            assert.equal(await control.evaluate(el => el === document.activeElement), true);
        }
        const [destination] = await Promise.all([page.waitForEvent('popup'), page.keyboard.press('Enter')]);
        await destination.waitForLoadState();
        assert.equal(destination.url(), courseHref);
        assert.equal(await destination.title(), 'Synthetic course');
        assert.deepEqual(requests.map(([method, host, path]) => [method, host, path]), [
            ['GET', origin, '/widgets/schedule'],
            ['GET', origin, '/widgets/schedule.js'],
            ['GET', origin, '/api/public/schedule'],
            ['GET', origin, '/k/synthetic-0'],
        ]);
        await context.close();
        console.log(`${width}px: no overflow, full title through x=${bounds.right.toFixed(2)}, Tab/Enter preserved`);
    }

    for (const mode of ['no-js', 'script-503', 'feed-503']) {
        const context = await browser.newContext({ javaScriptEnabled: mode !== 'no-js', serviceWorkers: 'block' });
        let feedRequests = 0;
        await context.route('**/*', route => {
            const request = route.request();
            const url = new URL(request.url());
            if (request.method() !== 'GET' || url.origin !== origin) return route.abort();
            if (url.pathname === '/widgets/schedule') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: pageHtml });
            if (url.pathname === '/widgets/schedule.js') {
                return mode === 'script-503'
                    ? route.fulfill({ status: 503 })
                    : route.fulfill({ contentType: 'text/javascript; charset=utf-8', body: script });
            }
            if (url.pathname === '/api/public/schedule') {
                feedRequests++;
                return route.fulfill({ status: 503 });
            }
            if (url.pathname === '/raspisanie') return route.fulfill({ contentType: 'text/html', body: '<title>Synthetic public schedule</title>' });
            return route.abort();
        });

        const page = await context.newPage();
        assert.equal((await page.goto(origin + '/widgets/schedule')).status(), 200);
        const fallback = page.getByRole('link', { name: 'Открыть расписание на сайте', exact: true });
        assert.equal(await fallback.isVisible(), true);
        assert.equal(await fallback.getAttribute('href'), '/raspisanie');
        if (mode === 'no-js') {
            assert.equal(await page.locator('.sw-filters').isVisible(), false);
            assert.equal(await page.getByText('Загрузка расписания…').isVisible(), false);
            await page.keyboard.press('Tab');
            assert.equal(await page.locator('.sw-page-link a:focus').count(), 1);
        } else if (mode === 'feed-503') {
            await page.getByText('Не удалось загрузить расписание. Попробуйте обновить страницу.').waitFor();
        }
        const [destination] = await Promise.all([page.waitForEvent('popup'), fallback.press('Enter')]);
        await destination.waitForLoadState();
        assert.equal(destination.url(), origin + '/raspisanie');
        assert.equal(await destination.title(), 'Synthetic public schedule');
        assert.equal(feedRequests, mode === 'feed-503' ? 1 : 0);
        await context.close();
    }
} finally {
    await browser.close();
}
