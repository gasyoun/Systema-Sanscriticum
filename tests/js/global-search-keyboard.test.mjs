import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import assert from 'node:assert/strict';
import test from 'node:test';

const template = readFileSync(new URL('../../resources/views/partials/global-search.blade.php', import.meta.url), 'utf8');
const data = template.match(/x-data="(\{[\s\S]*?\})"\s+@keydown/)[1];

for (const input of ['inputDesktop', 'inputMobile']) {
    const markup = template.match(new RegExp('<input[^>]*x-ref="' + input + '"[^>]*>'))?.[0];
    const handler = markup?.match(/@keydown="([^"]+)"/)?.[1];
    assert.ok(handler, input + ' must bind the real keyboard handler');
    assert.match(markup, /x-model="q"/);
    assert.match(markup, /@input\.debounce\.150ms="lookup\(\)"/);

    function setup() {
        const window = { location: { href: '' } };
        const state = runInNewContext('(' + data + ')', { window });
        state.mobileOpen = input === 'inputMobile';
        state.engine = {
            search: (q) => [0, 1].map((i) => ({ url: '/result/' + q + '/' + i })),
        };
        function key(name, overrides = {}) {
            let prevented = false;
            const event = { key: name, preventDefault: () => { prevented = true; }, ...overrides };
            runInNewContext('with (state) { ' + handler + ' }', { state, $event: event });
            return prevented;
        }
        return { state, key, location: window.location };
    }

    test(input + ': debounce gap rejects stale arrows and opens full current search on Enter', async () => {
        const { state, key, location } = setup();
        state.q = 'yoga';
        await state.lookup();
        state.q = 'veda';
        assert.equal(key('ArrowDown'), false);
        assert.equal(key('ArrowUp'), false);
        assert.equal(state.active, 0);
        assert.equal(key('Enter'), true);
        assert.equal(location.href, '/poisk/veda');

        await state.lookup();
        assert.equal(key('ArrowDown'), true);
        assert.equal(state.active, 1);
        assert.equal(key('ArrowUp'), true);
        assert.equal(state.active, 0);
        assert.equal(key('Enter'), true);
        assert.equal(location.href, '/result/veda/0');
    });

    test(input + ': quick clear and IME never navigate old results', async () => {
        const { state, key, location } = setup();
        state.q = 'yoga';
        await state.lookup();
        assert.equal(key('Enter', { isComposing: true }), false);
        assert.equal(key('ArrowDown', { keyCode: 229 }), false);
        assert.equal(state.active, 0);
        assert.equal(location.href, '');
        state.q = ' ';
        assert.equal(key('Enter'), true);
        assert.equal(location.href, '');
        await state.lookup();
        assert.equal(state.results.length, 0);
        assert.equal(state.resultsQuery, null);
    });
}

test('mobile search trigger is a native search link when Alpine is unavailable', () => {
    const trigger = template.match(/<a\b[^>]*\blg:hidden\b[^>]*aria-label="Поиск по сайту"[^>]*>/)?.[0];
    assert.ok(trigger, 'the mobile trigger must be a real link');
    assert.match(trigger, /\bhref="\/poisk"/);
    assert.doesNotMatch(trigger, /\bx-cloak\b/);
});

test('the mobile search link opens the overlay on a plain click and preserves native modified clicks', () => {
    const trigger = template.match(/<a\b[^>]*\blg:hidden\b[^>]*aria-label="Поиск по сайту"[^>]*>/)?.[0];
    const handler = trigger?.match(/@click="([^"]+)"/)?.[1];
    assert.ok(handler, 'the mobile link must bind the overlay opener');
    const window = { matchMedia: () => ({ matches: false }) };
    const state = runInNewContext('(' + data + ')', { window });
    let focusCount = 0;
    state.$refs = { inputMobile: { focus() { focusCount++; } } };
    state.$nextTick = fn => fn();

    function click(overrides = {}) {
        let prevented = false;
        const event = { preventDefault() { prevented = true; }, ...overrides };
        runInNewContext('with (state) { ' + handler + ' }', { state, $event: event });
        return prevented;
    }

    for (const modifier of ['altKey', 'ctrlKey', 'metaKey', 'shiftKey']) {
        assert.equal(click({ [modifier]: true }), false);
        assert.equal(state.mobileOpen, false);
        assert.equal(focusCount, 0);
    }
    assert.equal(click(), true);
    assert.equal(state.mobileOpen, true);
    assert.equal(focusCount, 1);
});
