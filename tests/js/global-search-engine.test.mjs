import assert from 'node:assert/strict';
import { test } from 'node:test';
import FullFuse from 'fuse.js';
import Fuse from 'fuse.js/basic';
import { boot } from '../../resources/js/global-search-engine.js';

const items = [
    { type: 'course', title: 'Йога и санскрит', url: '/k/yoga', hint: null },
    { type: 'article', title: 'Йога-сутры', url: '/s/sutras', hint: null },
    { type: 'teacher', title: 'Школа фонетики', url: '/prepodavately/phonetics', hint: null },
];

async function makeEngine(t) {
    const fuseSearch = t.mock.method(Fuse.prototype, 'search');
    t.mock.method(globalThis, 'fetch', async () => Response.json({ items }));
    const engine = await boot('/search/index-test.json');
    return { engine, fuseSearch };
}

test('repeating the same query reuses ranking and returns a fresh result list', async (t) => {
    const { engine, fuseSearch } = await makeEngine(t);
    const first = engine.search('йога');
    assert.deepEqual(first.map((item) => item.url).sort(), ['/k/yoga', '/s/sutras']);
    const expected = first.slice();
    first.pop();

    assert.deepEqual(engine.search('йога'), expected);
    assert.equal(fuseSearch.mock.callCount(), 1);
});

test('query and result limit both invalidate the one-entry cache', async (t) => {
    const { engine, fuseSearch } = await makeEngine(t);

    assert.equal(engine.search('йога', 1).length, 1);
    assert.equal(engine.search('йога').length, 2);
    assert.deepEqual(engine.search('фонетика').map((item) => item.url), ['/prepodavately/phonetics']);
    assert.equal(engine.search('йога').length, 2);
    assert.equal(fuseSearch.mock.callCount(), 4);
});

test('lightweight Fuse preserves full-build ranking for the plain-text queries we use', async (t) => {
    const corpus = [...items, { type: 'course', title: 'Чтение текстов', url: '/k/read', hint: 'Санскрит и фонетика' }];
    const baseline = new FullFuse(corpus, {
        threshold: 0.35,
        ignoreLocation: true,
        minMatchCharLength: 2,
        keys: [
            { name: 'title', weight: 0.75 },
            { name: 'hint', weight: 0.25 },
        ],
    });
    t.mock.method(globalThis, 'fetch', async () => Response.json({ items: corpus }));
    const engine = await boot('/search/index-test.json');

    for (const query of ['йога', 'йга', 'санскрит', 'фонетика', 'нет совпадений']) {
        assert.deepEqual(engine.search(query, 2), baseline.search(query, { limit: 2 }).map((hit) => hit.item));
    }
});
