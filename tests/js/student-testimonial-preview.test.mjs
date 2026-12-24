import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/testimonial-form.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>([\s\S]*?)<\/script>/);
assert.ok(script);

test('avatar and video replacement and clear release prior blob URLs', () => {
    const active = new Set();
    const revoked = [];
    let sequence = 0;
    const elements = {};
    for (const [name, max] of [['avatar', 5120], ['video', 102400]]) {
        const input = {
            name, dataset: { maxKb: String(max), tooBig: 'too big' },
            addEventListener(type, cb) { this[type] = cb; },
            files: [], value: '',
        };
        elements[name] = input;
        elements[name + '-preview'] = {
            classList: { toggle() {} },
            removeAttribute(key) { delete this[key]; },
        };
    }
    const errors = { avatar: {}, video: {} };
    elements['testimonial-form'] = {
        querySelector(selector) { return selector.includes('avatar') ? errors.avatar : errors.video; },
        addEventListener() {},
    };
    runInNewContext(script[1], {
        document: { getElementById: name => elements[name] },
        URL: {
            createObjectURL() { const url = 'blob:fixture-' + (++sequence); active.add(url); return url; },
            revokeObjectURL(url) { revoked.push(url); active.delete(url); },
        },
    });
    function select(name, size) {
        const input = elements[name];
        input.files = size === null ? [] : [{ size }];
        input.change();
    }
    select('avatar', 100);
    select('avatar', 200);
    select('avatar', 5120 * 1024 + 1);
    assert.equal(elements['avatar-preview'].src, undefined);
    assert.equal(errors.avatar.textContent, 'too big');
    select('video', 100);
    select('video', 200);
    select('video', null);
    assert.equal(elements['video-preview'].src, undefined);
    assert.equal(active.size, 0);
    assert.equal(sequence, 4);
    assert.deepEqual(revoked, ['blob:fixture-1', 'blob:fixture-2', 'blob:fixture-3', 'blob:fixture-4']);
});
