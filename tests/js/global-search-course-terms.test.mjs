import assert from 'node:assert/strict';
import { test } from 'node:test';
import Fuse from 'fuse.js';

import { boot } from '../../resources/js/global-search-engine.js';

const course = (title, slug, hint) => ({ type: 'курс', title, url: '/k/' + slug, hint });
const article = (title, slug, hint) => ({ type: 'статья', title, url: '/s/' + slug, hint });
const teacher = 'Эдгар Лейтан';
const exactFirst = course('A. Синтаксис Лейтан', 'terms-exact-first', teacher);
const split = course('B. Синтаксис: учебная карточка', 'terms-split', teacher);
const exactLater = course('C. Синтаксис Лейтан', 'terms-exact-later', teacher);
const topicOnly = course('D. Синтаксис: другой автор', 'terms-topic-only', 'Другой преподаватель');
const teacherOnly = course('E. История языка', 'terms-teacher-only', teacher);
const directArticle = article('Синтаксис Лейтан', 'terms-article', null);
const fuzzyArticle = article('Синтаксс Лейтан', 'terms-fuzzy-article', null);
const landing = course('Синтаксис', 'terms-no-teacher', null);
const items = [exactFirst, split, exactLater, topicOnly, teacherOnly, directArticle, fuzzyArticle, landing];

function legacy(items, q, limit) {
    return new Fuse(items, {
        threshold: 0.35,
        ignoreLocation: true,
        minMatchCharLength: 2,
        getFn(item, path) {
            const value = Fuse.config.getFn(item, path);
            return typeof value === 'string' ? value.normalize('NFC') : value;
        },
        keys: [{ name: 'title', weight: 0.75 }, { name: 'hint', weight: 0.25 }],
    }).search(q.normalize('NFC'), { limit }).map(hit => hit.item);
}

async function engineFor(t, items) {
    t.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ items }) }));
    return boot('/synthetic-index.json');
}

test('course suggestions include the same topic and teacher combinations as full search', async (t) => {
    const engine = await engineFor(t, items);
    for (const q of [
        'синтаксис Лейтан', 'Лейтан синтаксис', 'СИНТАКСИС ЛЕЙТАН',
        'Лейтан синтаксис', 'синтаксис\u00a0  Лейтан',
    ]) {
        const results = engine.search(q);
        assert.ok(results.includes(split), q + ': matching split fields');
        assert.ok(results.includes(exactFirst), q + ': matching first course');
        assert.ok(results.includes(exactLater), q + ': matching later course');
        assert.equal(new Set(results).size, results.length, 'no duplicate result');
        assert.ok(results.length <= 5);
        assert.deepEqual(results.filter(item => [topicOnly, teacherOnly, landing].includes(item)), []);
    }
    const phraseResults = engine.search('синтаксис Лейтан');
    assert.ok(phraseResults.includes(directArticle), 'retain direct matches of other entity types');
    assert.deepEqual(phraseResults.filter(item => item !== split), legacy(items, 'синтаксис Лейтан', 5));
    assert.ok(phraseResults.includes(fuzzyArticle), 'retain fuzzy matches when space remains');
    assert.ok(phraseResults.indexOf(split) < phraseResults.indexOf(fuzzyArticle), 'exact combinations precede fuzzy-only matches');
});

test('ordinary and fuzzy-only queries preserve the previous ranking', async (t) => {
    const engine = await engineFor(t, items);
    for (const q of ['синтаксис', 'Лейтан', 'синтаксс', 'синтаксис Лейтанх', 'история языка', '0', '.']) {
        for (const limit of [0, 1, 5]) {
            assert.deepEqual(engine.search(q, limit), legacy(items, q, limit), q + ' limit ' + limit);
        }
    }
});

test('many exact multi-term course matches stay distinct and obey the requested limit', async (t) => {
    const many = Array.from({ length: 9 }, (_, i) => course(`Синтаксис — программа ${i}`, `course-${i}`, teacher));
    const engine = await engineFor(t, [...many, topicOnly, teacherOnly]);
    for (const limit of [0, 1, 3, 5, 9]) {
        const results = engine.search('Лейтан синтаксис', limit);
        assert.equal(results.length, limit);
        assert.equal(new Set(results).size, limit);
        assert.ok(results.every(item => many.includes(item)));
    }
});
