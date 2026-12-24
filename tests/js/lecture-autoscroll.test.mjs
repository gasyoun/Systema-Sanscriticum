import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const paths = [
    'lecture-ui/templates/template.html.j2',
    'public/lectures/sakralnaia-geografiia-indii-1-040326/index.html',
    'public/lectures/sakralnaia-geografiia-indii-1-040326-2/index.html',
];

function scenario(source, initial, max) {
    const start = source.indexOf('  var autoscrollActive = false;');
    const end = source.indexOf('  // ── Навигация по якорям', start);
    assert.ok(start >= 0 && end > start);
    const code = source.slice(start, end);
    let top = initial;
    const queue = new Map();
    let seq = 0;
    let active = false;
    const label = { textContent: '⏩ Авто' };
    const scroll = {
        scrollHeight: 100 + max,
        clientHeight: 100,
        get scrollTop() { return top; },
        set scrollTop(value) { top = Math.max(0, Math.min(max, value)); },
    };
    const button = {
        classList: {
            add(name) { assert.equal(name, 'active'); active = true; },
            remove(name) { assert.equal(name, 'active'); active = false; },
        },
        addEventListener(type, handler) {
            assert.equal(type, 'click');
            this.click = () => handler({ stopPropagation() {} });
        },
    };
    const schedule = (fn) => { queue.set(++seq, fn); return seq; };
    const cancel = (id) => queue.delete(id);
    new Function('getScrollEl', 'autoscrollBtn', 'autoscrollLbl',
        'requestAnimationFrame', 'cancelAnimationFrame', code)(
        () => scroll, button, label, schedule, cancel,
    );
    return {
        click: () => button.click(),
        tick() {
            if (!queue.size) return false;
            const [id, fn] = queue.entries().next().value;
            queue.delete(id);
            fn();
            return true;
        },
        snapshot: () => ({ top, active, pending: queue.size, label: label.textContent }),
    };
}

for (const path of paths) {
    const source = readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
    test(path + ': stops autoscroll at end, including short content', () => {
        for (const [initial, max] of [[0, 3], [3, 3], [0, 0]]) {
            const controller = scenario(source, initial, max);
            controller.click();
            for (let i = 0; i < 10 && controller.tick(); i++) {}
            assert.deepEqual(controller.snapshot(),
                { top: max, active: false, pending: 0, label: '⏩ Авто' });
        }
    });
    test(path + ': manual pause and restart before end', () => {
        const controller = scenario(source, 0, 3);
        controller.click();
        controller.tick();
        controller.click();
        assert.deepEqual(controller.snapshot(),
            { top: 1, active: false, pending: 0, label: '⏩ Авто' });
        controller.click();
        assert.equal(controller.snapshot().active, true);
        controller.tick();
        assert.equal(controller.snapshot().top, 2);
        controller.tick();
        assert.deepEqual(controller.snapshot(),
            { top: 3, active: false, pending: 0, label: '⏩ Авто' });
    });
}
