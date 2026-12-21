import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/livewire/student-dictionary.blade.php', import.meta.url), 'utf8');
const handler = blade.match(/^ {4}function insertSanskritChar\(char\) \{[\s\S]*?^ {4}\}/m)?.[0];
assert.ok(handler, 'Expected the cabinet dictionary keyboard handler');

function keyboard(value, start, end = start) {
    const changes = [];
    let focused = false;
    const input = {
        selectionStart: start,
        selectionEnd: end,
        get value() { return value; },
        set value(next) {
            value = next;
            this.selectionStart = this.selectionEnd = next.length;
        },
        setRangeText(replacement, from, to, mode) {
            assert.equal(mode, 'end');
            value = value.slice(0, from) + replacement + value.slice(to);
            this.selectionStart = this.selectionEnd = from + replacement.length;
        },
        focus() { focused = true; },
        dispatchEvent(event) {
            assert.equal(event.type, 'input');
            assert.equal(event.bubbles, true);
            changes.push(this.value);
        },
    };
    const insert = runInNewContext(handler + '\ninsertSanskritChar', {
        document: { getElementById(id) { return id === 'dictSearchInput' ? input : null; } },
        Event,
    });
    return { insert, input, changes, focused: () => focused };
}

test('replaces the selected letter and lets Livewire search the corrected headword', () => {
    const k = keyboard('rama', 1, 2);
    k.insert('ā');

    assert.equal(k.input.value, 'rāma');
    assert.equal(k.input.selectionStart, 2);
    assert.equal(k.input.selectionEnd, 2);
    assert.deepEqual(k.changes, ['rāma']);
    assert.ok(k.focused());
});

test('inserts consecutive characters at the caret without moving the suffix', () => {
    const k = keyboard('nti', 0);
    k.insert('ś');
    k.insert('ā');

    assert.equal(k.input.value, 'śānti');
    assert.equal(k.input.selectionStart, 2);
    assert.equal(k.input.selectionEnd, 2);
    assert.deepEqual(k.changes, ['śnti', 'śānti']);
});

test('can still append a character at the end of the field', () => {
    const k = keyboard('r', 1);
    k.insert('ā');
    assert.equal(k.input.value, 'rā');
    assert.deepEqual(k.changes, ['rā']);
});
