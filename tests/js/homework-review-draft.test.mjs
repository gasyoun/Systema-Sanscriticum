import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../app/Filament/Resources/HomeworkSubmissionResource.php', import.meta.url), 'utf8');
const binding = source.match(/'(x-on:input[^']*)'\s*=>\s*<<<JS\s*\n([\s\S]*?)\n\s*JS,/);
assert.ok(binding, 'Expected the draft textarea input handler');
const key = 'hw-review-draft:1:accepted:0';
const handler = binding[2]
    .replaceAll('{$key}', JSON.stringify(key))
    .replaceAll('\\$event', '$event');

function storageWithDraft(previous) {
    const values = new Map([[key, JSON.stringify({ v: previous, t: 1 })], ['other-draft', 'unchanged']]);
    return {
        values,
        setItem(name, value) { values.set(name, value); },
        removeItem(name) { values.delete(name); },
    };
}

function input(localStorage, value, state) {
    runInNewContext(handler, {
        localStorage,
        state,
        $event: { target: { value } },
        Date: { now: () => 2 },
    });
}

test('review draft uses a synchronous input binding before the editor can be closed', () => {
    assert.equal(binding[1], 'x-on:input');
});

test('the last typed text is stored immediately even before the entangled state catches up', () => {
    const localStorage = storageWithDraft('previous');
    const latest = 'previous — последнее исправление';
    input(localStorage, latest, 'previous');
    assert.deepEqual(JSON.parse(localStorage.values.get(key)), { v: latest, t: 2 });
    assert.equal(localStorage.values.get('other-draft'), 'unchanged');
});

test('clearing the field removes its stored draft immediately', () => {
    const localStorage = storageWithDraft('previous');
    input(localStorage, '', 'previous');
    assert.equal(localStorage.values.has(key), false);
    assert.equal(localStorage.values.get('other-draft'), 'unchanged');
});
