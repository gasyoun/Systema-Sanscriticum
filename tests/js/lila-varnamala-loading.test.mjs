import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const page = readFileSync(new URL('../../public/lila/varnamala/pilot/index.html', import.meta.url), 'utf8');
const data = readFileSync(new URL('../../public/lila/varnamala/data.js', import.meta.url), 'utf8');

test('the optional Rive runtime cannot block parsing the exercise page', () => {
    const runtime = page.match(/<script\b[^>]*\bsrc="[^"]*\/rive\.js"[^>]*>/i);
    assert.ok(runtime, 'the optional Rive script is still available');
    assert.match(runtime[0], /\sasync(?=\s|=|>)/i);
});

test('the pilot mounts immediately without a Rive runtime', () => {
    const bootstrap = page.match(/<script>([\s\S]*?)<\/script>/i);
    assert.ok(bootstrap);
    const app = {};
    const mounts = [];
    // Load the real data in the same browser-like global before the bootstrap.
    const bootstrapCode = [
        'window = globalThis;',
        data,
        'assert.equal(window.VARNAMALA_PILOT.aksaras.length, 10);',
        'assert.equal(window.rive, undefined);',
        bootstrap[1],
    ].join('\n');
    runInNewContext(bootstrapCode, {
        window: {},
        assert,
        document: {
            getElementById: id => id === 'app' ? app : new EventTarget(),
            querySelectorAll: () => [],
        },
        VarnamalaPilot: {
            mount(root, options) {
                mounts.push({ root, locale: options.locale });
                return null;
            },
        },
    });
    assert.deepEqual(mounts, [{ root: app, locale: 'ru' }]);
});
