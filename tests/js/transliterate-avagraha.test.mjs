import assert from 'node:assert/strict';
import test from 'node:test';

test('the playground converts typographic avagraha apostrophes without changing the IAST panel', async () => {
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

        for (const [left, right, slp1, devanagari] of [
            ['so', 'ham', "so'ham", 'सोऽहम्'],
            ['rāmo', 'pi', "rAmo'pi", 'रामोऽपि'],
            ['śivo', 'ham', "Sivo'ham", 'शिवोऽहम्'],
        ]) {
            for (const apostrophe of ["'", '’', 'ʼ']) {
                const input = left + apostrophe + right;
                nodes['hub-transliterate-input'].value = input;
                inputEvents.get('input')();
                assert.equal(nodes['hub-result-iast'].textContent, input);
                assert.equal(nodes['hub-result-slp1'].textContent, slp1, input);
                assert.equal(nodes['hub-result-deva'].textContent, devanagari, input);
            }
        }

        for (const [input, slp1, devanagari] of [
            ['Rāma', 'rAma', 'राम'],
            ['kṛṣṇa', 'kfzRa', 'कृष्ण'],
            ['mā', 'mA', 'मा'],
            ['Maria', 'maria', 'मरिअ'],
        ]) {
            nodes['hub-transliterate-input'].value = input;
            inputEvents.get('input')();
            assert.equal(nodes['hub-result-iast'].textContent, input);
            assert.equal(nodes['hub-result-slp1'].textContent, slp1);
            assert.equal(nodes['hub-result-deva'].textContent, devanagari);
        }
    } finally {
        delete globalThis.document;
    }
});

