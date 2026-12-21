// Run with: node --test tests/Browser/certificate-verification-print.spec.mjs
// Exercise the real print rules with a small local stand-in for the shop layout.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { after, test } from 'node:test';
import { chromium } from 'playwright';

const view = readFileSync(new URL('../../resources/views/certificate/verify.blade.php', import.meta.url), 'utf8');
const printRules = view.match(/<style>\s*@media print[\s\S]+?<\/style>/)?.[0] ?? '';
const marker = name => view.includes(' ' + name + ' ') ? ' ' + name : '';
const certificateView = marker('data-certificate-verification');
const result = marker('data-certificate-result');

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE_PATH });
after(() => browser.close());

for (const type of ['Сертификат', 'Справка об образовании']) {
    test(type + ': screen retains controls; A4 prints only the readable verification', async t => {
        const context = await browser.newContext({ viewport: { width: 360, height: 780 }, serviceWorkers: 'block' });
        t.after(() => context.close());
        const page = await context.newPage();
        const courseTitle = 'Грамматика санскрита: глубокий разбор длинных сочетаний и чтение учебных примеров';
        const number = '2026-LOCAL';
        const source = 'Общество ревнителей санскрита';
        await context.route('**/*', route => route.request().url() === 'https://cert.test/verify/2026-LOCAL'
            ? route.fulfill({ contentType: 'text/html; charset=utf-8', body:
                '<!doctype html><meta charset="utf-8"><style>' +
                'body{min-height:100vh;background:#0a0d14;color:#fff;margin:0} header,footer{padding:30px}' +
                '.screen-panel{margin:auto;max-width:570px;padding:24px}.card{background:#111622;padding:18px}' +
                'footer{height:1100px}</style>' + printRules +
                '<header>Магазин курсов</header><main><div class="screen-panel"' + certificateView + '><div>' +
                '<div class="card"' + result + '><h1>' + type + '</h1><p>' + source + '</p><p>Иванов Иван</p>' +
                '<p>' + courseTitle + '</p><p>17.12.2026</p><p>' + number + '</p></div>' +
                '<button type="button">Скопировать ссылку</button><a href="/">На главную</a>' +
                '</div></div></main><footer>Политика конфиденциальности</footer>',
            })
            : route.abort());
        await page.goto('https://cert.test/verify/2026-LOCAL');

        const controls = 'header, footer, button, main a';
        assert.deepEqual(await page.locator(controls).evaluateAll(elements => elements.map(el => !!el.getClientRects().length)), [true, true, true, true]);
        assert.equal(await page.locator('h1').evaluate(el => getComputedStyle(el).color), 'rgb(255, 255, 255)');

        await page.emulateMedia({ media: 'print' });
        assert.deepEqual(await page.locator(controls).evaluateAll(elements => elements.map(el => !!el.getClientRects().length)), [false, false, false, false]);
        assert.equal(await page.locator('h1').evaluate(el => getComputedStyle(el).color), 'rgb(17, 24, 39)');
        for (const text of [type, source, courseTitle, number, 'Иванов Иван', '17.12.2026']) {
            assert.equal(await page.getByText(text, { exact: true }).isVisible(), true);
        }
        const pdf = await page.pdf({ format: 'A4', printBackground: false,
            margin: { top: '12mm', bottom: '12mm', left: '12mm', right: '12mm' } });
        assert.equal((pdf.toString('latin1').match(/\/Type\s+\/Page\b/g) ?? []).length, 1);
    });
}
