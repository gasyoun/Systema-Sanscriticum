// npm run build
// node --test tests/Browser/certificate-registry-filter-reflow.spec.mjs
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'http://registry-filter.test/sertifikat';
const template = await readFile(new URL('../../resources/views/certificate/registry.blade.php', import.meta.url), 'utf8');
const form = template.match(/<form method="GET"[\s\S]*?<\/form>/)?.[0];
assert.ok(form, 'The fixture exercises the real registry filter markup');
const build = process.env.VITE_BUILD_DIR ?? fileURLToPath(new URL('../../public/build/', import.meta.url));
const manifest = JSON.parse(await readFile(resolve(build, 'manifest.json'), 'utf8'));
const css = await readFile(resolve(build, manifest['resources/css/app.css'].file));
const longTitle = 'Чтение санскритских текстов: грамматика, словари и самостоятельный разбор в учебной группе';

function fixture(filtered) {
    const markup = form.replace("{{ route('certificate.registry') }}", '/sertifikat')
        .replace('{{ $sort }}', filtered ? 'name' : 'date')
        .replace(/@foreach\(\$courses as \$course\)[\s\S]*?@endforeach/,
            '<option value="short">Краткий курс</option><option value="long"' + (filtered ? ' selected' : '')
            + '>' + longTitle + '</option>')
        .replace(/@foreach\(\$years as \$year\)[\s\S]*?@endforeach/,
            '<option value="2025"' + (filtered ? ' selected' : '') + '>2025</option>');
    return '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        + '<link rel="stylesheet" href="/app.css"><main class="container mx-auto px-4 py-12">'
        + '<div class="max-w-5xl mx-auto"><div class="flex flex-wrap items-center gap-3 mb-6">'
        + '<a href="?sort=date" class="px-4 py-2 text-sm font-bold">По дате</a>'
        + '<a href="?sort=name" class="px-4 py-2 text-sm font-bold">По алфавиту</a>'
        + '<a href="?sort=group" class="px-4 py-2 text-sm font-bold">По группам</a>'
        + markup + '</div></div></main>';
}

test('the public registry keeps its native filters in view with a long course title', async t => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined });
    const cases = [[320, false, true], [390, true, true], [320, true, false], [1280, false, true], [1280, true, true]];

    try {
        for (const [width, filtered, javaScriptEnabled] of cases) {
            await t.test(width + 'px, ' + (filtered ? 'selected course' : 'all courses')
                + (javaScriptEnabled ? '' : ' without JavaScript'), async () => {
                const page = await browser.newPage({ viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block' });

                try {
                    const pageUrl = url + (filtered ? '?sort=name&course=long&year=2025' : '');
                    await page.route('**/*', route => {
                        const request = route.request();
                        if (request.method() !== 'GET') return route.abort();
                        if (request.url() === pageUrl) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture(filtered) });
                        if (request.url() === new URL('/app.css', url).href) return route.fulfill({ contentType: 'text/css', body: css });
                        return route.abort();
                    });
                    assert.equal((await page.goto(pageUrl)).status(), 200);
                    const course = page.getByRole('combobox', { name: 'Курс', exact: true });
                    const year = page.getByRole('combobox', { name: 'Год выдачи' });
                    const submit = page.getByRole('button', { name: 'Показать' });
                    assert.equal(await course.inputValue(), filtered ? 'long' : '');
                    assert.equal(await year.inputValue(), filtered ? '2025' : '');
                    assert.equal(await page.locator('input[name="sort"]').inputValue(), filtered ? 'name' : 'date');
                    assert.equal(await course.locator('option[value="long"]').textContent(), longTitle);
                    assert.equal(await page.locator('form').getAttribute('method'), 'GET');
                    for (const control of [course, year, submit]) {
                        const bounds = await control.evaluate(el => {
                            const r = el.getBoundingClientRect();
                            const hit = document.elementFromPoint(r.right - 9, r.top + r.height / 2);
                            return { left: r.left, right: r.right, fullControlReachable: el.contains(hit) };
                        });
                        assert.ok(bounds.left >= 0 && bounds.right <= width && bounds.fullControlReachable,
                            'The filter control is clipped by the viewport: ' + JSON.stringify(bounds));
                    }
                    if (!filtered) {
                        await course.focus();
                        await page.keyboard.press('End');
                        assert.equal(await course.inputValue(), 'long', 'The complete option remains selectable by keyboard');
                    }
                    assert.equal(page.url(), pageUrl);
                } finally {
                    await page.close();
                }
            });
        }
    } finally {
        await browser.close();
    }
});
