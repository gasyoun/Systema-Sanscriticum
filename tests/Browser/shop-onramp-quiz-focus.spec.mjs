import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { chromium } from 'playwright';

const url = 'http://shop-onramp.test/quiz';
const template = await readFile(new URL('../../resources/views/shop/start.blade.php', import.meta.url), 'utf8');
const markup = template.match(/<section\b[^>]*data-analytics="onramp-quiz"[^>]*>[\s\S]*?<\/section>/)?.[0];
assert.ok(markup, 'Expected the real starter quiz markup and Alpine behavior');
const alpine = await readFile(new URL('../../node_modules/alpinejs/dist/cdn.min.js', import.meta.url));
const synthetic = {
    first: 'q1',
    questions: {
        q1: { prog: 'Первый шаг', text: 'Первый вопрос', opts: [{ label: 'Начать с нуля', next: 'q2' }, { label: 'Продолжить', next: 'plan' }] },
        q2: { prog: 'Второй шаг', text: 'Второй вопрос', opts: [{ label: 'Читать тексты', next: 'plan' }] },
    },
    results: {
        plan: {
            title: 'План обучения', body: 'Синтетическое описание.',
            ctas: [{ label: 'К подборке', url: '/synthetic-course-list', primary: true }],
        },
    },
};
const attrJson = value => JSON.stringify(value).replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');
const quizFixture = markup.replace('@js($quiz)', attrJson(synthetic)).replace("@js($quiz['first'])", attrJson(synthetic.first));
const fixture = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    + '<style>[x-cloak]{display:none!important}</style><script defer src="/alpine.js"></script>'
    + quizFixture + '<a href="#course-levels">Следующий раздел страницы</a><section id="course-levels">Уровни</section>';

test('using the starter quiz moves focus to the new heading and keeps Tab in the quiz', async t => {
    const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined });

    try {
        for (const width of [320, 1280]) {
            for (const javaScriptEnabled of [true, false]) {
                await t.test(width + 'px' + (javaScriptEnabled ? '' : ' without JavaScript'), async () => {
                    const page = await browser.newPage({ viewport: { width, height: 800 }, javaScriptEnabled, serviceWorkers: 'block' });

                    try {
                        const errors = [];
                        page.on('pageerror', error => errors.push(error.message));
                        await page.route('**/*', route => {
                            const request = route.request();
                            if (request.method() !== 'GET') return route.abort();
                            if (request.url() === url) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture });
                            if (request.url() === new URL('/alpine.js', url).href) return route.fulfill({ contentType: 'application/javascript', body: alpine });
                            return route.abort();
                        });
                        assert.equal((await page.goto(url)).status(), 200);
                        const quiz = page.locator('[data-analytics="onramp-quiz"]');
                        if (!javaScriptEnabled) {
                            assert.equal(await quiz.getByRole('link').getAttribute('href'), '#course-levels');
                            assert.equal(await quiz.getByRole('button').count(), 0);
                            assert.equal(await page.locator('#course-levels').isVisible(), true);
                            return;
                        }

                        await quiz.getByRole('heading', { name: 'Первый вопрос' }).waitFor();
                        assert.equal(await page.evaluate(() => document.activeElement.tagName), 'BODY', 'No initial focus theft');
                        await page.keyboard.press('Tab');
                        const first = quiz.getByRole('button', { name: 'Начать с нуля' });
                        assert.equal(await first.evaluate(el => el === document.activeElement), true);
                        const checkpoints = [];
                        async function transition(from, title) {
                            if (!await from.evaluate(el => el === document.activeElement)) await from.focus();
                            await page.keyboard.press('Enter');
                            const heading = quiz.getByRole('heading', { name: title, exact: true });
                            await heading.waitFor();
                            const focused = await heading.evaluate(el => new Promise(resolve => requestAnimationFrame(() =>
                                requestAnimationFrame(() => resolve(el === document.activeElement)))));
                            await page.keyboard.press('Tab');
                            const next = await page.evaluate(() => document.activeElement.textContent.trim());
                            checkpoints.push([title, focused, next]);
                        }

                        await transition(first, 'Второй вопрос');
                        await transition(quiz.getByRole('button', { name: 'Читать тексты' }), 'План обучения');
                        assert.equal(await quiz.getByRole('link', { name: 'К подборке' }).getAttribute('href'), '/synthetic-course-list');
                        await transition(quiz.getByRole('button', { name: /Пройти заново/ }), 'Первый вопрос');
                        await transition(quiz.getByRole('button', { name: 'Продолжить' }), 'План обучения');
                        assert.equal(page.url(), url, 'Only the in-page quiz changes');
                        assert.deepEqual(errors, [], 'Quiz actions finish without script errors');
                        assert.deepEqual(checkpoints, [
                            ['Второй вопрос', true, 'Читать тексты'],
                            ['План обучения', true, 'К подборке'],
                            ['Первый вопрос', true, 'Начать с нуля'],
                            ['План обучения', true, 'К подборке'],
                        ], 'The new heading receives focus and Tab advances within the quiz');
                    } finally {
                        await page.close();
                    }
                });
            }
        }
    } finally {
        await browser.close();
    }
});
