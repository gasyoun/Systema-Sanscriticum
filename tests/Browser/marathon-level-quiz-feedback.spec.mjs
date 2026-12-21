import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { chromium } from 'playwright';

const quiz = { steps: [
    { text: 'Вопрос о гласных', opts: ['Вариант А', 'Вариант Б'], correct: 1 },
    { text: 'Вопрос о согласных', opts: ['Вариант В', 'Вариант Г'], correct: 0 },
] };
const blade = await readFile(new URL('../../resources/views/marathon/level-quiz.blade.php', import.meta.url), 'utf8');
const livewire = await readFile(new URL('../../vendor/livewire/livewire/dist/livewire.js', import.meta.url));

function fixture() {
    // Use the ordinary quiz state and markup, with no external form target.
    const html = blade.split("@section('content')")[1].split('@endsection')[0]
        .replace('@js($quiz)', JSON.stringify(quiz).replaceAll('"', '&quot;'))
        .replace("{{ route('marathon.level-quiz.complete', ['token' => $token]) }}", '/unused-complete')
        .replace('@csrf', '');
    return '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Квиз</title>'
        + '<link rel="icon" href="data:,">'
        + '<script src="/livewire.js" defer></script><body>' + html + '</body></html>';
}

test('keyboard answers announce the result and next clears it without a request', async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_EXECUTABLE || undefined });
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
        page.setDefaultTimeout(5000);
        const requests = [];
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const origin = 'http://localhost';
        await page.route('**/*', route => {
            const request = route.request();
            const url = new URL(request.url());
            requests.push(request.method() + ' ' + url.pathname);
            if (request.method() !== 'GET' || url.origin !== origin) return route.abort();
            if (url.pathname === '/quiz') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture() });
            if (url.pathname === '/livewire.js') return route.fulfill({ contentType: 'text/javascript', body: livewire });
            return route.abort();
        });

        const response = await page.goto(origin + '/quiz');
        assert.equal(response.status(), 200);
        const status = page.getByRole('status');
        const resultIs = expected => page.waitForFunction(value =>
            document.querySelector('[role="status"]')?.textContent === value, expected);
        await page.getByRole('heading', { name: 'Вопрос о гласных' }).waitFor();
        assert.equal(await status.count(), 1);
        assert.equal(await status.textContent(), '');

        const wrong = page.getByRole('button', { name: 'Вариант А' });
        await wrong.focus();
        await wrong.press('Enter');
        await resultIs('Неверно. Правильный ответ: Вариант Б');

        const next = page.getByRole('button', { name: 'Далее', exact: true });
        await next.focus();
        await next.press('Enter');
        await page.getByRole('heading', { name: 'Вопрос о согласных' }).waitFor();
        await resultIs('');
        assert.deepEqual(requests, ['GET /quiz', 'GET /livewire.js']);

        const right = page.getByRole('button', { name: 'Вариант В' });
        await right.focus();
        await right.press('Space');
        await resultIs('Верно');
        assert.equal(await page.getByRole('button', { name: 'Готово' }).count(), 1);
        assert.deepEqual(requests, ['GET /quiz', 'GET /livewire.js']);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});
