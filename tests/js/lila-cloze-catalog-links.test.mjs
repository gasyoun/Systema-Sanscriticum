import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const html = readFileSync(new URL('../../public/lila/cloze/index.html', import.meta.url), 'utf8');
const catalog = 'https://samskrte.ru/lila/cloze/';
const exercises = [
    'verb-fill/', 'interrogative-accusative/', 'demonstrative-pronouns/', 'root-rank/',
];

test('the cloze catalog offers a native return link to all exercises', () => {
    const back = html.match(/<a class="back" href="([^"]+)">([^<]+)<\/a>/);
    assert.ok(back, 'missing a return link for a direct visit to the catalog');
    assert.equal(back[1], '../');
    assert.equal(back[2], '← Все упражнения');
    assert.equal(new URL(back[1], catalog).pathname, '/lila/');
    assert.deepEqual([...html.matchAll(/<a\b[^>]*\bhref="([^"]+)"/g)].map(match => match[1]), [
        '../', ...exercises,
    ]);
});

test('all four cloze exercises keep their original destinations', () => {
    const cards = [...html.matchAll(/<a class="card" href="([^"]+)">/g)].map(match => match[1]);
    assert.deepEqual(cards, exercises);
});

test('verb-fill has a native return link on a direct visit', () => {
    const verb = readFileSync(new URL('../../public/lila/cloze/verb-fill/index.html', import.meta.url), 'utf8');
    const beforeHeading = verb.match(/<main>\s*([\s\S]*?)<h1>/)?.[1];
    const back = beforeHeading?.match(/<a class="catalog-back" href="([^"]+)">([^<]+)<\/a>/);
    assert.ok(back, 'missing a native catalog link before the direct-entry exercise heading');
    assert.equal(back[1], '../');
    assert.equal(back[2], '← К упражнениям с пропусками');
    assert.equal(new URL(back[1], new URL('verb-fill/', catalog)).pathname, '/lila/cloze/');
});
