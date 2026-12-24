import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const page = readFileSync(new URL('../../public/lila/match/iast-cyrillic/index.html', import.meta.url), 'utf8');
const inline = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];

function fixture(language, healthy) {
    let mounts = 0;
    let config;
    let reloads = 0;
    const app = {};
    const status = { hidden: true };
    const retry = {
        hidden: true,
        addEventListener(type, handler) {
            assert.equal(type, 'click');
            this.click = handler;
        },
    };
    const elements = {
        app,
        'locale-toggle': {},
        'exercise-load-status': status,
        'exercise-load-retry': retry,
    };
    const MatchExercise = healthy ? {
        mount(target, options) {
            assert.equal(target, app);
            mounts++;
            config = options;
        },
    } : undefined;
    const window = {
        location: { reload() { reloads++; } },
        MatchExercise,
    };
    if (language) {
        window.SgxLocale = {
            pick(i18n, key) { return i18n[language][key]; },
            renderToggle(node) { assert.equal(node, elements['locale-toggle']); },
        };
    }
    runInNewContext(inline, {
        window, MatchExercise,
        document: { getElementById: (id) => elements[id] },
    });
    return { status, retry, mounts, config, reloads: () => reloads };
}

for (const language of ['ru', 'en', null]) {
    const label = language ?? 'missing locale.js';
    test(label + ': healthy IAST/Cyrillic pack keeps 40 pairs, ten per round', () => {
        const f = fixture(language, true);
        assert.equal(f.mounts, 1);
        assert.equal(f.config.pairs.length, 40);
        assert.equal(f.config.perRound, 10);
        for (const side of ['left', 'right']) {
            const faces = f.config.pairs.map(pair => pair[side].text.trim().normalize('NFC'));
            assert.ok(faces.every(Boolean), side + ' cards need visible text');
            assert.equal(new Set(faces).size, 40, side + ' cards must remain distinguishable');
        }
        assert.equal(f.config.pairs[0].left.text, 'ajaḥ');
        assert.equal(f.config.pairs[0].right.text, 'аджах');
        assert.match(f.config.task, language === 'en' ? /^Match each Sanskrit/ : /^Соедините санскритское слово/);
        assert.equal(f.reloads(), 0);
        assert.equal(f.retry.hidden, true);
    });

    test(label + ': absent engine gives a visible retry instead of a blank exercise', () => {
        const f = fixture(language, false);
        assert.match(page, /<p[^>]*id="exercise-load-status"[^>]*role="status"[^>]*hidden[^>]*>/);
        assert.match(page, /<button[^>]*id="exercise-load-retry"[^>]*type="button"[^>]*hidden[^>]*>/);
        assert.equal(f.mounts, 0);
        assert.equal(f.status.hidden, false);
        assert.equal(f.status.textContent,
            language === 'en' ? 'Could not load the exercise.' : 'Не удалось загрузить упражнение.');
        assert.equal(f.retry.hidden, false);
        assert.equal(f.retry.textContent,
            language === 'en' ? 'Retry' : 'Повторить загрузку');
        assert.equal(f.reloads(), 0);
        f.retry.click();
        assert.equal(f.reloads(), 1);
    });
}
