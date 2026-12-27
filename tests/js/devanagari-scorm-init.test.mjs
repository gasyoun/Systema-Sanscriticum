import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/interactive/devanagari-de7107/scorm.js', import.meta.url), 'utf8');

function fixture({ initialize = 'true', status = 'not attempted', throwRead = false, hasApi = true } = {}) {
    const calls = { initialize: [], read: [], write: [] };
    const events = {};
    const documentEvents = {};
    const api = {
        LMSInitialize(value) {
            calls.initialize.push(value);
            // Simulate an adapter that treats repeat initialization as unsuccessful.
            return calls.initialize.length === 1 ? initialize : false;
        },
        LMSGetValue(key) {
            calls.read.push(key);
            if (throwRead) throw new Error('LMS status unavailable');
            return status;
        },
        LMSSetValue(key, value) {
            calls.write.push([key, value]);
            return 'true';
        },
    };
    const window = {
        addEventListener(type, handler) { events[type] = handler; },
    };
    window.parent = window;
    if (hasApi) window.API = api;
    const document = { addEventListener(type, handler) { documentEvents[type] = handler; } };
    const sandbox = { window, document };
    runInNewContext(script, sandbox);
    assert.equal(typeof documentEvents.DOMContentLoaded, 'function');
    documentEvents.DOMContentLoaded();
    assert.equal(typeof events.load, 'function');
    events.load();
    return { calls, scorm: sandbox.SCORM };
}

test('SCORM initializes exactly once for either string or Boolean success', () => {
    for (const initialize of [true, 'true']) {
        const { calls, scorm } = fixture({ initialize, status: 'completed' });
        assert.deepEqual(calls.initialize, ['']);
        assert.equal(scorm.available(), true);
        assert.deepEqual(calls.write, []);
    }
});

test('SCORM does not downgrade an existing or unknown LMS status on revisit', () => {
    for (const status of ['completed', 'passed', 'failed', 'incomplete', 'browsed', 'custom-status', null]) {
        const { calls, scorm } = fixture({ status });
        assert.equal(scorm.available(), true);
        assert.deepEqual(calls.read, ['cmi.core.lesson_status']);
        assert.deepEqual(calls.write, [], 'must preserve status: ' + status);
    }
});

test('SCORM marks only a new attempt as incomplete', () => {
    for (const status of ['', 'not attempted']) {
        const { calls, scorm } = fixture({ status });
        assert.equal(scorm.available(), true);
        assert.deepEqual(calls.write, [['cmi.core.lesson_status', 'incomplete']]);
    }
});

test('SCORM leaves unreadable status untouched but retains a successful session', () => {
    const { calls, scorm } = fixture({ throwRead: true, status: 'completed' });
    assert.equal(scorm.available(), true);
    assert.deepEqual(calls.read, ['cmi.core.lesson_status']);
    assert.deepEqual(calls.write, []);
});

test('SCORM refuses failed initialization and still works autonomously without an LMS API', () => {
    for (const options of [{ initialize: 'false' }, { initialize: false }, { hasApi: false }]) {
        const { calls, scorm } = fixture(options);
        assert.equal(scorm.available(), false);
        assert.deepEqual(calls.initialize, options.hasApi === false ? [] : ['', '']);
        assert.deepEqual(calls.read, []);
        assert.deepEqual(calls.write, []);
    }
});
