import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const markup = readFileSync(new URL('../../public/lila/sort/index.html', import.meta.url), 'utf8');
const inline = [...markup.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
const russian = ['Упражнения-сортировки', 'Краткие и долгие гласные', '← Все упражнения'];
const english = ['Sorting exercises', 'Short and long vowels', '← All exercises'];

function fixture(initial, hasLocale = true) {
    let locale = initial;
    const elements = russian.map((textContent, i) => ({ textContent, dataset: { en: english[i] } }));
    const events = new Map();
    const document = {
        documentElement: { lang: 'ru' },
        querySelectorAll(selector) {
            assert.equal(selector, '[data-en]');
            return elements;
        },
    };
    const window = {
        SgxLocale: hasLocale ? { get: () => locale } : undefined,
        addEventListener(type, cb) { events.set(type, cb); },
    };
    runInNewContext(inline, { document, window });
    return {
        snapshot: () => [document.documentElement.lang, elements.map(e => e.textContent)],
        sync(next) {
            locale = next;
            events.get('storage')?.();
        },
    };
}

test('open sorting catalog follows shared locale changes and can restore the authored Russian', () => {
    const page = fixture('ru');
    assert.deepEqual(page.snapshot(), ['ru', russian]);
    page.sync('en');
    assert.deepEqual(page.snapshot(), ['en', english]);
    page.sync('ru');
    assert.deepEqual(page.snapshot(), ['ru', russian]);
});

test('sorting catalog keeps the selected language on load and the default if locale is unavailable', () => {
    assert.deepEqual(fixture('en').snapshot(), ['en', english]);
    const noLocale = fixture('en', false);
    noLocale.sync('en');
    assert.deepEqual(noLocale.snapshot(), ['ru', russian]);
});
