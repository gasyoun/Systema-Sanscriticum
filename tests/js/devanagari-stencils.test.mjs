import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const path = 'public/libraries/devanagari-stencils.excalidrawlib';

test('the published stencil asset is a generated Excalidraw library, not a scene', () => {
    const source = readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
    const library = JSON.parse(source);
    assert.equal(library.type, 'excalidrawlib');
    assert.equal(library.version, 2);
    assert.ok(library.libraryItems.length > 0);

    const cwd = mkdtempSync(join(tmpdir(), 'devanagari-stencils-'));
    const generator = fileURLToPath(new URL('../../scripts/generate-devanagari-stencils.mjs', import.meta.url));
    try {
        execFileSync(process.execPath, [generator], { cwd });
        assert.equal(readFileSync(join(cwd, path), 'utf8'), source);
    } finally {
        rmSync(cwd, { force: true, recursive: true });
    }
});
