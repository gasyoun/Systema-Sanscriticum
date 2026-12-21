import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const engine = readFileSync(new URL('../../public/lila/table/engine.js', import.meta.url), 'utf8');
const handlers = engine.slice(engine.indexOf('    function wireCard('), engine.indexOf('    function build('));

function node(classes = [], parent = null) {
    const listeners = new Map();
    const flags = new Set(classes);
    return {
        classList: {
            add: flag => flags.add(flag),
            contains: flag => flags.has(flag),
            remove: flag => flags.delete(flag),
        },
        setAttribute() {},
        addEventListener: (type, cb) => listeners.set(type, cb),
        key: key => listeners.get('keydown')({ key, preventDefault() {} }),
        click() {
            let bubbles = true;
            listeners.get('click')({ stopPropagation() { bubbles = false; } });
            if (bubbles && parent) parent.click();
        },
    };
}

test('clicking a placed table card selects it to move, rather than placing it again', () => {
    const from = node();
    const to = node();
    const placed = node(['placed'], from);
    const fresh = node();
    const fromSlot = { td: from, placed };
    const toSlot = { td: to, placed: null };
    const placements = [];
    const scope = {
        slots: [fromSlot, toSlot],
        selectedCard: null,
        clearMarks() {},
        deselectCard() {
            scope.selectedCard?.classList.remove('selected');
            scope.selectedCard = null;
        },
        placeInto(slot, card) {
            placements.push([slot, card]);
            scope.deselectCard();
        },
    };
    const wire = runInNewContext(handlers + '\n({ wireCard, wireSlot })', scope);
    wire.wireCard(placed);
    wire.wireCard(fresh);
    wire.wireSlot(fromSlot);
    wire.wireSlot(toSlot);

    placed.click();
    assert.equal(scope.selectedCard, placed);
    assert.deepEqual(placements, []);
    placed.key(' ');
    assert.equal(scope.selectedCard, null);
    placed.key('Enter');
    assert.equal(scope.selectedCard, placed);
    to.click();
    assert.deepEqual(placements, [[toSlot, placed]]);

    // An occupied target remains a valid placement for a different selection.
    fresh.click();
    assert.equal(scope.selectedCard, fresh);
    placed.click();
    assert.deepEqual(placements, [[toSlot, placed], [fromSlot, fresh]]);
});
