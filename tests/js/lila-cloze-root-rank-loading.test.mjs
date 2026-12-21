import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';

const page = readFileSync(new URL('../../public/lila/cloze/root-rank/index.html', import.meta.url), 'utf8');
const roots = readFileSync(new URL('../../public/lila/roots/data.js', import.meta.url), 'utf8');

test('rank exercise mounts in Russian when the locale script fails to load', () => {
    const bootstrap = page.match(/<script>([\s\S]*?)<\/script>/i);
    assert.ok(bootstrap);
    const elements = { 'pg-h1': {}, 'pg-footer': {}, 'locale-toggle': {}, app: {} };
    let config;
    const context = createContext({
        document: { getElementById: id => elements[id] },
        ClozeExercise: {
            mount(root, options) {
                assert.equal(root, elements.app);
                config = options;
            },
        },
    });
    context.window = context;
    runInContext(roots, context);
    runInContext(bootstrap[1], context);

    assert.equal(elements['pg-h1'].textContent, 'Угадайте ранг корня');
    assert.match(elements['pg-footer'].textContent, /25 самых частых глагольных корней/);
    assert.match(config.task, /выберите диапазон его ранга/);
    assert.match(config.feedback, /25 рангов угаданы верно/);
    const blanks = config.segments.filter(segment => typeof segment === 'object');
    assert.equal(blanks.length, 25);
    assert.equal(blanks[0].answer, '1–5');
});
