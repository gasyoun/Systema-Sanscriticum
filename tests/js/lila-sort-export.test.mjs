import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const generator = readFileSync(new URL('../../public/lila/sort/generator/index.html', import.meta.url), 'utf8');
const handlers = generator.slice(generator.indexOf('  // ---- export'), generator.indexOf('  function copyJson()'));
assert.ok(handlers.includes('function download()'));

async function exportDrill(brokenAsset) {
    const blobs = [];
    const downloads = [];
    const status = [];
    const fakeAssets = {
        '../engine.css': 'body { color: black; }',
        '../engine.js': 'window.SortExercise = { mount() {} };',
    };
    const download = runInNewContext(handlers + '\ndownload', {
        lastConfig: { task: 'Распределите слова.', groups: [] },
        esc: value => value,
        Blob,
        fetch: async url => new Response(
            url === brokenAsset ? 'Temporarily unavailable.' : fakeAssets[url],
            { status: url === brokenAsset ? 503 : 200 },
        ),
        URL: {
            createObjectURL(blob) { blobs.push(blob); return 'blob:fixture'; },
            revokeObjectURL() {},
        },
        document: {
            body: { appendChild() {} },
            createElement(tag) {
                assert.equal(tag, 'a');
                return { click() { downloads.push(this.download); }, remove() {} };
            },
        },
        setTimeout() {},
        setStatus(message, kind) { status.push({ message, kind }); },
    });
    download();
    await new Promise(resolve => setImmediate(resolve));
    return { blobs, downloads, status };
}

for (const asset of ['../engine.css', '../engine.js']) {
    test('a 503 loading ' + asset + ' does not create an offline file', async () => {
        const outcome = await exportDrill(asset);
        assert.deepEqual(outcome.downloads, []);
        assert.deepEqual(outcome.blobs, []);
        assert.equal(outcome.status.at(-1)?.kind, 'err');
        assert.match(outcome.status.at(-1)?.message, /попробуйте ещё раз/i);
    });
}

test('successful offline export includes both assets in a single HTML file', async () => {
    const outcome = await exportDrill();
    assert.deepEqual(outcome.downloads, ['sort-drill.html']);
    assert.equal(outcome.status.at(-1)?.kind, 'ok');
    assert.equal(outcome.blobs.length, 1);
    const html = await outcome.blobs[0].text();
    assert.match(html, /body \{ color: black; \}/);
    assert.match(html, /window\.SortExercise/);
    assert.match(html, /Распределите слова\./);
});
