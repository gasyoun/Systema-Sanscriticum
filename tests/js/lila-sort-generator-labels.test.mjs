import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/lila/sort/generator/index.html', import.meta.url), 'utf8');
const script = source.slice(source.indexOf('<script>\n') + '<script>\n'.length, source.lastIndexOf('</script>'));

test('dynamic sorting groups have unique associated labels after adding and removing cards', () => {
    const cards = [];
    const elements = new Map();
    const groups = {
        querySelectorAll: () => cards,
        appendChild: card => cards.push(card),
    };
    elements.set('groups', groups);
    const element = id => {
        if (!elements.has(id)) elements.set(id, {
            handlers: {},
            addEventListener(type, handler) { this.handlers[type] = handler; },
        });
        return elements.get(id);
    };
    const document = {
        getElementById: element,
        createElement(tag) {
            assert.equal(tag, 'div');
            const attrs = new Map();
            const card = {
                querySelector(selector) {
                    if (!attrs.has(selector)) attrs.set(selector, {
                        handlers: {},
                        addEventListener(type, handler) { this.handlers[type] = handler; },
                    });
                    return attrs.get(selector);
                },
                remove() { cards.splice(cards.indexOf(this), 1); },
            };
            return card;
        },
    };
    runInNewContext(script, { document });
    function verify(count) {
        assert.equal(cards.length, count);
        const ids = new Set();
        for (const card of cards) {
            const labels = [...card.innerHTML.matchAll(/<label for="([^"]+)">([^<]+)<\/label>/g)];
            assert.equal(labels.length, 3);
            assert.deepEqual(labels.map((label) => label[2]), [
                'Название группы', 'Подзаголовок (необязательно)', 'Элементы (по одному в строке)',
            ]);
            for (const [, id] of labels) {
                assert.match(card.innerHTML, new RegExp('<(?:input|textarea)\\b[^>]*\\bid="' + id + '"'));
                assert.equal(ids.has(id), false, 'duplicate id ' + id);
                ids.add(id);
            }
        }
        assert.equal(ids.size, count * 3);
    }
    verify(2);
    element('add-group').handlers.click();
    verify(3);
    cards[0].querySelector('.remove').handlers.click();
    verify(2);
    element('add-group').handlers.click();
    verify(3);
});
