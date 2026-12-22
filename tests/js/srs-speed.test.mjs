import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { compileFunction } from 'node:vm';

const view = readFileSync('resources/views/livewire/srs-review.blade.php', 'utf8');
const clock = view.match(/wire:key="speed-clock-[^"]+"[^>]*?x-data="([^"]+)"/)[1];
const create = compileFunction('return (' + clock.replace('{{ (int) $speedSeconds }}', '10').replace('{{ (int) $card->id }}', '42') + ')',
    ['setInterval', 'clearInterval', '$wire', 'document']);

test('each speed card gets one countdown and leaving cancels it', t => {
    t.mock.timers.enable({ apis: ['setInterval'] });
    let calls = 0;
    const page = { hidden: false };
    const mount = () => create(setInterval, clearInterval, { speedTimeout(id) { assert.equal(id, 42); calls++; } }, page);
    for (const before of [0, 1]) {
        const card = mount();
        card.init();
        page.hidden = true;
        t.mock.timers.tick(10000);
        assert.equal(card.speedSeconds, 10);
        page.hidden = false;
        t.mock.timers.tick(9000);
        assert.equal(card.speedSeconds, 1);
        assert.equal(calls, before);
        t.mock.timers.tick(1000);
        assert.equal(calls, before + 1);
        t.mock.timers.tick(2000);
        assert.equal(calls, before + 1);
        card.destroy();
    }
    const last = mount();
    last.init();
    last.destroy();
    t.mock.timers.tick(15000);
    assert.equal(calls, 2);
});
