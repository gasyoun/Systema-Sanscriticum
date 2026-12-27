import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/lesson-ai.js', import.meta.url), 'utf8');

function fixture(value) {
    const notes = new EventTarget();
    notes.value = value;
    const writes = [];
    notes.addEventListener('input', (event) => {
        assert.equal(event.bubbles, true);
        writes.push(notes.value);
    });

    const sandbox = { window: {}, document: { getElementById: () => notes }, Event };
    runInNewContext(source, sandbox);
    const client = sandbox.window.lessonAi({ notesId: 'fixture-notes' });
    client.task = 'outline';
    client.md = '**Новый конспект**';

    return { client, notes, writes };
}

test('repeating Replace notes still lets Undo restore the original draft', () => {
    const { client, notes, writes } = fixture('Мои исходные заметки');

    client.replaceNotes();
    assert.equal(notes.value, 'Новый конспект');
    client.replaceNotes();
    client.undoNotes();

    assert.equal(notes.value, 'Мои исходные заметки');
    assert.equal(client.notesBefore, null);
    assert.deepEqual(writes, ['Новый конспект', 'Мои исходные заметки']);
});

test('replacing identical text does not publish an input event or offer a false Undo', () => {
    const { client, notes, writes } = fixture('Новый конспект');

    client.replaceNotes();

    assert.equal(notes.value, 'Новый конспект');
    assert.equal(client.notesBefore, null);
    assert.deepEqual(writes, []);
});

test('replacing a later manual edit still restores that edit on Undo', () => {
    const { client, notes, writes } = fixture('Мои исходные заметки');

    client.replaceNotes();
    notes.value += '\nМоё дополнение';
    client.replaceNotes();
    client.undoNotes();

    assert.equal(notes.value, 'Новый конспект\nМоё дополнение');
    assert.deepEqual(writes, ['Новый конспект', 'Новый конспект', 'Новый конспект\nМоё дополнение']);
});
