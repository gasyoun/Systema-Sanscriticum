import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/partials/favorites-card.blade.php', import.meta.url), 'utf8');
const data = blade.match(/x-data="([\s\S]*?)"/);
assert.ok(data);

test('favorite removal is scoped and leaves focus on a surviving target', () => {
    const rows = [];
    let removed = false;
    const document = { activeElement: null };
    const main = {
        hasAttribute: () => false,
        setAttribute(name, value) { assert.equal(name, 'tabindex'); assert.equal(value, '-1'); },
        focus() { document.activeElement = main; },
    };
    const root = {
        contains: row => rows.includes(row),
        querySelector: () => rows[0] ?? null,
        closest: () => main,
        remove() { removed = true; },
    };
    function row(inCard = true) {
        const button = {
            closest: () => entry,
            focus() { document.activeElement = button; },
        };
        const entry = {
            button,
            contains: item => item === button,
            querySelector: () => button,
            remove() {
                assert.ok(inCard, 'outside row must never be removed');
                rows.splice(rows.indexOf(entry), 1);
            },
        };
        if (inCard) rows.push(entry);
        return entry;
    }
    const first = row();
    const second = row();
    const outside = row(false);
    const handler = runInNewContext('(' + data[1] + ')', { document });
    handler.$root = root;
    handler.remove({ target: outside.button });
    assert.equal(rows.length, 2);
    first.button.focus();
    handler.remove({ target: first.button });
    assert.equal(rows.length, 1);
    assert.equal(removed, false);
    assert.equal(document.activeElement, second.button);
    handler.remove({ target: second.button });
    assert.equal(rows.length, 0);
    assert.equal(removed, true);
    assert.equal(document.activeElement, main);
});
