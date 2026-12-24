import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../resources/views/promo/blocks/reviews_block.blade.php', import.meta.url), 'utf8');
const start = source.indexOf('lightboxOpen: false,');
const end = source.indexOf('// Видео:', start);
assert.ok(start >= 0 && end > start);

test('screenshot lightbox focuses close and restores the opener once', () => {
    const state = Function('return ({' + source.slice(start, end) + '})')();
    const focus = [];
    state.$refs = { lightboxClose: { focus() { focus.push('close'); } } };
    state.$nextTick = fn => fn();
    const opener = { focus() { focus.push('opener'); } };
    state.openLightbox('/fixture/screenshot.jpg', opener);
    assert.equal(state.lightboxOpen, true);
    assert.equal(state.lightboxMedia, '/fixture/screenshot.jpg');
    assert.deepEqual(focus, ['close']);
    state.closeLightbox();
    assert.equal(state.lightboxOpen, false);
    assert.equal(state.lightboxMedia, '');
    assert.equal(state.lightboxTrigger, null);
    assert.deepEqual(focus, ['close', 'opener']);
    state.closeLightbox();
    assert.deepEqual(focus, ['close', 'opener']);
});
