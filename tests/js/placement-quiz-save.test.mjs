import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/trial/placement-quiz.blade.php', import.meta.url), 'utf8');
const data = blade.match(/x-data="([\s\S]*?)">/);
assert.ok(data);
const quiz = { first: 'first', results: { A0: { rung: 'A0' }, B1: { rung: 'B1' } } };
const source = data[1].replace("@js($quiz)", JSON.stringify(quiz))
    .replace("@js($quiz['first'])", JSON.stringify(quiz.first))
    .replace("@js(route('placement.quiz.store'))", JSON.stringify('/fixture'));

function state(fetch) {
    return runInNewContext('(' + source + ')', {
        fetch, document: { querySelector: () => ({ content: 'fixture' }) }, JSON,
    });
}

test('network and HTTP failures are visible and a successful retry saves the current level', async () => {
    let calls = 0;
    const client = state(async (_url, options) => {
        assert.equal(JSON.parse(options.body).rung, 'A0');
        calls++;
        if (calls === 1) throw Error('offline');
        if (calls === 2) return { ok: false };
        return { ok: true, json: async () => ({ ok: true }) };
    });
    client.result = quiz.results.A0;
    await client.save('A0');
    assert.equal(client.saveFailed, true);
    assert.equal(client.saving, false);
    assert.equal(client.saved, false);
    await client.save('A0');
    assert.equal(client.saveFailed, true);
    await client.save('A0');
    assert.equal(client.saveFailed, false);
    assert.equal(client.saved, true);
    assert.equal(calls, 3);
    client.restart();
    assert.equal(client.saveFailed, false);
    assert.equal(client.saved, false);
    assert.equal(client.result, null);
});

test('restart and overlapping saves cannot change the pending result', async () => {
    let resolve;
    let calls = 0;
    const client = state(() => {
        calls++;
        return new Promise(r => { resolve = r; });
    });
    client.result = quiz.results.A0;
    const pending = client.save('A0');
    assert.equal(client.saving, true);
    client.restart();
    assert.equal(client.result.rung, 'A0');
    await client.save('B1');
    assert.equal(calls, 1);
    resolve({ ok: true, json: async () => ({ ok: true }) });
    await pending;
    assert.equal(client.saved, true);
    assert.equal(client.saving, false);
    client.restart();
    assert.equal(client.result, null);
});

function activateCatalogLinks(client) {
    const links = [...blade.matchAll(/<a href="\{\{ route\('shop\.index'\) \}\}"[\s\S]*?>/g)];
    assert.equal(links.length, 2);
    return links.map(([link]) => {
        const expression = link.match(/@click="([^"]+)"/)?.[1];
        const event = new Event('click', { cancelable: true });
        if (expression) {
            assert.match(link, /:aria-disabled="saving \? 'true' : null"/);
            runInNewContext(expression, {
                guardNavigation: client.guardNavigation.bind(client),
                $event: event,
            });
        }
        return event.defaultPrevented;
    });
}

test('both result links wait for the pending save acknowledgement', async () => {
    let finish;
    const client = state(() => new Promise(resolve => { finish = resolve; }));
    client.result = quiz.results.A0;
    const pending = client.save('A0');
    const before = activateCatalogLinks(client);

    finish({ ok: true, json: async () => ({ ok: true }) });
    await pending;

    assert.deepEqual(before, [true, true]);
    assert.deepEqual(activateCatalogLinks(client), [false, false]);
    assert.equal(client.saved, true);
});

test('both result links remain available after a failed save', async () => {
    const client = state(async () => { throw Error('offline'); });
    client.result = quiz.results.A0;

    await client.save('A0');

    assert.equal(client.saveFailed, true);
    assert.deepEqual(activateCatalogLinks(client), [false, false]);
});
