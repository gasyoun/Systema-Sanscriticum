import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/js/lesson-note-autosave.js', import.meta.url), 'utf8');

test('a saved session refresh makes retry after 419 use the fresh CSRF token', async () => {
    const listeners = {};
    const meta = { content: 'stale-token' };
    const window = {
        document: { querySelector: (selector) => selector === 'meta[name="csrf-token"]' ? meta : null },
        CsrfTokenRefresh: {
            async fetchToken() { return 'fresh-token'; },
            applyToken(token) { meta.content = token; return token; },
        },
        addEventListener(type, handler) { listeners[type] = handler; },
        fetch() { throw new Error('the injected fetch must be used'); },
    };
    runInNewContext(script, { window, URLSearchParams });

    const textarea = { defaultValue: 'server note', value: 'edited note', addEventListener() {} };
    const form = { addEventListener() {} };
    const status = {};
    const retry = {
        hidden: true,
        addEventListener() {},
        classList: { toggle(_name, hidden) { retry.hidden = hidden; } },
    };
    const usedTokens = [];
    const engine = window.LessonNoteAutosave.attach({
        textarea,
        form,
        statusEl: status,
        retryEl: retry,
        url: '/fixture/note',
        csrf: 'stale-token',
        fetchFn: async (_url, options) => {
            usedTokens.push(options.headers['X-CSRF-TOKEN']);
            if (usedTokens.length === 1) {
                return { ok: false, status: 419, redirected: false, json: async () => ({}) };
            }
            return { ok: true, status: 200, redirected: false, json: async () => ({ saved: true }) };
        },
    });

    await engine.save();

    assert.deepEqual(usedTokens, ['stale-token', 'fresh-token']);
    assert.equal(meta.content, 'fresh-token');
    assert.equal(textarea.value, 'edited note');
    assert.equal(engine.isDirty(), false);
    assert.equal(retry.hidden, true);
    assert.match(status.textContent, /^Сохранено ✓/);
});
