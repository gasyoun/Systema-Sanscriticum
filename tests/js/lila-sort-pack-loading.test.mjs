import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

function run(pack, engine, lang) {
    const html = readFileSync(new URL('../../public/lila/sort/' + pack + '/index.html', import.meta.url), 'utf8');
    const script = html.match(/<script>\s*([\s\S]*?)<\/script>/)[1];
    let cfg, onRetry, reloads = 0, instructionLang;
    const nodes = {
        app: {},
        'locale-toggle': {},
        'exercise-load-status': { hidden: true },
        'exercise-load-retry': { hidden: true, addEventListener(type, cb) {
            assert.equal(type, 'click');
            onRetry = cb;
        } },
    };
    const window = {
        location: { reload() { reloads += 1; } },
        SortExercise: engine ? { mount(node, data) {
            assert.equal(node, nodes.app);
            cfg = data;
        } } : undefined,
        SgxLocale: lang ? { renderToggle() {}, pick: (strings, key) => strings[lang][key], get: () => lang } : undefined,
    };
    const document = { getElementById: id => nodes[id], querySelector: () => ({
        textContent: cfg.task,
        setAttribute: (name, value) => { if (name === 'lang') instructionLang = value; },
    }) };
    runInNewContext(script, { window, document, SortExercise: window.SortExercise });
    return { html, nodes, cfg, instructionLang, retry: () => { onRetry(); return reloads; } };
}

for (const [pack, count] of [['genders', 18], ['noun-pronoun', 12], ['verb-person-number', 25], ['vowel-length', 12]]) {
    test(pack + ': engine failure leaves a native retry', () => {
        const result = run(pack, false, 'ru');
        assert.match(result.html, /id="exercise-load-status" role="status" hidden/);
        assert.equal(result.nodes['exercise-load-status'].hidden, false);
        assert.equal(result.nodes['exercise-load-retry'].hidden, false);
        assert.equal(result.retry(), 1);
    });
    test(pack + ': healthy engine retains its original round size', () => {
        const result = run(pack, true, 'ru');
        assert.equal(result.nodes['exercise-load-status'].hidden, true);
        assert.equal(result.nodes['exercise-load-retry'].hidden, true);
        assert.equal(result.cfg.groups.reduce((n, group) => n + Math.min(group.items.length, result.cfg.perRound ?? Infinity), 0), count);
    });
}

test('vowel length remains playable in Russian without the optional locale module', () => {
    const missing = run('vowel-length', true);
    const russian = run('vowel-length', true, 'ru');
    assert.equal(missing.cfg.task, russian.cfg.task);
    assert.equal(missing.cfg.feedback, russian.cfg.feedback);
    assert.equal(missing.instructionLang, undefined);
    const english = run('vowel-length', true, 'en');
    assert.match(english.cfg.task, /^Sort each syllable/);
    assert.equal(english.instructionLang, 'en');
});
