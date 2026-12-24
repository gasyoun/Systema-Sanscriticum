import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../resources/views/promo/blocks/reviews_block.blade.php', import.meta.url), 'utf8');
const start = source.indexOf('videoOpen: false,');
const end = source.indexOf('\n         }"', start);
assert.ok(start !== -1 && end > start);
const methods = source.slice(start, end);
const options = [
    { platform: 'youtube', embed: '/fixture-youtube' },
    { platform: 'rutube', embed: '/fixture-rutube' },
];

function fixture(cookie = '') {
    const calls = [];
    const queue = [];
    const document = { cookie };
    const close = { focus() { calls.push('close'); } };
    const trigger = { focus(opts) { calls.push(opts?.preventScroll ? 'trigger-prevent-scroll' : 'trigger'); } };
    const player = runInNewContext('({' + methods + '})', { document });
    player.$refs = { videoClose: close };
    player.$nextTick = callback => queue.push(callback);
    return {
        player, document, trigger, calls,
        flush() { while (queue.length) queue.shift()(); },
    };
}

test('direct review video opens focus on close and returns it to its original trigger', () => {
    const f = fixture('preferredVideoPlatform=%');
    f.player.open([options[0]], f.trigger);
    assert.equal(f.player.videoOpen, true);
    assert.equal(f.player.embedUrl, '/fixture-youtube');
    f.flush();
    assert.deepEqual(f.calls, ['close']);
    f.player.closeVideo();
    f.flush();
    assert.deepEqual(f.calls, ['close', 'trigger-prevent-scroll']);
    assert.equal(f.player.videoOpen, false);
    assert.equal(f.player.embedUrl, '');
    assert.equal(f.player.chooserOptions.length, 0);
    assert.equal(f.document.cookie, 'preferredVideoPlatform=%');
    f.player.closeVideo();
    f.flush();
    assert.equal(f.calls.length, 2);
});

test('chooser focus remains in the video surface after picking, then returns to trigger', () => {
    const f = fixture('preferredVideoPlatform=%');
    f.player.open(options, f.trigger);
    f.flush();
    assert.equal(f.player.chooserOptions.length, 2);
    assert.equal(f.player.embedUrl, '');
    assert.deepEqual(f.calls, ['close']);
    f.player.pick(options[1]);
    f.flush();
    assert.equal(f.player.embedUrl, '/fixture-rutube');
    assert.equal(f.player.chooserOptions.length, 0);
    assert.match(f.document.cookie, /^preferredVideoPlatform=rutube;/);
    assert.deepEqual(f.calls, ['close', 'close']);
    f.player.closeVideo();
    f.flush();
    assert.deepEqual(f.calls, ['close', 'close', 'trigger-prevent-scroll']);
});

test('saved preference still selects the same embed, empty options and closed escape do not move focus', () => {
    const f = fixture('preferredVideoPlatform=rutube');
    f.player.closeVideo();
    f.player.open([], f.trigger);
    f.flush();
    assert.deepEqual(f.calls, []);
    assert.equal(f.player.videoOpen, false);
    f.player.open(options, f.trigger);
    f.flush();
    assert.equal(f.player.embedUrl, '/fixture-rutube');
    assert.deepEqual(f.calls, ['close']);
    f.player.closeVideo();
    f.flush();
    assert.deepEqual(f.calls, ['close', 'trigger-prevent-scroll']);
    assert.equal(f.document.cookie, 'preferredVideoPlatform=rutube');
});
