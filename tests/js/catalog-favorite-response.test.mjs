import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/shop/partials/favorites-script.blade.php', import.meta.url), 'utf8');
const source = blade.match(/<script>([\s\S]*?)<\/script>/);
assert.ok(source);
const script = source[1].replace("{{ route('shop.favorites.toggle') }}", '/favorites/toggle');
const page = 'https://example.test/online';

function fixture({ status = 200, redirected = false, responseUrl = page, type = 'application/json', payload = {} } = {}) {
    const window = { location: { href: page, origin: new URL(page).origin } };
    const events = [];
    let requests = 0;
    const context = {
        window, URL,
        document: { querySelector: () => ({ content: 'fixture-csrf' }) },
        CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } },
        async fetch(url, options) {
            requests++;
            assert.equal(url, '/favorites/toggle');
            assert.equal(options.method, 'POST');
            assert.equal(options.headers.Accept, 'application/json');
            assert.deepEqual(JSON.parse(options.body), { course_id: '42' });
            return { status, redirected, url: responseUrl, ok: status >= 200 && status < 300,
                headers: { get: () => type }, json: async () => payload };
        },
    };
    const favorite = runInNewContext(script + '\ncourseFavorite({key:"c:42",active:false})', context);
    const toggle = async () => {
        await favorite.toggle({ dispatchEvent: event => events.push(event) });
        assert.equal(requests, 1);
        assert.equal(favorite.busy, false);
    };
    return { window, favorite, events, toggle };
}

test('temporary HTML error does not send an authenticated visitor to login', async () => {
    const f = fixture({ status: 503, type: 'text/html' });
    await f.toggle();
    assert.equal(f.window.location.href, page);
    assert.equal(f.favorite.active, false);
    assert.equal(f.events.length, 0);
});

test('unrelated redirects and unsuccessful JSON responses leave favorite unchanged', async () => {
    for (const response of [
        { redirected: true, responseUrl: 'https://example.test/maintenance', type: 'text/html' },
        { redirected: true, responseUrl: 'https://other.example/login', type: 'text/html' },
        { status: 429, payload: { ok: true, favorited: true } },
    ]) {
        const f = fixture(response);
        await f.toggle();
        assert.equal(f.window.location.href, page);
        assert.equal(f.favorite.active, false);
        assert.equal(f.events.length, 0);
    }
});

test('401 and same-origin login redirect still navigate to login', async () => {
    for (const response of [
        { status: 401, payload: { ok: false, error: 'auth_required' } },
        { redirected: true, responseUrl: 'https://example.test/login?next=online', type: 'text/html' },
    ]) {
        const f = fixture(response);
        await f.toggle();
        assert.equal(f.window.location.href, '/login');
        assert.equal(f.favorite.active, false);
        assert.equal(f.events.length, 0);
    }
});

test('successful JSON updates the favorite and emits its change event', async () => {
    const f = fixture({ payload: { ok: true, favorited: true } });
    await f.toggle();
    assert.equal(f.window.location.href, page);
    assert.equal(f.favorite.active, true);
    assert.equal(f.events.length, 1);
    assert.equal(f.events[0].type, 'favorite-toggled');
    assert.equal(f.events[0].detail.key, 'c:42');
    assert.equal(f.events[0].detail.favorited, true);
});
