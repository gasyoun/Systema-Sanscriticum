import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
const source = readFileSync(new URL('../../resources/views/promo/blocks/reviews_block.blade.php', import.meta.url), 'utf8');
const start = source.indexOf("cookieName: 'preferredVideoPlatform'");
const end = source.indexOf('            closeVideo()', start);
assert.ok(start !== -1 && end > start);
const methods = source.slice(start, end);
assert.ok(methods.includes('open(options, trigger = null)'));
const options = [
    { platform: 'youtube', embed: '/synthetic-youtube' },
    { platform: 'rutube', embed: '/synthetic-rutube' },
    { platform: 'vk', embed: '/synthetic-vk' },
];

for (const [label, cookie, expected] of [
    ['missing', '', ''],
    ['unrelated', 'other=abc', ''],
    ['youtube', 'preferredVideoPlatform=youtube', '/synthetic-youtube'],
    ['rutube', 'other=x; preferredVideoPlatform=rutube', '/synthetic-rutube'],
    ['vk', 'preferredVideoPlatform=vk', '/synthetic-vk'],
    ['encoded', 'preferredVideoPlatform=%79outube', '/synthetic-youtube'],
    ['unknown', 'preferredVideoPlatform=unknown', ''],
    ['invalid percent', 'preferredVideoPlatform=%', ''],
    ['invalid UTF-8 percent', 'preferredVideoPlatform=%E0%A4%A', ''],
]) {
    test('review player: ' + label, () => {
        const document = { cookie };
        const player = runInNewContext('({ videoOpen: false, embedUrl: "", chooserOptions: [], ' + methods + '})', { document });
        player.open(options);
        assert.equal(player.videoOpen, true);
        assert.equal(player.embedUrl, expected);
        assert.equal(player.chooserOptions.length, expected ? 0 : options.length);
        assert.equal(document.cookie, cookie);
    });
}

test('single-platform reviews bypass saved preference parsing', () => {
    const player = runInNewContext('({ videoOpen: false, embedUrl: "", chooserOptions: [], ' + methods + '})',
        { document: { cookie: 'preferredVideoPlatform=%' } });
    player.open([options[0]]);
    assert.equal(player.videoOpen, true);
    assert.equal(player.embedUrl, '/synthetic-youtube');
});

test('unavailable cookie reads leave the player chooser usable', () => {
    const document = { get cookie() { throw new DOMException('Unavailable', 'SecurityError'); } };
    const player = runInNewContext('({ videoOpen: false, embedUrl: "", chooserOptions: [], ' + methods + '})', { document });

    player.open(options);
    assert.equal(player.videoOpen, true);
    assert.equal(player.embedUrl, '');
    assert.equal(player.chooserOptions.length, options.length);
});

test('unavailable cookie writes do not block the selected video', () => {
    let attempted = 0;
    const document = {
        get cookie() { return ''; },
        set cookie(value) {
            assert.match(value, /^preferredVideoPlatform=youtube;/);
            attempted++;
            throw new DOMException('Unavailable', 'SecurityError');
        },
    };
    const player = runInNewContext('({ videoOpen: false, embedUrl: "", chooserOptions: [], ' + methods + '})', { document });

    player.open(options);
    player.pick(options[0]);
    assert.equal(attempted, 1);
    assert.equal(player.videoOpen, true);
    assert.equal(player.embedUrl, options[0].embed);
    assert.equal(player.chooserOptions.length, 0);
});
