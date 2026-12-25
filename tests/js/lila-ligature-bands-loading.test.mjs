import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const page = readFileSync(new URL('../../public/lila/ligatures/top-50/index.html', import.meta.url), 'utf8');
const script = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
const band = [{ devanagari: 'प्र', iast: 'pra', rank: 1, pct: 2 }];

function run(data, engine) {
    const status = { textContent: 'Загружаем карточки…' };
    const app = {};
    const callbacks = new Map();
    const retry = { hidden: true, addEventListener: (type, fn) => callbacks.set(type, fn) };
    let reloads = 0;
    const elements = { app, 'ligatures-load-status': status, 'ligatures-retry': retry };
    const document = { getElementById: id => elements[id] };
    const window = { LIGATURE_BANDS: { top50: data }, MatchExercise: engine, location: { reload() { reloads++; } } };
    runInNewContext(script, { window, document, MatchExercise: engine });
    return { status, retry, app, retryOnce() { callbacks.get('click')(); return reloads; } };
}

function assertFailure(result) {
    assert.match(result.status.textContent, /Не удалось загрузить карточки/);
    assert.equal(result.retry.hidden, false);
    assert.equal(result.retryOnce(), 1);
}

test('empty or missing data permits retry', () => {
    assertFailure(run([], null));
    assertFailure(run(undefined, null));
});

test('late or incomplete engine permits retry instead of throwing', () => {
    assertFailure(run(band, undefined));
    assertFailure(run(band, {}));
    assertFailure(run(band, { mount: null }));
});

test('valid engine mounts nonempty ordinary set', () => {
    let config;
    const result = run(band, { mount(root, options) { config = options; } });
    assert.equal(result.retry.hidden, true);
    assert.equal(config.perRound, 10);
    assert.equal(config.pairs.length, 1);
    assert.equal(config.pairs[0].left.text, 'प्र');
    assert.equal(config.pairs[0].right.text, 'pra');
});
