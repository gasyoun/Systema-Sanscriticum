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
            return client.add(input);
        },
        rowKey(file) {
            return runInNewContext(rowKey, { file, fileKey: client.fileKey?.bind(client) });
        },
    };
}

function answer(text, lastModified, type = 'text/plain') {
    return new File([text], 'answers.txt', { type, lastModified });
}

test('two selected files of the same name and size can both be submitted', async () => {
    const f = picker();
    const first = answer('first', 100);
    const second = answer('other', 200);
    assert.equal(first.size, second.size);

    await f.choose(first);
    await f.choose(second);

    assert.deepEqual(f.input.files, [first, second]);
    assert.deepEqual(Array.from(f.client.files), [first, second]);
    f.client.remove(1, f.input);
    assert.deepEqual(f.input.files, [first]);
    assert.deepEqual(Array.from(f.client.files), [first]);
});

test('same metadata only deduplicates files if their bytes also match', async () => {
    const f = picker();
    const first = answer('first', 100);
    const copy = answer('first', 100);
    const otherBytes = answer('other', 100);
    const revised = answer('other', 200);
    const otherType = answer('first', 100, 'application/octet-stream');

    await f.choose(first, copy);
    assert.deepEqual(f.input.files, [first]);
    await f.choose(otherBytes, revised, otherType);
    assert.deepEqual(f.input.files, [first, otherBytes, revised, otherType]);
    const keys = f.input.files.map(file => f.rowKey(file));
    assert.equal(new Set(keys).size, f.input.files.length);
    assert.ok(keys.every(key => key !== undefined));
    f.client.remove(0, f.input);
    assert.deepEqual(f.input.files.map(file => f.rowKey(file)), keys.slice(1));
});

test('different files still respect the existing total size limit', async () => {
    const f = picker();
    const first = answer('first', 100);
    const second = answer('other', 200);
    f.client.totalMaxBytes = first.size;

    await f.choose(first);
    await f.choose(second);

    assert.deepEqual(f.input.files, [first]);
    assert.deepEqual(Array.from(f.client.oversize), [second]);
});

test('file comparison includes later chunks', async () => {
    const f = picker();
    f.client.maxFileBytes = 500_000;
    f.client.totalMaxBytes = 1_000_000;
    const bytes = new Uint8Array(300_000);
    const first = answer(bytes, 100);
    const copy = answer(bytes, 100);
    bytes[bytes.length - 1] = 1;
    const other = answer(bytes, 100);

    await f.choose(first, copy, other);

    assert.deepEqual(f.input.files, [first, other]);
});

test('another selection is kept and form submission waits for pending comparison', async () => {
    const f = picker();
    const first = answer('first', 100);
    const second = answer('other', 100);
    const third = answer('later', 200);
    let finish;
    const read = new Promise(resolve => { finish = resolve; });
    const slice = first.slice.bind(first);
    first.slice = (...args) => ({
        arrayBuffer: async () => {
            await read;
            return slice(...args).arrayBuffer();
        },
    });
    await f.choose(first);
    const pending = f.choose(second);
    const after = f.choose(third);
    const whileReading = new Event('submit', { cancelable: true });

    try {
        assert.match(blade, /x-on:submit="guardSubmit\(\$event\)"/);
        assert.equal(f.client.picking, true);
        f.client.guardSubmit(whileReading);
        assert.equal(whileReading.defaultPrevented, true);
    } finally {
        finish();
        await Promise.all([pending, after]);
    }

    assert.deepEqual(f.input.files, [first, second, third]);
    assert.equal(f.client.picking, false);
    const ready = new Event('submit', { cancelable: true });
    f.client.guardSubmit(ready);
    assert.equal(ready.defaultPrevented, false);
});

test('if a byte comparison fails, the selected files are not silently dropped', async () => {
    const f = picker();
    const first = answer('first', 100);
    const second = answer('other', 100);
    second.slice = () => { throw Error('unreadable synthetic file'); };

    await f.choose(first, second);

    assert.deepEqual(f.input.files, [first, second]);
});

test('different file contents still respect the file count limit', async () => {
    const f = picker();
    const first = answer('first', 100);
    const copy = answer('first', 100);
    const second = answer('other', 100);
    f.client.limit = 1;

    await f.choose(first, copy);
    assert.equal(f.client.overflow, false);
    await f.choose(second);
    assert.equal(f.client.overflow, true);
    assert.deepEqual(f.input.files, [first]);
});
