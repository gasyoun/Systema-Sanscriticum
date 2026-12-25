import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/js/lesson-note-autosave.js', import.meta.url), 'utf8');

function fixture(responses, currentAtAttach = 'synthetic original', serverAtAttach = 'synthetic original') {
    const listeners = {};
    const window = { addEventListener(type, handler) { listeners[type] = handler; } };
    runInNewContext(script, { window, URLSearchParams });
    const textarea = { defaultValue: serverAtAttach, value: currentAtAttach, addEventListener() {} };
    const form = { addEventListener() {} };
    const status = {};
    const retry = {
        hidden: true,
        addEventListener() {},
        classList: { toggle(_name, hidden) { retry.hidden = hidden; } },
    };
    const calls = [];
    let jsonReads = 0;
    const engine = window.LessonNoteAutosave.attach({
        textarea, form, statusEl: status, retryEl: retry,
        url: '/fixture/note', csrf: 'synthetic-csrf',
        fetchFn: async (url, options) => {
            assert.equal(url, '/fixture/note');
            assert.equal(options.method, 'POST');
            calls.push(new URLSearchParams(options.body).get('notes'));
            const next = responses.shift();
            assert.ok(next, 'no unscheduled synthetic request');
            return {
                ok: next.status >= 200 && next.status < 300,
                status: next.status,
                redirected: next.redirected ?? false,
                json: async () => {
                    jsonReads++;
                    if (next.invalidJson) throw new Error('synthetic HTML or invalid JSON');
                    return next.data;
                },
            };
        },
    });
    function navigationGuard() {
        let prevented = false;
        const event = { preventDefault() { prevented = true; } };
        listeners.beforeunload(event);
        return prevented;
    }
    textarea.value = 'synthetic edited note';
    return { textarea, engine, status, retry, calls, navigationGuard, jsonReads: () => jsonReads };
}

test('explicit JSON saved:true is the only acknowledged successful autosave', async () => {
    const f = fixture([{ status: 200, data: { saved: true } }]);
    await f.engine.save();
    assert.equal(f.engine.isDirty(), false);
    assert.equal(f.navigationGuard(), false);
    assert.equal(f.retry.hidden, true);
    assert.match(f.status.textContent, /^Сохранено ✓/);
    assert.deepEqual(f.calls, ['synthetic edited note']);
});

test('unexpected success responses keep the note dirty, retry visible and navigation guarded', async () => {
    for (const response of [
        { status: 200, redirected: true, data: { saved: true } },
        { status: 200, invalidJson: true },
        { status: 200, data: { saved: false } },
        { status: 200, data: {} },
        { status: 200, data: { saved: 'true' } },
        { status: 204, invalidJson: true },
    ]) {
        const f = fixture([response]);
        await f.engine.save();
        assert.equal(f.engine.isDirty(), true);
        assert.equal(f.navigationGuard(), true);
        assert.equal(f.retry.hidden, false);
        assert.match(f.status.textContent, /Не удалось сохранить/);
        assert.equal(f.textarea.value, 'synthetic edited note');
        assert.deepEqual(f.calls, ['synthetic edited note']);
        if (response.redirected) assert.equal(f.jsonReads(), 0);
    }
});

test('419 keeps the existing session error, note and retry behavior', async () => {
    const f = fixture([{ status: 419, data: { saved: true } }]);
    await f.engine.save();
    assert.equal(f.engine.isDirty(), true);
    assert.equal(f.navigationGuard(), true);
    assert.equal(f.retry.hidden, false);
    assert.match(f.status.textContent, /Сессия истекла/);
    assert.equal(f.textarea.value, 'synthetic edited note');
    assert.equal(f.jsonReads(), 0);
});

test('retry after false HTTP 200 success confirms the same note only after real ACK', async () => {
    const f = fixture([
        { status: 200, invalidJson: true },
        { status: 200, data: { saved: true } },
    ]);
    await f.engine.save();
    assert.equal(f.engine.isDirty(), true);
    await f.engine.save();
    assert.equal(f.engine.isDirty(), false);
    assert.equal(f.navigationGuard(), false);
    assert.equal(f.retry.hidden, true);
    assert.deepEqual(f.calls, ['synthetic edited note', 'synthetic edited note']);
});

for (const [label, original] of [['previous note', 'synthetic original'], ['empty note', '']]) {
    test('restored text is dirty until the server confirms the save: ' + label, async () => {
        const f = fixture([{ status: 200, data: { saved: true } }], 'synthetic edited note', original);
        assert.equal(f.engine.isDirty(), true);
        assert.equal(f.navigationGuard(), true);
        assert.match(f.status.textContent, /несохранённые изменения/);
        assert.deepEqual(f.calls, []);

        await f.engine.save();

        assert.deepEqual(f.calls, ['synthetic edited note']);
        assert.equal(f.engine.isDirty(), false);
        assert.equal(f.navigationGuard(), false);
    });
}
