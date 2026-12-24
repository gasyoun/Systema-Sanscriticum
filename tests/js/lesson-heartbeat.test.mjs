import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const asset = readFileSync(new URL('../../public/js/lesson-heartbeat.js', import.meta.url), 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));

function harness() {
    const sent = [];
    const responses = [];
    const events = {};
    let now = 0;
    let tick;
    const window = { addEventListener(name, fn) { events[name] = fn; } };
    runInNewContext(asset, {
        window,
        document: { hidden: false, querySelector: () => ({ getAttribute: () => 'test' }), addEventListener() {} },
        Date: { now: () => now },
        setInterval(fn, ms) { assert.equal(ms, 1000); tick = fn; },
        fetch(url, req) {
            assert.equal(url, '/api/heartbeat');
            sent.push(JSON.parse(req.body));
            return new Promise((resolve) => responses.push(resolve));
        },
    });
    const component = window.lessonHeartbeat({ lessonId: 7 });
    component.$el = { addEventListener() {} };
    component.init();
    return {
        component, sent,
        position(position) { events['lesson-video-tick']({ detail: { position, duration: 300 } }); },
        seconds(n) { for (let i = 0; i < n; i++) { now += 1000; tick(); } },
        async respond(ok, payload = { ok }) {
            responses.shift()({ ok, status: ok ? 200 : 503, json: async () => payload });
            await flush();
        },
    };
}

test('slow heartbeat sends each measured second once and retains later ticks', async () => {
    const h = harness();
    h.position(32);
    h.seconds(30);
    assert.deepEqual(h.sent.map(({ delta_seconds, position }) => [delta_seconds, position]), [[30, 32]]);

    h.position(40);
    h.seconds(3);
    assert.deepEqual(h.sent.map(({ delta_seconds, position }) => [delta_seconds, position]), [[30, 32]],
        'waiting for a response must not re-submit the same accumulated time');

    await h.respond(true);
    assert.equal(h.component.accumulatedSeconds, 3);
    h.seconds(27);
    assert.deepEqual(h.sent.map(({ delta_seconds, position }) => [delta_seconds, position]), [[30, 32], [30, 40]]);
    await h.respond(true);
    assert.equal(h.component.accumulatedSeconds, 0);
});

test('one retry holds the slot and failure leaves all time for the next tick', async () => {
    const h = harness();
    h.seconds(30);
    await h.respond(false);
    assert.equal(h.sent.length, 2);
    h.seconds(1);
    assert.equal(h.sent.length, 2);
    await h.respond(false);
    assert.equal(h.component.accumulatedSeconds, 31);
    h.seconds(1);
    assert.deepEqual(h.sent.map(({ delta_seconds }) => delta_seconds), [30, 30, 32]);
    await h.respond(true);
    assert.equal(h.component.accumulatedSeconds, 0);
});


test('a throttled acknowledgement does not discard seconds or trigger an immediate retry', async () => {
    const h = harness();
    h.seconds(30);
    h.seconds(31);
    assert.equal(h.sent.length, 1);
    await h.respond(true);
    assert.equal(h.component.accumulatedSeconds, 31);

    h.seconds(1);
    assert.deepEqual(h.sent.map(({ delta_seconds }) => delta_seconds), [30, 32]);
    await h.respond(true, { ok: true, throttled: true });
    assert.equal(h.component.accumulatedSeconds, 32, 'throttled means the server did not record the delta');
    assert.equal(h.sent.length, 2);

    h.position(72);
    h.seconds(29);
    assert.equal(h.sent.length, 2);
    h.seconds(1);
    assert.deepEqual(h.sent.map(({ delta_seconds, position }) => [delta_seconds, position]), [
        [30, undefined], [32, undefined], [62, 72],
    ]);
    await h.respond(true);
    assert.equal(h.component.accumulatedSeconds, 0);
});
