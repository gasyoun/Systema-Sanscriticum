import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/livewire/student-dictionary.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>([\s\S]*?)<\/script>/)?.[1];
assert.ok(script, 'Expected cabinet dictionary handlers');

function fixture(words) {
    const writes = [];
    const window = {};
    const targets = new Map();
    const modal = {
        open: false,
        showModal() { this.open = true; },
        close() { this.open = false; },
    };
    const data = Object.fromEntries(words.map(({ id, deva = '', iast = '', cyr = '' }) => {
        const fields = {
            '.d-deva': { innerHTML: deva },
            '.d-raw-deva': { textContent: deva },
            '.d-iast': { innerHTML: iast },
            '.d-raw-iast': { textContent: iast },
            '.d-cyrillic': { innerHTML: '[<mark>' + cyr + '</mark>]' },
            '.d-raw-cyrillic': { textContent: cyr },
            '.d-trans': { innerHTML: 'Учебный перевод, не слово' },
            '.d-dict': { textContent: 'Фиктивный источник' },
            '.d-page': { textContent: '42' },
        };
        return [String(id), { querySelector: (selector) => fields[selector] ?? null }];
    }));
    const document = {
        getElementById(id) {
            if (id.startsWith('data-')) return data[id.slice(5)] ?? null;
            if (id === 'dictModal') return modal;
            if (!targets.has(id)) targets.set(id, {});
            return targets.get(id);
        },
        querySelector(selector) {
            const parts = selector.match(/^#data-(\d+) (.+)$/);
            assert.ok(parts, selector);
            return data[parts[1]].querySelector(parts[2]);
        },
    };
    const context = {
        document, window,
        navigator: { clipboard: { writeText(text) { writes.push(text); return Promise.resolve(); } } },
        setTimeout() {},
    };
    // No browser, real clipboard, speech synthesis, or network: only the
    // existing script, synthetic result nodes, and a recording clipboard.
    runInNewContext(script, context);
    const button = { querySelector: () => null };
    function copyBoth(id) {
        context.triggerCopy(String(id), button);
        context.openSanskritModal(String(id));
        assert.ok(modal.open);
        context.copySanskritText(window.currentModalCopyText, button);
        context.closeSanskritModal();
        assert.equal(modal.open, false);
    }
    return { copyBoth, writes, window, modal, targets };
}

test('card and reopened definition copy the exact Cyrillic-only headword, not markup or metadata', () => {
    const f = fixture([{ id: 1, cyr: 'дикша' }, { id: 2, cyr: 'дикшита' }]);
    f.copyBoth(1);
    f.copyBoth(2);
    assert.deepEqual(f.writes, ['дикша', 'дикша', 'дикшита', 'дикшита']);
    assert.equal(f.window.currentModalCopyText, 'дикшита');
});

test('both copy controls preserve the existing script priority and ignore blank headwords', () => {
    const f = fixture([
        { id: 1, deva: 'धर्मः', iast: 'dharmaḥ', cyr: 'дхармах' },
        { id: 2, deva: ' ', iast: 'śāntiḥ', cyr: 'шантих' },
        { id: 3, deva: '', iast: '', cyr: '' },
    ]);
    f.copyBoth(1);
    f.copyBoth(2);
    f.copyBoth(3);
    assert.deepEqual(f.writes, ['धर्मः', 'धर्मः', 'śāntiḥ', 'śāntiḥ']);
});
