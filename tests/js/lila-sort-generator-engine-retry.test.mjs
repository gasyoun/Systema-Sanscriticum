import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const page = readFileSync(new URL('../../public/lila/sort/generator/index.html', import.meta.url), 'utf8');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];
const start = inline.indexOf('  function parseItems(');
const end = inline.indexOf('  // ---- export a self-contained HTML drill', start);
assert.ok(start >= 0 && end > start);
const source = inline.slice(start, end);

function fixture(healthy = false) {
    // The generator's own three example groups plus an authored instruction.
    const fields = {
        'f-task': { value: 'Синтетическое упражнение' },
        'f-feedback': { value: 'Готово!' },
        'f-perround': { value: '0' },
    };
    const inputs = [
        { label: 'Мужской род', sub: 'masculine', items: 'अजः | ajaḥ · козёл\nगजः | gajaḥ · слон\nनरः | naraḥ · человек' },
        { label: 'Женский род', sub: 'feminine', items: 'बाला | bālā · девочка\nमाला | mālā · гирлянда\nनदी | nadī · река' },
        { label: 'Средний род', sub: 'neuter', items: 'फलम् | phalam · плод\nजलम् | jalam · вода\nवनम् | vanam · лес' },
    ];
    const groupsEl = {
        querySelectorAll(selector) {
            assert.equal(selector, '.group-card');
            return inputs.map((input) => ({
                querySelector: (selector) => ({ value: input[selector.slice(3)] }),
            }));
        },
    };
    const statusEl = {};
    const previewEl = { innerHTML: 'existing preview', appendChild() {} };
    const dlBtn = { disabled: true }, jsonBtn = { disabled: true };
    const scripts = [], mounts = [];
    const engine = { mount: (_node, cfg) => { mounts.push(cfg); return {}; } };
    const window = healthy ? { SortExercise: engine } : {};
    const document = {
        getElementById: (id) => fields[id],
        createElement(tag) {
            return { tag, remove() { this.removed = true; } };
        },
        head: { appendChild: (node) => scripts.push(node) },
    };
    const api = new Function(
        'window', 'document', 'groupsEl', 'statusEl', 'previewEl', 'dlBtn', 'jsonBtn', 'SortExercise',
        'var previewApi = null;\n' +
        'var lastConfig = null;\n' + source +
        '\nreturn { build, setEngine(e) { SortExercise = e; window.SortExercise = e; }, getConfig: () => lastConfig };',
    )(window, document, groupsEl, statusEl, previewEl, dlBtn, jsonBtn, window.SortExercise);
    return { fields, inputs, statusEl, previewEl, dlBtn, jsonBtn, scripts, mounts, engine, api };
}

test('generator retries an unavailable engine without losing authored form values', () => {
    const f = fixture();
    const before = JSON.stringify([f.fields, f.inputs]);
    f.api.build();
    assert.equal(f.scripts.length, 1);
    assert.equal(f.scripts[0].src, '../engine.js');
    assert.equal(f.dlBtn.disabled, true);
    assert.equal(f.jsonBtn.disabled, true);
    assert.equal(f.previewEl.innerHTML, 'existing preview');

    f.api.build();
    assert.equal(f.scripts.length, 1, 'one in-flight retry');
    f.scripts[0].onerror();
    assert.equal(f.scripts[0].removed, true);
    assert.match(f.statusEl.textContent, /Не удалось загрузить упражнение/);
    assert.match(f.statusEl.className, /err/);
    assert.equal(f.dlBtn.disabled, true);
    assert.equal(f.jsonBtn.disabled, true);
    assert.equal(JSON.stringify([f.fields, f.inputs]), before);

    // A successful HTTP load without a usable API is still an error and retryable.
    f.api.build();
    f.scripts[1].onload();
    assert.match(f.statusEl.textContent, /Не удалось загрузить упражнение/);
    assert.equal(f.scripts[1].removed, true);

    f.api.build();
    assert.equal(f.scripts.length, 3);
    f.api.setEngine(f.engine);
    f.scripts[2].onload();
    assert.equal(f.scripts[2].removed, true);
    assert.equal(f.mounts.length, 1);
    assert.equal(f.mounts[0].task, f.fields['f-task'].value);
    assert.deepEqual(f.mounts[0].groups.map((group) => group.items.length), [3, 3, 3]);
    assert.deepEqual(f.mounts[0].groups[0].items[0], { text: 'अजः', hint: 'ajaḥ · козёл' });
    assert.equal(f.api.getConfig(), f.mounts[0]);
    assert.equal(f.dlBtn.disabled, false);
    assert.equal(f.jsonBtn.disabled, false);
    assert.match(f.statusEl.textContent, /3 групп, 9 элементов/);
    assert.equal(JSON.stringify([f.fields, f.inputs]), before);
});

test('healthy generator builds immediately without reloading the engine', () => {
    const f = fixture(true);
    f.api.build();
    assert.equal(f.scripts.length, 0);
    assert.equal(f.mounts.length, 1);
    assert.equal(f.dlBtn.disabled, false);
    assert.equal(f.jsonBtn.disabled, false);
});
