import assert from 'node:assert/strict';
import test from 'node:test';

test('the playground encodes IAST m with candrabindu as SLP1 nasalization', async (t) => {
    const attrs = new Map();
    const events = new Map();
    const nodes = {
        'hub-transliterate-input': {
            value: '',
            addEventListener: (event, callback) => events.set(event, callback),
            getAttribute: name => attrs.get(name) ?? null,
            setAttribute: (name, value) => attrs.set(name, value),
            removeAttribute: name => attrs.delete(name),
            insertAdjacentElement(position, node) {
                assert.equal(position, 'afterend');
                nodes[node.id] = node;
            },
        },
        'hub-result-deva': {},
        'hub-result-iast': {},
        'hub-result-slp1': {},
    };
    globalThis.document = {
        getElementById: id => nodes[id] ?? null,
        addEventListener(event, callback) {
            assert.equal(event, 'DOMContentLoaded');
            callback();
        },
        createElement(tag) {
            assert.equal(tag, 'p');
            return { setAttribute() {} };
        },
    };

    try {
        await import('../../resources/js/transliterate.js');

        for (const [iast, slp1, devanagari] of [
            ['om\u0310', 'o~', 'ओँ'],
            ['OM\u0310', 'o~', 'ओँ'],
            ['kam\u0310', 'ka~', 'कँ'],
            ['kām\u0310', 'kA~', 'काँ'],
            ['KA\u0304M\u0310', 'kA~', 'काँ'],
            ['om\u0310, kam\u0310!', 'o~, ka~!', 'ओँ, कँ!'],
            ['o~', 'o~', 'ओँ'],
            ['oṃ', 'oM', 'ओं'],
            ['om\u0307', 'oM', 'ओं'],
            ['om', 'om', 'ओम्'],
            ['ra\u0304ma', 'rAma', 'राम'],
            ['so’ham', "so'ham", 'सोऽहम्'],
            ['a\u0301', 'á', 'á'],
            ['привет', 'привет', 'привет'],
            ['qom\u0310', '—', '—'],
            ['om\u0310', 'o~', 'ओँ'],
        ]) {
            await t.test(JSON.stringify(iast), () => {
                nodes['hub-transliterate-input'].value = iast;
                events.get('input')();
                assert.equal(nodes['hub-result-iast'].textContent, iast);
                assert.equal(nodes['hub-result-slp1'].textContent, slp1);
                assert.equal(nodes['hub-result-deva'].textContent, devanagari);
                assert.equal(attrs.get('aria-invalid') ?? null, slp1 === '—' ? 'true' : null);
            });
        }
    } finally {
        delete globalThis.document;
    }
});
