import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const app = readFileSync(new URL('../../public/interactive/devanagari-de7107/app.js', import.meta.url), 'utf8');
const start = app.indexOf('var LS_KEY =');
const end = app.indexOf('/* ---------- роутер', start);
assert.ok(start >= 0 && end > start);
const persistence = app.slice(start, end);

const localFixture = { modules: { local: { done: true } }, scores: { fixture: 30 }, hw: {}, final: null };
const remoteFixture = { modules: { remote: { done: true } }, scores: { fixture: 60 }, hw: {}, final: null };

function fixture({ storage = 'empty', scorm = 'absent' } = {}) {
    const calls = { read: 0, localWrites: [], suspendReads: 0, suspendWrites: [], locations: [] };
    const sandbox = { location: { hash: '#/m/5' } };
    if (storage !== 'absent') {
        sandbox.localStorage = {
            getItem(key) {
                assert.equal(key, 'devanagari-course-v1');
                calls.read++;
                if (storage === 'blocked') throw new Error('synthetic denied storage');
                return storage === 'valid' ? JSON.stringify(localFixture) : null;
            },
            setItem(key, value) {
                assert.equal(key, 'devanagari-course-v1');
                calls.localWrites.push(JSON.parse(value));
                if (storage === 'blocked') throw new Error('synthetic denied storage');
            },
        };
    }
    if (scorm === 'available') {
        sandbox.SCORM = {
            available: () => true,
            getSuspend() { calls.suspendReads++; return JSON.stringify(remoteFixture); },
            setSuspend(value) { calls.suspendWrites.push(JSON.parse(value)); },
            setLocation(value) { calls.locations.push(value); },
        };
    } else if (scorm === 'unavailable') {
        sandbox.SCORM = { available: () => false };
    } else if (scorm === 'partial') {
        sandbox.SCORM = {};
    }

    const api = runInNewContext(persistence + '\n({loadState,saveState,get:()=>state})', sandbox);
    return { api, calls, state: () => JSON.parse(JSON.stringify(api.get())) };
}

test('course startup and in-memory study remain usable when browser storage is blocked or SCORM is absent', () => {
    for (const storage of ['blocked', 'empty', 'absent']) {
        for (const scorm of ['absent', 'partial', 'unavailable']) {
            const f = fixture({ storage, scorm });
            f.api.loadState();
            assert.deepEqual(f.state().modules, {});
            f.api.saveState();
            assert.equal(f.calls.read, storage === 'absent' ? 0 : 1);
            assert.equal(f.calls.suspendReads, 0);
            assert.deepEqual(f.calls.suspendWrites, []);
            assert.deepEqual(f.calls.locations, []);
        }
    }
});

test('valid local state retains priority over synthetic SCORM fallback and both save targets stay intact', () => {
    const f = fixture({ storage: 'valid', scorm: 'available' });
    f.api.loadState();
    assert.deepEqual(f.state(), localFixture);
    assert.equal(f.calls.read, 1);
    assert.equal(f.calls.suspendReads, 0);
    f.api.saveState();
    assert.deepEqual(f.calls.localWrites, [localFixture]);
    assert.deepEqual(f.calls.suspendWrites, [localFixture]);
    assert.deepEqual(f.calls.locations, ['#/m/5']);
});

test('empty or inaccessible local storage can recover a synthetic available LMS state', () => {
    for (const storage of ['empty', 'blocked', 'absent']) {
        const f = fixture({ storage, scorm: 'available' });
        f.api.loadState();
        assert.deepEqual(f.state(), remoteFixture);
        assert.equal(f.calls.suspendReads, 1);
        assert.equal(f.calls.read, storage === 'absent' ? 0 : 1);
        f.api.saveState();
        assert.deepEqual(f.calls.suspendWrites, [remoteFixture]);
        assert.deepEqual(f.calls.locations, ['#/m/5']);
        assert.deepEqual(f.state(), remoteFixture);
    }
});

test('the final reporting path also uses the optional SCORM guard', () => {
    assert.match(app, /if \(scormAvailable\(\)\) \{\s*SCORM\.reportScore\(state\.final\.best\)/);
    assert.equal((app.match(/SCORM\.available\(\)/g) || []).length, 1);
});
