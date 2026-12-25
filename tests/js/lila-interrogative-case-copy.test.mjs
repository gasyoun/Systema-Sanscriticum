import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const read = path => readFileSync(new URL('../../public/lila/cloze/' + path, import.meta.url), 'utf8');
const pack = read('interrogative-accusative/index.html');
const catalogue = read('index.html');
const script = [...pack.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)?.[1];
assert.ok(script);

let config;
const window = { ClozeExercise: { mount(_root, data) { config = data; } } };
runInNewContext(script, { window, ClozeExercise: window.ClozeExercise, document: { getElementById: () => ({}) } });

test('the published exercise explains both cases used in its answers', () => {
    const blanks = config.segments.filter(segment => typeof segment === 'object');
    assert.equal(blanks.length, 16);
    const answers = blanks.map(blank => blank.options[blank.answer]);
    assert.deepEqual(Array.from(answers.slice(-4)), ['कः', 'कम्', 'का', 'काम्']);

    assert.match(config.task, /подлежащее вопросительным местоимением в именительном падеже/);
    assert.match(config.task, /прямое дополнение — в винительном/);
    assert.match(pack, /<h1>Вопросительные местоимения: номинатив и аккузатив<\/h1>/);
    assert.match(pack, /именительном \(номинативе\) и винительном \(аккузативе\)/);
});

test('the catalogue describes the same two cases at the existing exercise link', () => {
    const card = catalogue.match(/<a class="card" href="interrogative-accusative\/">([\s\S]*?)<\/a>/)?.[1];
    assert.ok(card);
    assert.match(card, /номинатив и аккузатив/);
    assert.match(card, /подлежащее и дополнение.*именительном и винительном падежах/);
});
