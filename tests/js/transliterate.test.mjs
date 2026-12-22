import assert from 'node:assert/strict';
import test from 'node:test';

test('the playground converts IAST names regardless of case without rewriting the IAST panel', async () => {
    const inputEvents = new Map();
    const nodes = {
        'hub-transliterate-input': {
            value: '',
            addEventListener: (event, callback) => inputEvents.set(event, callback),
        },
        'hub-result-deva': {},
        'hub-result-iast': {},
        'hub-result-slp1': {},
    };
    globalThis.document = {
        getElementById: (id) => nodes[id] ?? null,
        addEventListener: (event, callback) => {
            assert.equal(event, 'DOMContentLoaded');
            callback();
        },
    };

    try {
        await import('../../resources/js/transliterate.js');

        for (const [iast, slp1, devanagari] of [
            ['Rāma', 'rAma', 'राम'],
            ['Śiva', 'Siva', 'शिव'],
            ['Maria', 'maria', 'मरिअ'],
            ['kṛṣṇa', 'kfzRa', 'कृष्ण'],
            ['oṃ', 'oM', 'ओं'],
            ['ā', 'A', 'आ'],
        ]) {
            for (const input of [iast, iast.normalize('NFD')]) {
                nodes['hub-transliterate-input'].value = input;
                inputEvents.get('input')();
                assert.equal(nodes['hub-result-iast'].textContent, input);
                assert.equal(nodes['hub-result-slp1'].textContent, slp1, input);
                assert.equal(nodes['hub-result-deva'].textContent, devanagari, input);
            }
        }
    } finally {
        delete globalThis.document;
    }
});
