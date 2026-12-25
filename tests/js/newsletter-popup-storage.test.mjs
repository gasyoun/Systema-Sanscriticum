import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/partials/newsletter-subscribe-popup.blade.php', import.meta.url), 'utf8');
const xData = blade.match(/\bx-data="([\s\S]*?)"\s+x-show="open"/)?.[1];
const close = blade.match(/<button[^>]+@click="([^"]+)"/)?.[1];
assert.ok(xData);
assert.equal(close, 'dismiss()');

function popup(localStorage) {
    let delayedOpen;
    const client = runInNewContext('(' + xData.replace(/\{\{[^\n]*?\}\}/g, 'false') + ')', {
        localStorage,
        window: { ssConsent: { decided: () => true } },
        setTimeout: (callback) => { delayedOpen = callback; },
    });
    client.init();
    assert.equal(client.open, false);
    delayedOpen();
    assert.equal(client.open, true);

    return { client, click: () => runInNewContext(close, { dismiss: client.dismiss.bind(client) }) };
}

test('newsletter close works when the browser refuses to save the preference', () => {
    const { client, click } = popup({
        getItem: () => null,
        setItem() { throw new DOMException('fixture', 'QuotaExceededError'); },
    });

    assert.doesNotThrow(click);
    assert.equal(client.open, false);
});

test('newsletter close still stores the dismissal once when storage works', () => {
    const writes = [];
    const { client, click } = popup({
        getItem: () => null,
        setItem: (key, value) => writes.push([key, value]),
    });

    click();

    assert.equal(client.open, false);
    assert.deepEqual(writes, [['newsletter_popup_v1', 'dismissed']]);
});
