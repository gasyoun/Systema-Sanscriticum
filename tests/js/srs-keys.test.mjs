import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { compileFunction } from 'node:vm';

const view = readFileSync('resources/views/livewire/srs-review.blade.php', 'utf8');
const handler = compileFunction(view.match(/@keydown\.window="([^"]+)"/)[1], ['$event', '$wire', 'mode', 'revealed', '$el']);

function press(key, tagName, revealed = false, extra = {}, available = true) {
    const calls = [];
    const target = { tagName, closest: selector => selector.split(', ').includes(tagName.toLowerCase()) };
    handler({ key, target, preventDefault: () => calls.push('prevent'), ...extra }, {
        reveal: () => calls.push('reveal'),
    }, 'classic', revealed, {
        querySelector(selector) {
            assert.equal(selector, `[data-srs-grade='${key}']:enabled`);
            return available ? { click: () => calls.push(Number(key)) } : null;
        },
    });
    return calls;
}

test('native controls keep keyboard activation and selection', () => {
    for (const tag of ['SELECT', 'BUTTON', 'A', 'INPUT', 'TEXTAREA', 'AUDIO']) {
        assert.deepEqual(press('Enter', tag), [], tag);
        assert.deepEqual(press(' ', tag), [], tag);
        assert.deepEqual(press('2', tag, true), [], tag);
    }
});

test('review shortcuts work without stealing browser commands or repeating grades', () => {
    assert.deepEqual(press('Enter', 'BODY'), ['prevent', 'reveal']);
    assert.deepEqual(press(' ', 'BODY'), ['prevent', 'reveal']);
    assert.deepEqual(press('3', 'BODY', true), ['prevent', 3]);
    assert.deepEqual(press('3', 'BODY', true, {}, false), []);
    for (const flag of ['ctrlKey', 'metaKey', 'altKey', 'shiftKey', 'isComposing', 'repeat', 'defaultPrevented']) {
        assert.deepEqual(press('3', 'BODY', true, { [flag]: true }), [], flag);
    }
});
