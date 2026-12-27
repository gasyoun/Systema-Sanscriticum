import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const markup = readFileSync(new URL('../../public/lila/roots/ru-faces/index.html', import.meta.url), 'utf8');
const inline = [...markup.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
const roots = readFileSync(new URL('../../public/lila/roots/data.js', import.meta.url), 'utf8');

function fixture(language) {
    const translated = Array.from({ length: 4 }, () => ({}));
    const elements = {
        'pg-h1': {},
        'pg-about': {},
        'locale-toggle': {},
        app: {
            querySelectorAll(selector) {
                assert.equal(selector, '.task, .col-title, .feedback > span:last-child');
                return translated;
            },
        },
    };
    let config;
    const context = {
        document: { getElementById: id => elements[id] },
        MatchExercise: { mount(node, data) { config = data; return { element: node }; } },
    };
    context.window = context;
    if (language) context.SgxLocale = { pick: (dictionary, key) => dictionary[language][key], renderToggle() {} };
    runInNewContext(roots, context);
    runInNewContext(inline, context);
    return { names: [elements['pg-h1'], elements['pg-about'], ...translated], config };
}

test('English gloss drill copy is labeled English without relabeling Russian cards', () => {
    const en = fixture('en');
    const ru = fixture('ru');
    assert.match(en.names[0].textContent, /Top-25 roots/);
    assert.deepEqual(en.names.map(node => node.lang), Array(6).fill('en'));
    assert.equal(en.config.pairs.length, 25);
    assert.equal(JSON.stringify(en.config.pairs), JSON.stringify(ru.config.pairs));
});

test('Russian or unavailable locale leaves authored copy in the base language', () => {
    for (const language of ['ru', null]) {
        const f = fixture(language);
        assert.match(f.names[0].textContent, /Топ-25 корней/);
        assert.ok(f.names.every(node => node.lang === undefined));
    }
});
