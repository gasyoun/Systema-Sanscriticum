import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/lesson-note-autosave.js', import.meta.url), 'utf8');

function fixture() {
    const sandbox = {};
    runInNewContext(source, sandbox);
    let text = 'synthetic original';
    let seq = 0;
    const pending = [];
    const calls = [];
    const statuses = [];
    const timers = new Map();
    const engine = sandbox.LessonNoteAutosave.createEngine({
        getText: () => text,
        send(snapshot) {
            calls.push(snapshot);
            return new Promise((resolve, reject) => pending.push({ resolve, reject }));
        },
        onStatus: (status) => statuses.push(status),
        setTimeoutFn(fn) { timers.set(++seq, fn); return seq; },
        clearTimeoutFn: (id) => timers.delete(id),
        nowFn: () => 1000,
    });
    return {
        engine, calls,
        type(value) { text = value; engine.input(); },
        current: () => text,
        tick() {
            const callbacks = [...timers.values()];
            timers.clear();
            callbacks.forEach((fn) => fn());
        },
        fail(kind) {
            const next = pending.shift();
            if (kind === 'network') next.reject(new Error('synthetic response lost'));
            else next.resolve({ ok: false, status: 200 });
        },
        ack: () => pending.shift().resolve({ ok: true, status: 200 }),
        status: () => statuses.at(-1),
    };
}

for (const kind of ['network', 'unconfirmed-200']) {
    test(kind + ': an undone in-flight write remains dirty until original text is acknowledged', async () => {
        const f = fixture();
        f.type('synthetic edit');
        const request = f.engine.save();
        f.type('synthetic original');
        f.tick(); // queue undo while the edit is still in flight
        assert.equal(f.engine.isDirty(), true);
        f.fail(kind);
        await request;

        assert.equal(f.current(), 'synthetic original');
        assert.equal(f.engine.isDirty(), true);
        assert.equal(f.status().dirty, true);
        assert.equal(f.status().state, 'error');
        assert.deepEqual(f.calls, ['synthetic edit'], 'no automatic retry after failure');

        const retry = f.engine.save();
        assert.equal(f.engine.isDirty(), true, 'guard remains until ACK, even if text equals previous saved baseline');
        assert.deepEqual(f.calls, ['synthetic edit', 'synthetic original']);
        f.ack();
        await retry;
        assert.equal(f.engine.isDirty(), false);
        assert.equal(f.status().state, 'saved');
    });
}

test('new input after uncertain write does not clear the obligation to confirm the previous baseline', async () => {
    const f = fixture();
    f.type('synthetic edit');
    const request = f.engine.save();
    f.fail('network');
    await request;
    f.type('synthetic original');
    assert.equal(f.engine.isDirty(), true);
    assert.equal(f.status().state, 'dirty');
    f.tick();
    assert.deepEqual(f.calls, ['synthetic edit', 'synthetic original']);
    assert.equal(f.status().state, 'saving');
    f.ack();
    for (let i = 0; i < 5; i++) await Promise.resolve();
    assert.equal(f.engine.isDirty(), false);
    assert.equal(f.status().state, 'saved');
});

test('returning to the already confirmed baseline without a write still requires no request', async () => {
    const f = fixture();
    f.type('synthetic edit');
    f.type('synthetic original');
    f.tick();
    assert.deepEqual(f.calls, []);
    assert.equal(f.engine.isDirty(), false);
    assert.equal(f.status().state, 'saved');
});
