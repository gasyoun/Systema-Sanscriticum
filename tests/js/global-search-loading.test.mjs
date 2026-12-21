// Run from the project root: node --test tests/js/global-search-loading.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/partials/global-search.blade.php', import.meta.url), 'utf8');
const source = blade.match(/x-data="(\{[^"]+\})"/)?.[1];
assert.ok(source, 'Expected inline x-data in the global search partial');

function harness() {
    const calls = [];
    let loads = 0;
    let resolve, reject;
    const pending = new Promise((ok, fail) => { resolve = ok; reject = fail; });
    const window = { GlobalSearch: { load() { loads++; return pending; } } };
    const field = runInNewContext('(' + source + ')', { window });
    field.indexUrl = '/search/index.json';
    return {
        field,
        calls,
        loads: () => loads,
        search(text) { field.q = text; return field.lookup(); },
        fail: () => reject(new Error('offline')),
        ready: () => resolve({
            boot(url) {
                assert.equal(url, field.indexUrl);
                return { search(query, limit) { calls.push([query, limit]); return [{ title: query }]; } };
            },
        }),
    };
}

test('during a slow load, only the newest query reaches the engine', async () => {
    const h = harness();
    const first = h.search('са');
    const last = h.search('санскрит');
    h.ready();
    await Promise.all([first, last]);
    assert.equal(h.loads(), 1);
    assert.deepEqual(h.calls, [['санскрит', 5]]);
    assert.equal(h.field.results[0].title, 'санскрит');
    assert.equal(h.field.active, 0);
});

test('clearing the input cancels a pending lookup', async () => {
    const h = harness();
    const first = h.search('санскрит');
    await h.search('');
    h.ready();
    await first;
    assert.equal(h.calls.length, 0);
    assert.equal(h.field.open, false);
    assert.equal(h.field.active, -1);
});

test('typing during the debounce delay suppresses the obsolete result', async () => {
    const h = harness();
    const first = h.search('са');
    h.field.q = 'санскрит';
    h.ready();
    await first;
    assert.equal(h.calls.length, 0);
    await h.field.lookup();
    assert.deepEqual(h.calls, [['санскрит', 5]]);
    assert.equal(h.loads(), 1);
});

test('a failed index leaves the full search URL available without retries', async () => {
    const h = harness();
    const first = h.search('са');
    h.fail();
    await first;
    await h.search('satya');
    assert.equal(h.field.engineFailed, true);
    assert.equal(h.field.fullUrl(), '/poisk/satya');
    assert.equal(h.loads(), 1);
});

test('Escape dismisses results even if the index finishes later', async () => {
    const h = harness();
    const first = h.search('йога');
    h.field.onKeydown({ key: 'Escape' });
    h.ready();
    await first;
    assert.equal(h.calls.length, 0);
    assert.equal(h.field.open, false);
});
