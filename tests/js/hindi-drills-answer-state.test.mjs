import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/programme/hindi-drills.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>\s*(function hindiTranscriptDrills\(\)[\s\S]*?)<\/script>/)?.[1];
assert.ok(script);
const source = script.replace(/@js\(route\([^\n]*\)\)/, "'/fixture-check'")
    .replace('@js(csrf_token())', "'fixture-csrf'");

function drill(fetch) {
    return runInNewContext(source + '\nhindiTranscriptDrills()', { fetch, FormData });
}

const ok = () => ({ ok: true, json: async () => ({ ok: true }) });
const wrong = () => ({ ok: true, json: async () => ({ ok: false, correct_answer: 'пример' }) });
const isCheckError = result => result?.status === 'err' && /Попробуйте/.test(result.message);

function pending() {
    let finish;
    let fail;
    const promise = new Promise((resolve, reject) => {
        finish = resolve;
        fail = reject;
    });
    return { promise, finish, fail };
}

test('a network failure cannot leave a previous correct answer visible, and manual retry works', async () => {
    const broken = pending();
    let attempts = 0;
    const client = drill((url, options) => {
        assert.equal(url, '/fixture-check');
        assert.equal(options.method, 'POST');
        assert.equal(options.body.get('item_id'), 'item-1');
        attempts++;
        return attempts === 2 ? broken.promise : Promise.resolve(ok());
    });

    await client.submitItem('item-1', 'first');
    assert.equal(client.results['item-1'].status, 'ok');
    const checking = client.submitItem('item-1', 'next');
    const during = client.results['item-1'];

    broken.fail(Error('synthetic offline failure'));
    await assert.doesNotReject(checking);
    assert.equal(during, undefined);
    assert.ok(isCheckError(client.results['item-1']));
    await client.submitItem('item-1', 'next');
    assert.equal(client.results['item-1'].status, 'ok');
    assert.equal(attempts, 3);
});

test('the result of a newer answer stays visible when an older response arrives later', async () => {
    const first = pending();
    const second = pending();
    const sent = [];
    const client = drill((_url, options) => {
        sent.push(options.body.get('answer'));
        return sent.length === 1 ? first.promise : second.promise;
    });

    const earlier = client.submitItem('same-item', 'old answer');
    const latest = client.submitItem('same-item', 'new answer');
    second.finish(ok());
    await latest;
    first.finish(wrong());
    await earlier;

    assert.deepEqual(sent, ['old answer', 'new answer']);
    assert.equal(client.results['same-item'].status, 'ok');
});

test('a stale response error does not replace the newest result', async () => {
    const slow = pending();
    let attempts = 0;
    const client = drill(() => ++attempts === 1 ? slow.promise : Promise.resolve(ok()));

    const earlier = client.submitItem('same-item', 'old answer');
    await client.submitItem('same-item', 'new answer');
    slow.fail(Error('synthetic offline failure'));
    await assert.doesNotReject(earlier);

    assert.equal(client.results['same-item'].status, 'ok');
});

test('HTTP and JSON failures are shown as check errors without changing other items', async () => {
    const replies = [
        wrong(),
        { ok: false },
        { ok: true, json: async () => { throw Error('synthetic invalid JSON'); } },
    ];
    const client = drill(async () => replies.shift());

    await client.submitItem('other-item', 'wrong');
    assert.equal(client.results['other-item'].message, 'Неверно. Правильно: пример');
    await client.submitItem('item-1', 'answer');
    assert.ok(isCheckError(client.results['item-1']));
    await assert.doesNotReject(client.submitItem('item-1', 'answer'));
    assert.ok(isCheckError(client.results['item-1']));
    assert.equal(client.results['other-item'].message, 'Неверно. Правильно: пример');
});
