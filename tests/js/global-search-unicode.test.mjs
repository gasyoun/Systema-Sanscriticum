import assert from 'node:assert/strict';
import { test } from 'node:test';
import Fuse from 'fuse.js';

import { boot } from '../../resources/js/global-search-engine.js';

test('global search treats canonical Unicode forms identically without changing original results', async (t) => {
    const titles = ['śrī', 'Śiva', 'Pāṇini', 'Kṛṣṇa', 'guṇa', 'ṛṣi', 'ātmā', 'aiśvarya', '瑜伽', 'सँस्कृत', 'Санскрит', 'śīrṣa', 'sri', 'śṛṇu', 'क्षेत्र'];
    const items = titles.map((title, i) => ({ type: 'курс', title, url: '/synthetic-' + i, hint: null }));
    let payload = { items };
    t.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => payload }));

    const engine = await boot('/synthetic-index.json');
    const baseline = new Fuse(items, {
        threshold: 0.35,
        ignoreLocation: true,
        minMatchCharLength: 2,
        keys: [
            { name: 'title', weight: 0.75 },
            { name: 'hint', weight: 0.25 },
        ],
    });

    for (const title of titles) {
        const nfc = title.normalize('NFC');
        const nfd = title.normalize('NFD');
        const expected = baseline.search(nfc, { limit: 5 }).map(hit => hit.item);
        assert.ok(expected.length > 0, 'synthetic query should have a baseline match');
        assert.deepEqual(engine.search(nfc), expected);
        assert.deepEqual(engine.search(nfd), expected, 'decomposed query matches composed query: ' + title);
    }

    const decomposed = [
        { type: 'курс', title: 'Проверка', url: '/synthetic-hint', hint: 'Pāṇini'.normalize('NFD') },
        { type: 'курс', title: 'Kṛṣṇa'.normalize('NFD'), url: '/synthetic-title', hint: null },
    ];
    payload = { items: decomposed };
    const decomposedEngine = await boot('/synthetic-decomposed-index.json');
    for (const [query, original] of [['Pāṇini', decomposed[0]], ['Kṛṣṇa', decomposed[1]]]) {
        assert.equal(decomposedEngine.search(query)[0], original);
        assert.equal(decomposedEngine.search(query.normalize('NFD'))[0], original);
    }
});
