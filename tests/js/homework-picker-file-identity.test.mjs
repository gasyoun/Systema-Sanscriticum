import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/partials/homework.blade.php', import.meta.url), 'utf8');
const xData = blade.match(/x-data="(\{\n\s+files: \[\],[\s\S]*?\n {16}\})">/)?.[1];
const rowKey = blade.match(/x-for="\(file, index\) in files"\s+:key="([^"]+)"/)?.[1];
assert.ok(xData);
assert.ok(rowKey);
assert.match(blade, /x-on:change="add\(\$event.target\)"/);

class SyntheticDataTransfer {
    #files = [];
    items = { add: (file) => this.#files.push(file) };
    get files() { return this.#files.slice(); }
}

function picker() {
    const client = runInNewContext('(' + xData.replace(/\{\{[^\n]*?\}\}/g, '10') + ')', {
        DataTransfer: SyntheticDataTransfer,
    });
    client.limit = 10;
    client.maxFileBytes = 20;
    client.totalMaxBytes = 40;
    const input = { files: [] };
    return {
        client,
        input,
        choose(...files) {
            input.files = files;
            client.add(input);
        },
        rowKey(file) {
            return runInNewContext(rowKey, { file, fileKey: client.fileKey?.bind(client) });
        },
    };
}

function answer(text, lastModified, type = 'text/plain') {
    return new File([text], 'answers.txt', { type, lastModified });
}

test('two selected files of the same name and size can both be submitted', () => {
    const f = picker();
    const first = answer('first', 100);
    const second = answer('other', 200);
    assert.equal(first.size, second.size);

    f.choose(first);
    f.choose(second);

    assert.deepEqual(f.input.files, [first, second]);
    assert.deepEqual(Array.from(f.client.files), [first, second]);
    f.client.remove(1, f.input);
    assert.deepEqual(f.input.files, [first]);
    assert.deepEqual(Array.from(f.client.files), [first]);
});

test('metadata duplicates are still ignored and the row key distinguishes revisions', () => {
    const f = picker();
    const first = answer('first', 100);
    const copy = answer('first', 100);
    const revised = answer('other', 200);
    const changedType = answer('first', 100, 'application/octet-stream');

    f.choose(first, copy);
    assert.deepEqual(f.input.files, [first]);
    assert.equal(f.rowKey(first), f.rowKey(copy));
    assert.notEqual(f.rowKey(first), f.rowKey(revised));
    assert.notEqual(f.rowKey(first), f.rowKey(changedType));
});

test('different files still respect the existing total size limit', () => {
    const f = picker();
    const first = answer('first', 100);
    const second = answer('other', 200);
    f.client.totalMaxBytes = first.size;

    f.choose(first);
    f.choose(second);

    assert.deepEqual(f.input.files, [first]);
    assert.deepEqual(Array.from(f.client.oversize), [second]);
});
