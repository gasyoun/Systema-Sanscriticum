import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/partials/deposit-modal.blade.php', import.meta.url), 'utf8');
const data = blade.match(/\bx-data="([^"]+)"/)[1];
const openModal = blade.match(/x-on:open-deposit-modal\.window="([^"]+)"/)[1];
const payLabel = blade.match(/<button type="submit"[\s\S]*?<span x-text="([^"]+)"/)[1];

for (const [amount, expected] of [[0.49, 'Оплатить 0,49 ₽'], [1250.75, 'Оплатить 1 250,75 ₽'], [1200, 'Оплатить 1 200 ₽'], [0, '']]) {
    test(`course deposit confirmation for ${amount}`, () => {
        const modal = runInNewContext(`(${data})`);
        modal.$event = { detail: { title: 'Fixture', action: '/fixture', amount } };
        runInNewContext(openModal, modal);

        assert.equal(modal.open, amount > 0);
        const label = runInNewContext(payLabel, modal);
        assert.equal(label.replace(/[\u00a0\u202f]/g, ' '), expected);
    });
}
