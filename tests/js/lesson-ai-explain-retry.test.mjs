import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/lesson-ai.js', import.meta.url), 'utf8');

function fixture() {
    const sandbox = { window: {} };
    runInNewContext(source, sandbox);
    const component = sandbox.window.lessonAi({ url: '/fixture' });
    const calls = [];
    component.start = function (task, body) {
        this.task = task;
        calls.push([task, body.text]);
    };
    return { component, calls };
}

test('explain retry replays exact submitted selection', () => {
    const { component: c, calls } = fixture();
    c.selection = 'synthetic first';
    c.pick = { show: true, text: 'synthetic first' };
    c.explainPicked();
    c.selection = 'synthetic second';
    c.retry();
    assert.deepEqual(calls, [
        ['explain', 'synthetic first'],
        ['explain', 'synthetic first'],
    ]);
    c.explain('  synthetic second  ');
    c.selection = 'synthetic third';
    c.retry();
    assert.deepEqual(calls.at(-1), ['explain', 'synthetic second']);
});

test('empty explain does not replace last valid submitted selection', () => {
    const { component: c, calls } = fixture();
    c.explain('synthetic remembered');
    c.selection = '';
    c.explain();
    assert.equal(calls.length, 1);
    c.selection = 'synthetic changed';
    c.retry();
    assert.deepEqual(calls.at(-1), ['explain', 'synthetic remembered']);
});

test('initial empty explain can retry with a new selection', () => {
    const { component: c, calls } = fixture();
    c.explain();
    assert.equal(calls.length, 0);
    c.selection = 'synthetic new';
    c.retry();
    assert.deepEqual(calls, [['explain', 'synthetic new']]);
});

test('non-explain retry still invokes its original action', () => {
    const { component: c, calls } = fixture();
    c.explain('synthetic excerpt');
    c.summary();
    c.retry();
    assert.deepEqual(calls.slice(1), [['summary', undefined], ['summary', undefined]]);
});
