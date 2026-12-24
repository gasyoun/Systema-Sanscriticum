import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const html = readFileSync(new URL('../../public/interactive/devanagari-de7107/index.html', import.meta.url), 'utf8');

test('the public devanagari guide explains how to continue without scripting', () => {
    const main = html.match(/<main id="main">([\s\S]*?)<\/main>/u)?.[1] ?? '';
    const fallback = main.match(/<noscript>([\s\S]*?)<\/noscript>/u)?.[1];

    assert.ok(fallback, 'The guide main must not be blank with JavaScript disabled');
    assert.match(fallback, /Включите JavaScript/u);
    assert.match(fallback, /по деванагари, IAST или переводу/u);
    // The text guide is shared by the no-script and failed-script recovery paths.
    assert.match(main, /<a href="https:\/\/samskrtam\.ru\/faq\/learn\/devanagari\/">Как начать читать деванагари: текстовое руководство<\/a>/u);
    assert.doesNotMatch(fallback, /<(?:button|script)\b/u);
});

test('the interactive guide preserves its existing script order', () => {
    const scripts = [...html.matchAll(/<script src="([^"]+)"><\/script>/gu)].map(([, src]) => src);
    assert.deepEqual(scripts, ['scorm.js', 'data.js', 'app.js']);
});
