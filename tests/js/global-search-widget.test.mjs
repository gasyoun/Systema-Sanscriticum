import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

// Exercise the real inline Alpine methods without a PHP server or Vite assets.
const template = await readFile(new URL('../../resources/views/partials/global-search.blade.php', import.meta.url), 'utf8');
const state = template.match(/^\s*x-data="([\s\S]*?)"\s+@keydown\.window=/m)?.[1];
assert.ok(state, 'Global search must declare an inline Alpine component');

function coldSearch() {
    let resolveEngine;
    let loads = 0;
    const loading = new Promise((resolve) => { resolveEngine = resolve; });
    const queries = [];
    const engine = {
        search(query) {
            queries.push(query);
            return [{ title: query }];
        },
    };
    const widget = runInNewContext('(' + state + ')', {
        window: {
            GlobalSearch: {
                async load() {
                    loads++;
                    return { boot: () => loading };
                },
            },
        },
    });
    widget.indexUrl = '/search/index-test.json';

    return { widget, queries, finish: () => resolveEngine(engine), loads: () => loads };
}

test('loading the index only once still searches the latest text', async () => {
    const { widget, queries, finish, loads } = coldSearch();
    widget.q = 'йога';
    const first = widget.lookup();
    widget.q = 'фонетика';
    const second = widget.lookup();
    finish();
    await Promise.all([first, second]);

    assert.equal(loads(), 1);
    assert.deepEqual(queries, ['фонетика']);
    assert.equal(widget.results[0].title, 'фонетика');
    assert.equal(widget.open, true);
});

test('clearing the field while the index loads does not open stale results', async () => {
    const { widget, queries, finish } = coldSearch();
    widget.q = 'йога';
    const first = widget.lookup();
    widget.q = '';
    finish();
    await first;

    assert.deepEqual(queries, []);
    assert.equal(widget.results.length, 0);
    assert.equal(widget.open, false);
    assert.equal(widget.active, -1);
});
