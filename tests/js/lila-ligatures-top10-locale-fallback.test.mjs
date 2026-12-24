import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';

const html = readFileSync(new URL('../../public/lila/ligatures/top-10/index.html', import.meta.url), 'utf8');
const data = readFileSync(new URL('../../public/lila/ligatures/data.js', import.meta.url), 'utf8');
const localeSource = readFileSync(new URL('../../public/lila/locale.js', import.meta.url), 'utf8');
const bootstrap = html.match(/<script>([\s\S]*?)<\/script>/i)[1];

function boot(language, failure = null) {
    function element(tag) {
        return {
            tag, children: [], events: {}, attrs: {}, hidden: true,
            appendChild(child) { this.children.push(child); },
            setAttribute(key, value) { this.attrs[key] = value; },
            addEventListener(key, callback) { this.events[key] = callback; },
        };
    }
    const ids = ['pg-h1', 'pg-about', 'locale-toggle', 'app', 'ligatures-load-status', 'ligatures-retry'];
    const elements = Object.fromEntries(ids.map(id => [id, element('div')]));
    let config, reloads = 0;
    const context = createContext({
        document: { getElementById: id => elements[id], createElement: element },
        localStorage: { getItem: () => language },
        location: { reload() { reloads++; } },
    });
    context.window = context;
    if (failure !== 'engine') context.MatchExercise = {
        mount(root, options) {
            assert.equal(root, elements.app);
            config = JSON.parse(JSON.stringify(options));
        },
    };
    if (failure !== 'data') runInContext(data, context);
    if (language !== null) runInContext(localeSource, context);
    runInContext(bootstrap, context);
    return { elements, config, reloads: () => reloads };
}

test('missing locale still mounts all ten original pairs in Russian', () => {
    const russian = boot('ru');
    const english = boot('en');
    const absent = boot(null);
    assert.equal(russian.config.pairs.length, 10);
    assert.deepEqual(absent.config, russian.config);
    assert.deepEqual(english.config.pairs, russian.config.pairs);
    assert.match(russian.config.task, /Соедините/);
    assert.match(english.config.task, /Match each ligature/);
    assert.equal(absent.elements['pg-h1'].textContent, 'Топ-10 лигатур');
    assert.equal(english.elements['pg-h1'].textContent, 'Top-10 ligatures');
    assert.equal(absent.elements['locale-toggle'].children.length, 0);
    for (const [result, selected] of [[russian, 0], [english, 1]]) {
        const children = result.elements['locale-toggle'].children;
        assert.deepEqual(children.slice(0, 2).map(b => b.textContent), ['RU', 'EN']);
        assert.equal(children[selected].attrs['aria-pressed'], 'true');
        assert.equal(children[1 - selected].attrs['aria-pressed'], 'false');
    }
});

for (const failure of ['engine', 'data']) {
    test('missing ' + failure + ' keeps the retry functional with or without locale', () => {
        for (const language of [null, 'ru', 'en']) {
            const result = boot(language, failure);
            assert.equal(result.config, undefined);
            const status = result.elements['ligatures-load-status'];
            const retry = result.elements['ligatures-retry'];
            assert.equal(status.lang, language || 'ru');
            assert.equal(retry.lang, language || 'ru');
            assert.match(status.textContent, language === 'en' ? /Could not load the cards/ : /Не удалось загрузить карточки/);
            assert.equal(retry.textContent, language === 'en' ? 'Retry loading' : 'Повторить загрузку');
            assert.equal(retry.hidden, false);
            retry.events.click();
            assert.equal(result.reloads(), 1);
        }
    });
}
