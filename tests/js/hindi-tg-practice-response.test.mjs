import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/programme/hindi-tg-practice.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/@js\(route\('student\.programme\.hindi\.tg\.check'\)\)/, '"https://fixture.invalid/check"')
    .replace('@js(csrf_token())', '"fixture"');
const reply = (id, ok, answer = null) => ({
    ok: true,
    json: async () => ({ ok, item_id: id, correct_answer: answer }),
});
const errorMessage = 'Не удалось проверить. Попробуйте еще раз.';

function fixture() {
    const requests = [];
    const context = {
        FormData,
        fetch: (url, opts) => new Promise((resolve, reject) => {
            requests.push({ ...Object.fromEntries(opts.body), resolve, reject, url });
        }),
    };
    return { component: runInNewContext(script + '\nhindiTgCuratedPractice()', context), requests };
}

for (const [label, failure] of [
    ['network rejection', req => req.reject(new Error('offline'))],
    ['HTTP rejection', req => req.resolve({ ok: false })],
    ['invalid JSON', req => req.resolve({ ok: true, json: async () => { throw new Error('bad JSON'); } })],
    ['missing/wrong item response', req => req.resolve(reply('other', true))],
    ['invalid result type', req => req.resolve({ ok: true, json: async () => ({ ok: 'true', item_id: 'a' }) })],
]) {
    test('a failed check cannot leave a previous correct result: ' + label, async () => {
        const { component, requests } = fixture();
        let pending = component.submitItem('a', 'किताब');
        requests[0].resolve(reply('a', true));
        await pending;
        assert.equal(component.results.a.message, 'Верно');

        pending = component.submitItem('a', 'गलत');
        assert.equal(component.results.a.status, 'pending');
        failure(requests[1]);
        await pending;
        assert.equal(component.results.a.message, errorMessage);
        assert.equal(requests[1].answer, 'गलत');

        pending = component.submitItem('a', 'गलत');
        requests[2].resolve(reply('a', false, 'किताब'));
        await pending;
        assert.equal(component.results.a.message, 'Неверно. Правильно: किताब');
        assert.equal(requests.length, 3);
    });
}

test('two quick checks cannot overwrite the latest result, and another item remains independent', async () => {
    const { component, requests } = fixture();
    const older = component.submitItem('a', 'old');
    const latest = component.submitItem('a', 'new');
    const other = component.submitItem('b', 'else');
    requests[1].resolve(reply('a', true));
    requests[2].resolve(reply('b', false, 'правильно'));
    await Promise.all([latest, other]);
    requests[0].resolve(reply('a', false, 'old correct'));
    await older;
    assert.equal(component.results.a.message, 'Верно');
    assert.equal(component.results.b.message, 'Неверно. Правильно: правильно');

    const oldFailure = component.submitItem('a', 'pending');
    const correction = component.submitItem('a', 'latest');
    requests[4].resolve(reply('a', false, 'latest correct'));
    await correction;
    requests[3].reject(new Error('late failure'));
    await oldFailure;
    assert.equal(component.results.a.message, 'Неверно. Правильно: latest correct');
});

test('editing a typed answer clears only its obsolete feedback and ignores its pending check', async () => {
    const { component, requests } = fixture();
    const pending = component.submitItem('a', 'old');
    const other = component.submitItem('b', 'other');
    component.clearFeedback('a');
    requests[0].resolve(reply('a', true));
    requests[1].resolve(reply('b', true));
    await Promise.all([pending, other]);
    assert.equal(component.results.a, undefined);
    assert.equal(component.results.b.message, 'Верно');
    assert.match(blade, /@input="clearFeedback\(/);
    assert.match(blade, /role="status" aria-live="polite" aria-atomic="true"/);
});
