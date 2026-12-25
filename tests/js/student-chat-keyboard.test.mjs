import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { compileFunction } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/livewire/student-chat.blade.php', import.meta.url), 'utf8');
const handler = blade.match(/x-on:keydown\.enter([^=\s]*)="([^"]+)"/);
assert.ok(handler);
const run = compileFunction(handler[2], ['$event', '$wire']);

function activate(keyEvent) {
    const calls = [];
    const event = { preventDefault: () => calls.push('prevent'), ...keyEvent };
    if (handler[1].split('.').includes('prevent')) event.preventDefault();
    run(event, { send: () => calls.push('send') });
    return calls;
}

test('Enter confirms composed characters without sending a support draft', () => {
    assert.deepEqual(activate({ isComposing: true, keyCode: 13 }), []);
    assert.deepEqual(activate({ isComposing: false, keyCode: 229 }), []);
});

test('Shift+Enter keeps its normal newline behavior', () => {
    assert.deepEqual(activate({ isComposing: false, keyCode: 13, shiftKey: true }), []);
});

test('plain Enter still sends once and the form submit remains available', () => {
    assert.match(blade, /<form wire:submit="send"/);
    assert.deepEqual(activate({ isComposing: false, keyCode: 13 }), ['prevent', 'send']);
});
