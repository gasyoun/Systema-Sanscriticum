import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/lesson-ai.js', import.meta.url), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

function fixture(responses) {
    const replies = [...responses];
    const timers = new Map();
    const calls = [];
    let timerId = 0;
    let now = 0;
    const window = {};
    runInNewContext(source, {
        window,
        Date: { now: () => now },
        setTimeout(fn) { const id = ++timerId; timers.set(id, fn); return id; },
        clearTimeout(id) { timers.delete(id); },
        fetch(url, options) {
            calls.push([url, options.method || 'GET']);
            assert.ok(replies.length, 'unexpected extra synthetic request');
            const reply = replies.shift();
            return Promise.resolve({ json: () => reply instanceof Error ? Promise.reject(reply) : Promise.resolve(reply) });
        },
        document: { querySelector: () => null },
    });
    const ai = window.lessonAi({ url: '/fixture', hasTranscript: true });
    ai.$nextTick = fn => fn();
    ai.$refs = {};
    return {
        ai, calls, timers,
        async pollOnce(advanceMs = 0) {
            now += advanceMs;
            assert.equal(timers.size, 1);
            const [id, fn] = timers.entries().next().value;
            timers.delete(id);
            fn();
            await flush();
        },
    };
}

for (const malformed of [
    {},
    { status: 'unexpected' },
    { status: 'pending' },
    { status: 'pending', token: 123 },
    { status: 'pending', token: '   ' },
]) {
    test('malformed initial reply stops loading: ' + JSON.stringify(malformed), async () => {
        const f = fixture([malformed]);
        f.ai.summary();
        await flush();
        assert.equal(f.ai.state, 'error');
        assert.match(f.ai.errorText, /неожиданном формате/u);
        assert.equal(f.timers.size, 0);
        assert.deepEqual(f.calls, [['/fixture', 'POST']]);
    });
}

for (const malformed of [{}, null]) {
    test('malformed poll reply stops loading: ' + JSON.stringify(malformed), async () => {
        const f = fixture([{ status: 'pending', token: 'fixture-token' }, malformed]);
        f.ai.summary();
        await flush();
        assert.equal(f.ai.state, 'loading');
        await f.pollOnce();
        assert.equal(f.ai.state, 'error');
        assert.ok(f.ai.errorText);
        assert.equal(f.timers.size, 0);
        assert.deepEqual(f.calls, [['/fixture', 'POST'], ['/fixture/fixture-token', 'GET']]);
    });
}

test('healthy direct and queued replies retain results without extra requests', async () => {
    const direct = fixture([{ status: 'done', md: 'fixture direct' }]);
    direct.ai.summary();
    await flush();
    assert.equal(direct.ai.state, 'done');
    assert.equal(direct.ai.md, 'fixture direct');
    assert.equal(direct.timers.size, 0);
    const queued = fixture([
        { status: 'pending', token: 'fixture-token' },
        { status: 'pending' },
        { status: 'done', md: 'fixture queued' },
    ]);
    queued.ai.summary();
    await flush();
    await queued.pollOnce();
    assert.equal(queued.ai.state, 'loading');
    await queued.pollOnce();
    assert.equal(queued.ai.state, 'done');
    assert.equal(queued.ai.md, 'fixture queued');
    assert.equal(queued.timers.size, 0);
    assert.deepEqual(queued.calls, [
        ['/fixture', 'POST'],
        ['/fixture/fixture-token', 'GET'],
        ['/fixture/fixture-token', 'GET'],
    ]);
    const offline = fixture([{ status: 'error', error: 'offline' }]);
    offline.ai.summary();
    await flush();
    assert.equal(offline.ai.state, 'error');
    assert.match(offline.ai.errorText, /сервер Сократа сейчас не отвечает/iu);
    assert.equal(offline.timers.size, 0);
});


test('transient poll JSON parse failure still retries and normal timeout stops polling', async () => {
    const transient = fixture([
        { status: 'pending', token: 'fixture-token' },
        new Error('synthetic invalid JSON'),
        { status: 'done', md: 'fixture recovered' },
    ]);
    transient.ai.summary();
    await flush();
    await transient.pollOnce();
    assert.equal(transient.ai.state, 'loading');
    await transient.pollOnce();
    assert.equal(transient.ai.state, 'done');
    assert.equal(transient.ai.md, 'fixture recovered');
    assert.equal(transient.timers.size, 0);
    assert.deepEqual(transient.calls, [['/fixture', 'POST'], ['/fixture/fixture-token', 'GET'], ['/fixture/fixture-token', 'GET']]);

    const timeout = fixture([{ status: 'pending', token: 'fixture-token' }]);
    timeout.ai.summary();
    await flush();
    await timeout.pollOnce(8 * 60 * 1000);
    assert.equal(timeout.ai.state, 'error');
    assert.match(timeout.ai.errorText, /слишком долго/u);
    assert.equal(timeout.timers.size, 0);
    assert.deepEqual(timeout.calls, [['/fixture', 'POST']]);
});
