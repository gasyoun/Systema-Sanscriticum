// Exercise the shipped worker with an in-memory origin, without touching user caches.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/sw.js', import.meta.url), 'utf8');
const shell = 'ors-cabinet-shell-v3';
const content = 'systema-offline-spike-encrypted-v1';

function worker(stores, fetchAsset = async () => { throw new Error("offline"); }, { unavailableMatch = false } = {}) {
  const key = (req) => typeof req === "string" ? req : new URL(req.url).pathname + new URL(req.url).search;
  const events = new Map();
  const caches = {
    keys: async () => [...stores.keys()],
    delete: async (name) => stores.delete(name),
    open: async (name) => {
      if (!stores.has(name)) stores.set(name, new Map());
      const entries = stores.get(name);
      return {
        addAll: async (paths) => paths.forEach((path) => entries.set(path, 'shell:' + path)),
        put: async (req, response) => entries.set(key(req), response),
      };
    },
    match: async (req, options) => {
      if (unavailableMatch) throw new Error('test-only CacheStorage unavailable');
      const path = key(req);
      assert.equal(options?.cacheName, shell);
      return stores.get(options.cacheName)?.get(path);
    },
  };
  let claimed = false;
  const self = {
    addEventListener: (name, callback) => events.set(name, callback),
    skipWaiting: async () => {},
    clients: { claim: async () => { claimed = true; } },
  };
  runInNewContext(source, { self, caches, URL, Response, fetch: fetchAsset });

  return async function dispatch(name, request) {
    let pending;
    const capture = (promise) => { pending = promise; };
    events.get(name)({ request, waitUntil: capture, respondWith: capture });
    const result = await pending;
    if (name === 'activate') assert.equal(claimed, true);
    return result;
  };
}

test('activation retires only older numbered shells and preserves downloaded bytes', async () => {
  const encrypted = new Uint8Array([0x18, 0xc7, 0x32]);
  const stores = new Map([
    [content, new Map([['lesson', encrypted]])],
    ['ors-cabinet-shell-v1', new Map()],
    ['ors-cabinet-shell-v2', new Map([['/manifest.webmanifest?retry-test=1', new Response('temporary error', { status: 503 })]])],
    ['ors-cabinet-shell-v4', new Map()],
    ['ors-cabinet-shell-v0-preview', new Map()],
    ['other-app', new Map()],
  ]);
  const dispatch = worker(stores);
  await dispatch('install');
  await dispatch('activate');
  assert.deepEqual([...stores.keys()].sort(), [
    shell, content, 'ors-cabinet-shell-v4', 'ors-cabinet-shell-v0-preview', 'other-app',
  ].sort());
  assert.deepEqual([...stores.get(content).get('lesson')], [0x18, 0xc7, 0x32]);
});

test('offline navigation and asset lookups are scoped to the active shell', async () => {
  const dispatch = worker(new Map());
  await dispatch('install');
  await dispatch('activate');
  const nav = { method: 'GET', mode: 'navigate', url: 'https://example.test/dvaram' };
  assert.equal(await dispatch('fetch', nav), 'shell:/offline.html');
  const icon = { method: 'GET', mode: 'same-origin', url: 'https://example.test/favicon.ico' };
  assert.equal(await dispatch('fetch', icon), 'shell:/favicon.ico');
  assert.equal(await dispatch('fetch', { ...nav, method: 'POST' }), undefined);
  assert.equal(await dispatch('fetch', { ...icon, url: nav.url }), undefined);
});

test('temporary shell asset errors are not cached and recovery is cached', async () => {
  let healthy = false;
  let requests = 0;
  const stores = new Map();
  const dispatch = worker(stores, async () => {
    requests++;
    return healthy ? new Response('manifest', { status: 200 }) : new Response('temporary error', { status: 503 });
  });
  await dispatch('install');
  const req = { method: 'GET', mode: 'same-origin', url: 'https://example.test/manifest.webmanifest?retry-test=1' };
  const failed = await dispatch('fetch', req);
  assert.equal(failed.status, 503);
  await new Promise(resolve => setImmediate(resolve));
  healthy = true;
  const recovered = await dispatch('fetch', req);
  assert.equal(recovered.status, 200);
  assert.equal(await recovered.text(), 'manifest');
  const cached = await dispatch('fetch', req);
  assert.equal(cached.status, 200);
  assert.equal(requests, 2);
});

test('offline navigation returns a response even if the cached offline page was evicted', async () => {
  const stores = new Map();
  const dispatch = worker(stores);
  await dispatch('install');
  stores.get(shell).delete('/offline.html');

  const nav = { method: 'GET', mode: 'navigate', url: 'https://example.test/dvaram' };
  const response = await dispatch('fetch', nav);
  assert.equal(response?.status, 503);
  assert.equal(response.headers.get('Cache-Control'), 'no-store');
  assert.match(await response.text(), /Нет подключения/);
});

test('if cache reads are unavailable, assets still use the network and offline navigation has a response', async () => {
  let requests = 0;
  const dispatch = worker(new Map(), async (request) => {
    requests++;
    if (request.mode === 'navigate') throw new Error('offline');
    return new Response('icon', { status: 200 });
  }, { unavailableMatch: true });
  const icon = { method: 'GET', mode: 'same-origin', url: 'https://example.test/favicon.ico' };
  const response = await dispatch('fetch', icon);
  assert.equal(response.status, 200);
  assert.equal(await response.text(), 'icon');

  const nav = { method: 'GET', mode: 'navigate', url: 'https://example.test/dvaram' };
  const offline = await dispatch('fetch', nav);
  assert.equal(offline.status, 503);
  assert.equal(requests, 2);
});
