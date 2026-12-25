import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/student/programme/hindi-vocab.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>([\s\S]*?)<\/script>/)?.[1];
assert.ok(script, 'Expected the real Hindi vocabulary exercise component');

// Only Blade-rendered route and CSRF values are substituted; the same handler serves
// the rendered text answer form and the multiple-choice buttons.
const source = script
    .replace("@js(route('student.programme.hindi.vocab.check', $module))", "'/fixture/vocab/check'")
    .replace('@js(csrf_token())', "'fixture-csrf'");
assert.ok(!source.includes('@js('));

const first = 'M1-FIXTURE-A-tr';
const second = 'M1-FIXTURE-B-tr';
const choice = 'M1-FIXTURE-A-pick';
const correct = { ok: true, correct_answer: null };
const wrong = { ok: false, correct_answer: 'ответ альфа' };
const successMessage = 'Верно';
const wrongMessage = 'Неверно. Правильно: ответ альфа';
const errorMessage = 'Не удалось проверить. Попробуйте еще раз.';

function fixture() {
    const requests = [];
    const component = runInNewContext(source + '\nhindiKostinaDictDrills()', {
        FormData,
        fetch(url, options) {
            assert.equal(url, '/fixture/vocab/check');
            assert.equal(options.method, 'POST');
            assert.equal(options.headers.Accept, 'application/json');
            assert.equal(options.headers['X-CSRF-TOKEN'], 'fixture-csrf');
            return new Promise((resolve, reject) => requests.push({
                item: options.body.get('item_id'),
                answer: options.body.get('answer'),
                resolve,
                reject,
            }));
        },
    });
    return {
        component,
        requests,
        reply(index, data, ok = true) {
            requests[index].resolve({ ok, json: async () => data });
        },
    };
}

test('the text answer keeps its newer correct result after a slow incorrect response', async () => {
    const f = fixture();
    const old = f.component.submitItem(first, 'неверно');
    const latest = f.component.submitItem(first, 'ответ альфа');
    assert.deepEqual(f.requests.map(({item, answer}) => [item, answer]), [[first, 'неверно'], [first, 'ответ альфа']]);
    f.reply(1, correct);
    await latest;
    assert.equal(f.component.results[first].message, successMessage);
    f.reply(0, wrong);
    await old;
    assert.equal(f.component.results[first].message, successMessage);
    assert.equal(f.component.results[first].status, 'ok');
});

test('the choice buttons keep the newer incorrect answer rather than an older success', async () => {
    const f = fixture();
    const old = f.component.submitItem(choice, 'ответ альфа');
    const latest = f.component.submitItem(choice, 'ответ бета');
    f.reply(1, wrong);
    await latest;
    assert.equal(f.component.results[choice].message, wrongMessage);
    f.reply(0, correct);
    await old;
    assert.equal(f.component.results[choice].message, wrongMessage);
    assert.equal(f.component.results[choice].status, 'err');
});

test('new attempts clear stale feedback and ignore old responses even while the latest is pending', async () => {
    const f = fixture();
    const initial = f.component.submitItem(first, 'неверно');
    f.reply(0, wrong);
    await initial;
    assert.equal(f.component.results[first].message, wrongMessage);
    const old = f.component.submitItem(first, 'неверно снова');
    const latest = f.component.submitItem(first, 'ответ альфа');
    assert.equal(f.component.results[first], undefined);
    f.reply(1, wrong);
    await old;
    assert.equal(f.component.results[first], undefined);
    f.reply(2, correct);
    await latest;
    assert.equal(f.component.results[first].message, successMessage);
});

test('separate items remain independent when one has overlapping attempts', async () => {
    const f = fixture();
    const old = f.component.submitItem(first, 'неверно');
    const separate = f.component.submitItem(second, 'ответ бета');
    const latest = f.component.submitItem(first, 'ответ альфа');
    f.reply(2, correct);
    await latest;
    assert.equal(f.component.results[first].message, successMessage);
    f.reply(1, correct);
    await separate;
    assert.equal(f.component.results[second].message, successMessage);
    f.requests[0].reject(new Error('synthetic late network failure'));
    await old;
    assert.equal(f.component.results[first].message, successMessage);
    assert.equal(f.component.results[second].message, successMessage);
});

for (const failure of ['network', 'malformed', 'http']) {
    test('a current ' + failure + ' failure remains visible, and the next retry works', async () => {
        const f = fixture();
        const old = f.component.submitItem(first, 'ответ альфа');
        const latest = f.component.submitItem(first, 'неверно');
        if (failure === 'network') {
            f.requests[1].reject(new Error('synthetic offline'));
        } else {
            f.reply(1, {}, failure !== 'http');
        }
        await latest;
        assert.equal(f.component.results[first].message, errorMessage);
        f.reply(0, correct);
        await old;
        assert.equal(f.component.results[first].message, errorMessage);

        const retry = f.component.submitItem(first, 'ответ альфа');
        assert.equal(f.component.results[first], undefined);
        f.reply(2, correct);
        await retry;
        assert.equal(f.component.results[first].message, successMessage);
    });
}
