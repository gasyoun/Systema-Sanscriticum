import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const match = '../../public/lila/match/';
const catalog = readFileSync(new URL(match + 'index.html', import.meta.url), 'utf8');
const exercise = readFileSync(new URL(match + 'iast-cyrillic/index.html', import.meta.url), 'utf8');

test('a direct IAST/Cyrillic visit has a native return to the matching catalog', () => {
    const direct = new URL('https://lila.test/lila/match/iast-cyrillic/');
    const back = exercise.match(/<a class="catalog-back" href="([^"]+)">[\s\S]*?Упражнения на пары<\/a>/u);
    assert.ok(back, 'the return link must exist without JavaScript');
    assert.ok(back.index < exercise.indexOf('<div id="locale-toggle">'));
    const destination = new URL(back[1], direct);
    assert.equal(destination.href, 'https://lila.test/lila/match/');

    const forward = catalog.match(/<a class="card" href="(iast-cyrillic\/)">/);
    assert.ok(forward, 'the catalog still links to the same exercise');
    assert.equal(new URL(forward[1], destination).href, direct.href);
});
