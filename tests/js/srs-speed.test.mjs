import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { compileFunction } from 'node:vm';

const view = readFileSync('resources/views/livewire/srs-review.blade.php', 'utf8');
const clock = view.match(/wire:key="speed-clock-[^"]+"[^>]*?x-data="([^"]+)"/)[1];
const create = compileFunction('return (' + clock.replace('{{ (int) $speedSeconds }}', '10').replace('{{ (int) $card->id }}', '42') + ')',
    ['setInterval', 'clearInterval', '$wire', 'document']);

test('each speed card gets one countdown and leaving cancels it', () => {
    const active = new Set();
    function schedule(fn, delay) {
        assert.equal(delay, 1000);
        active.add(fn);
        return fn;
    }
    function tick(seconds) {
        for (let i = 0; i < seconds; i++) {
            for (const fn of [...active]) fn();
        }
    }
    let calls = 0;
    const page = { hidden: false };
    const mount = () => create(schedule, fn => active.delete(fn), { speedTimeout(id) { assert.equal(id, 42); calls++; } }, page);
    for (const before of [0, 1]) {
        const card = mount();
        card.init();
        page.hidden = true;
        tick(10);
        assert.equal(card.speedSeconds, 10);
        page.hidden = false;
        tick(9);
        assert.equal(card.speedSeconds, 1);
        assert.equal(calls, before);
        tick(1);
        assert.equal(calls, before + 1);
        tick(2);
        assert.equal(calls, before + 1);
        card.destroy();
    }
    const last = mount();
    last.init();
    last.destroy();
    tick(15);
    assert.equal(calls, 2);
});
