import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/js/lesson-ai.js', import.meta.url), 'utf8');

function fixture(behavior) {
    let time = 0;
    let sequence = 0;
    let fetches = 0;
    const timers = new Map();
    const window = {};
    const fetch = (url, options) => {
        assert.equal(url, '/fixture/poll/synthetic-token');
        assert.equal(options?.method ?? 'GET', 'GET');
        assert.equal(options?.body, undefined);
        fetches++;
        if (behavior === 'network' || (behavior === 'recover' && fetches === 1)) {
            return Promise.reject(new Error('synthetic network loss'));
        }
        if (behavior === 'json') {
            return Promise.resolve({ json: () => Promise.reject(new Error('synthetic bad JSON')) });
        }
        if (behavior === 'recover') {
            return Promise.resolve({ json: () => Promise.resolve({ status: 'done', html: 'fixture' }) });
        }
        return Promise.resolve({ json: () => Promise.resolve({ status: 'pending' }) });
    };
    runInNewContext(script, {
        window, fetch,
        Date: { now: () => time },
        setTimeout(fn, delay) {
            timers.set(++sequence, { fn, at: time + delay });
            return sequence;
        },
        clearTimeout(id) { timers.delete(id); },
    });
    const component = window.lessonAi({ url: '/fixture/poll' });
    component.$nextTick = () => {};
    component.state = 'loading';
    component._run = 1;
    // Poll directly, deliberately never invoke start() or any POST action.
    component.poll('summary', 'synthetic-token', 1, time);
    async function step() {
        if (!timers.size) return false;
        const [id, entry] = timers.entries().next().value;
        timers.delete(id);
        time = entry.at;
        entry.fn();
        for (let i = 0; i < 8; i++) await Promise.resolve();
        return true;
    }
    return {
        component, step,
        snapshot: () => ({ time, fetches, remaining: timers.size }),
    };
}

for (const behavior of ['network', 'json', 'pending']) {
    test(behavior + ': poll timeout ends loading at its eight-minute deadline', async () => {
        const f = fixture(behavior);
        // Cap the harness even when the broken implementation retries forever.
        for (let i = 0; i < 200 && await f.step(); i++) {}
        assert.equal(f.component.state, 'error');
        assert.equal(f.component.errorText, 'Сократ отвечал слишком долго. Попробуйте ещё раз.');
        assert.deepEqual(f.snapshot(), { time: 480000, fetches: 191, remaining: 0 });
        assert.equal(await f.step(), false);
    });
}

test('poll recovers from a transient network failure before the deadline', async () => {
    const f = fixture('recover');
    assert.equal(await f.step(), true);
    assert.equal(f.component.state, 'loading');
    assert.equal(await f.step(), true);
    assert.equal(f.component.state, 'done');
    assert.equal(f.component.html, 'fixture');
    assert.deepEqual(f.snapshot(), { time: 5000, fetches: 2, remaining: 0 });
});

test('cancelling the scheduled poll leaves no request or timer', async () => {
    const f = fixture('pending');
    f.component.cancel();
    assert.equal(f.component.state, 'idle');
    assert.equal(await f.step(), false);
    assert.deepEqual(f.snapshot(), { time: 0, fetches: 0, remaining: 0 });
});
