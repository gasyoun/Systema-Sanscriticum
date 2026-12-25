import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/shop/partials/faq.blade.php', import.meta.url), 'utf8');
const button = blade.match(/<button\b[^>]+data-analytics="faq-expand"[^>]*>/)?.[0];
const answer = blade.match(/<div\b[^>]+id="course-faq-answer-\{\{ \$i \}\}"[^>]*>/)?.[0];
const data = blade.match(/x-data="([^"]+)"/)?.[1];
assert.ok(button);
assert.ok(answer);
assert.ok(data);

function binding(markup, name, index) {
    const start = markup.indexOf(' ' + name + '="');
    assert.notEqual(start, -1, name);
    return markup.slice(start + name.length + 3).split('"', 1)[0].replaceAll('{{ $i }}', String(index));
}

test('the answers are visible when the FAQ renderer cannot initialize', () => {
    assert.match(button, /\sdisabled(?:\s|>)/);
    assert.equal(binding(button, 'aria-expanded', 0), 'true');
    assert.equal(binding(button, 'aria-controls', 0), binding(answer, 'id', 0));
    assert.doesNotMatch(answer, /\b(?:hidden(?=\s|>)|x-cloak\b|display\s*:\s*none\b)/);
});

test('with JavaScript, the FAQ still expands and collapses by button activation', () => {
    const state = runInNewContext('(' + data + ')');
    const activate = index => runInNewContext(binding(button, '@click', index), state);
    const expanded = index => runInNewContext(binding(button, ':aria-expanded', index), state);
    const shown = index => runInNewContext(binding(answer, 'x-show', index), state);
    if (/\sdisabled(?:\s|>)/.test(button)) {
        assert.equal(runInNewContext(binding(button, 'x-bind:disabled', 0), state), false);
    }

    assert.equal(expanded(0), 'false');
    assert.equal(shown(0), false);
    activate(0);
    assert.equal(expanded(0), 'true');
    assert.equal(shown(0), true);
    activate(1);
    assert.equal(shown(0), false);
    assert.equal(shown(1), true);
    activate(1);
    assert.equal(expanded(1), 'false');
    assert.equal(shown(1), false);
});
