import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import crypto from 'node:crypto';
import { loadConfig, createIntakeServer } from './n8n_zoom_intake_guard.mjs';

const NOW = 1_700_000_000_000;
const K_PRI_1 = 'pri-secret-token-key-1';
const K_PRI_2 = 'pri-secret-token-key-2';
const K_SEC_1 = 'sec-secret-token-key-1';

function hmac(secret, ts, bodyBuf) {
  const msg = Buffer.concat([Buffer.from(`v0:${ts}:`, 'utf8'), bodyBuf]);
  return 'v0=' + crypto.createHmac('sha256', secret).update(msg).digest('hex');
}

function req(urlStr, { method = 'POST', headers = {}, body, slowBodyMs } = {}) {
  return new Promise((resolve, reject) => {
    if ('x-zm-signature' in headers) headers = { 'content-type': 'application/json', ...headers };
    const u = new URL(urlStr);
    const clientReq = http.request({
      hostname: u.hostname, port: u.port, path: u.pathname + u.search,
      method, headers, agent: false
    }, (res) => {
      const chunks = [];
      res.on('error', reject);
      res.on('data', c => chunks.push(c));
      res.on('end', () => resolve({
        status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks)
      }));
    });
    clientReq.on('error', reject);
    clientReq.setTimeout(4000, () => clientReq.destroy(new Error('fixture client timed out')));
    if (slowBodyMs) {
      clientReq.flushHeaders();
      const timer = setTimeout(() => clientReq.end(body), slowBodyMs);
      clientReq.once('close', () => clearTimeout(timer));
    } else {
      if (body != null) clientReq.write(body);
      clientReq.end();
    }
  });
}

test('n8n zoom intake guard test suite', async (t) => {
  let mockHits = [];
  let mockResponder = (req, res) => { res.writeHead(200, { 'content-type': 'application/json' }); res.end('{"ok":true}'); };
  const mockServer = http.createServer((r, s) => {
    const chunks = [];
    r.on('data', c => chunks.push(c));
    r.on('end', () => {
      mockHits.push({ url: r.url, headers: r.headers, body: Buffer.concat(chunks) });
      mockResponder(r, s);
    });
  });
  await new Promise(r => mockServer.listen(0, '127.0.0.1', r));
  const mockPort = mockServer.address().port;

  const baseEnv = {
    ZOOM_INTAKE_N8N_ORIGIN: `http://127.0.0.1:${mockPort}`,
    ZOOM_INTAKE_PRIMARY_PATH: '/webhook/primary',
    ZOOM_INTAKE_SECONDARY_PATH: '/webhook/secondary',
    ZOOM_INTAKE_PRIMARY_SECRETS: JSON.stringify([K_PRI_1, K_PRI_2]),
    ZOOM_INTAKE_SECONDARY_SECRETS: JSON.stringify([K_SEC_1]),
    ZOOM_INTAKE_QUEUE_PATH: '/tmp/test-intake-guard.queue'
  };

  const cfg = loadConfig(baseEnv);
  cfg.now = () => NOW;
  let enqueued = [];
  let enqueueError = null;
  cfg.queue = {
    enqueue: (buf) => {
      if (enqueueError) throw enqueueError;
      enqueued.push(buf);
      return { id: 'test-rec-id-1', state: 'pending' };
    }
  };

  const guardServer = createIntakeServer(cfg);
  await new Promise(r => guardServer.listen(0, '127.0.0.1', r));
  const guardPort = guardServer.address().port;
  const baseUri = `http://127.0.0.1:${guardPort}`;

  t.after(async () => {
    guardServer.closeAllConnections?.();
    mockServer.closeAllConnections?.();
    await Promise.all([new Promise(r => guardServer.close(r)), new Promise(r => mockServer.close(r))]);
  });

  const reset = () => {
    mockHits = [];
    enqueued = [];
    enqueueError = null;
    mockResponder = (r, s) => { s.writeHead(200); s.end('{"ok":true}'); };
  };

  await t.test('config validation rejects invalid options and requires queue path', () => {
    assert.equal(cfg.primaryPath, '/webhook/primary');
    const invalidEnvs = [
      { ...baseEnv, ZOOM_INTAKE_N8N_ORIGIN: 'http://example.com' },
      { ...baseEnv, ZOOM_INTAKE_PRIMARY_PATH: 'not-a-path' },
      { ...baseEnv, ZOOM_INTAKE_SECONDARY_PATH: '/webhook/primary' },
      { ...baseEnv, ZOOM_INTAKE_PRIMARY_SECRETS: '[]' },
      { ...baseEnv, ZOOM_INTAKE_QUEUE_PATH: undefined }
    ];
    for (const env of invalidEnvs) {
      const copy = { ...env };
      if (copy.ZOOM_INTAKE_QUEUE_PATH === undefined) delete copy.ZOOM_INTAKE_QUEUE_PATH;
      assert.throws(() => loadConfig(copy));
    }
  });

  await t.test('table-driven rejection cases assert expected status and 0 upstream hits', async () => {
    const tsSec = String(Math.floor(NOW / 1000));
    const validBody = Buffer.from('{"event":"recording.completed"}');
    const validSig = hmac(K_PRI_1, tsSec, validBody);

    const cases = [
      { name: 'absent signature (no ct)', path: '/webhook/primary', h: {}, b: validBody, want: 403 },
      { name: 'forged signature', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': 'v0=' + 'a'.repeat(64) }, b: validBody, want: 403 },
      { name: 'duplicate signature header', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': [validSig, validSig] }, b: validBody, want: 403 },
      { name: 'duplicate timestamp header', path: '/webhook/primary', h: { 'x-zm-request-timestamp': [tsSec, tsSec], 'x-zm-signature': validSig }, b: validBody, want: 403 },
      { name: 'stale timestamp (>300s past)', path: '/webhook/primary', h: { 'x-zm-request-timestamp': String(Math.floor(NOW / 1000) - 305), 'x-zm-signature': hmac(K_PRI_1, String(Math.floor(NOW / 1000) - 305), validBody) }, b: validBody, want: 403 },
      { name: 'future timestamp (>300s future)', path: '/webhook/primary', h: { 'x-zm-request-timestamp': String(Math.floor(NOW / 1000) + 305), 'x-zm-signature': hmac(K_PRI_1, String(Math.floor(NOW / 1000) + 305), validBody) }, b: validBody, want: 403 },
      { name: 'wrong route key (sec key on pri path)', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': hmac(K_SEC_1, tsSec, validBody) }, b: validBody, want: 403 },
      { name: 'modified whitespace rejection', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': validSig }, b: Buffer.from('{"event": "recording.completed"}'), want: 403 },
      { name: 'invalid UTF-8 payload rejected', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': hmac(K_PRI_1, tsSec, Buffer.from([0xff, 0xfe])) }, b: Buffer.from([0xff, 0xfe]), want: 400 },
      { name: 'wrong path 404', path: '/webhook/other', h: {}, b: validBody, want: 404 },
      { name: 'wrong query 404', path: '/webhook/primary?foo=bar', h: {}, b: validBody, want: 404 },
      { name: 'method not allowed 405', method: 'GET', path: '/webhook/primary', h: {}, b: null, want: 405 },
      { name: 'oversize declared 413', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': validSig, 'content-length': '3000000' }, b: validBody, want: 413 },
      { name: 'unsupported encoding 415', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': validSig, 'content-encoding': 'gzip' }, b: validBody, want: 415 },
      { name: 'duplicate encoding 415', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': validSig, 'content-encoding': ['identity', 'identity'] }, b: validBody, want: 415 }
    ];

    for (const c of cases) {
      reset();
      const headers = { ...c.h };
      if (c.b && !headers['content-length']) headers['content-length'] = String(c.b.length);
      const res = await req(`${baseUri}${c.path}`, { method: c.method || 'POST', headers, body: c.b });
      assert.equal(res.status, c.want, `failed case: ${c.name}`);
      assert.equal(mockHits.length, 0, `upstream hit during rejection: ${c.name}`);
      assert.equal(enqueued.length, 0);
    }
  });

  await t.test('chunked oversize rejected with 413 and 0 upstream hits', async () => {
    reset();
    const tsSec = String(Math.floor(NOW / 1000));
    const oversized = Buffer.alloc(2 * 1024 * 1024 + 1, 'a');
    const res = await req(`${baseUri}/webhook/primary`, {
      method: 'POST',
      headers: { 'transfer-encoding': 'chunked', 'x-zm-request-timestamp': tsSec, 'x-zm-signature': hmac(K_PRI_1, tsSec, oversized) },
      body: oversized
    });
    assert.equal(res.status, 413);
    assert.equal(mockHits.length, 0);
    assert.equal(enqueued.length, 0);
  });

  await t.test('valid signed secondary forwarding byte-for-byte with stripped headers', async () => {
    reset();
    const tsSec = String(Math.floor(NOW / 1000));
    const exactBody = Buffer.from('{\n  "event": "recording.completed", \n "topic": "नमः" \n}');
    const sigSec = hmac(K_SEC_1, tsSec, exactBody);

    const res = await req(`${baseUri}/webhook/secondary`, {
      headers: {
        'content-type': 'application/json',
        'content-length': String(exactBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': sigSec,
        'authorization': 'Bearer leak-token',
        'cookie': 'session=abc',
        'x-forwarded-for': '8.8.8.8'
      },
      body: exactBody
    });
    assert.equal(res.status, 200);
    assert.equal(mockHits.length, 1);
    const hit = mockHits[0];
    assert.equal(hit.url, '/webhook/secondary');
    assert.deepEqual(hit.body, exactBody);
    assert.equal(hit.headers['authorization'], undefined);
    assert.equal(hit.headers['cookie'], undefined);
    assert.equal(hit.headers['x-zm-signature'], undefined);
    assert.equal(hit.headers['x-zm-request-timestamp'], undefined);
    assert.equal(hit.headers['x-forwarded-for'], undefined);
    assert.equal(enqueued.length, 0);
  });

  await t.test('valid signed primary recording enqueues and responds 204 with 0 upstream hits', async () => {
    reset();
    const tsSec = String(Math.floor(NOW / 1000));
    const exactBody = Buffer.from('{\n  "event": "recording.completed", \n "topic": "नमः" \n}');
    const sigPri = hmac(K_PRI_2, tsSec, exactBody);

    const res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-type': 'application/json',
        'content-length': String(exactBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': sigPri
      },
      body: exactBody
    });
    assert.equal(res.status, 204);
    assert.equal(mockHits.length, 0);
    assert.equal(enqueued.length, 1);
    assert.deepEqual(enqueued[0], exactBody);
  });

  await t.test('queue enqueue failure on primary recording responds 500/503 and does not forward', async () => {
    reset();
    enqueueError = new Error('queue disk full or locked');
    const tsSec = String(Math.floor(NOW / 1000));
    const exactBody = Buffer.from('{"event":"recording.completed"}');
    const sigPri = hmac(K_PRI_1, tsSec, exactBody);

    const res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-type': 'application/json',
        'content-length': String(exactBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': sigPri
      },
      body: exactBody
    });
    assert.ok(res.status === 500 || res.status === 503);
    assert.equal(mockHits.length, 0);
    assert.equal(enqueued.length, 0);
  });

  await t.test('Zoom URL validation challenge and unrelated events handling', async () => {
    reset();
    const tsSec = String(Math.floor(NOW / 1000));
    const challengeBody = Buffer.from(JSON.stringify({
      event: 'endpoint.url_validation',
      payload: { plainToken: 'plain-token-xyz' }
    }));

    // unsigned challenge -> 403
    let res = await req(`${baseUri}/webhook/primary`, {
      headers: { 'content-length': String(challengeBody.length) },
      body: challengeBody
    });
    assert.equal(res.status, 403);
    assert.equal(mockHits.length, 0);

    // signed challenge -> 200 JSON encryptedToken with matched rotation key (K_PRI_2), no upstream, no enqueue
    const challengeSig = hmac(K_PRI_2, tsSec, challengeBody);
    res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-length': String(challengeBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': challengeSig
      },
      body: challengeBody
    });
    assert.equal(res.status, 200);
    const expectedHash = crypto.createHmac('sha256', K_PRI_2).update('plain-token-xyz').digest('hex');
    assert.deepEqual(JSON.parse(res.body.toString('utf8')), {
      plainToken: 'plain-token-xyz',
      encryptedToken: expectedHash
    });
    assert.equal(mockHits.length, 0);
    assert.equal(enqueued.length, 0);

    // unrelated signed event -> 204, no upstream, no enqueue
    const unrelatedBody = Buffer.from(JSON.stringify({ event: 'unrelated.ignored.event' }));
    const unrelatedSig = hmac(K_PRI_1, tsSec, unrelatedBody);
    res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-length': String(unrelatedBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': unrelatedSig
      },
      body: unrelatedBody
    });
    assert.equal(res.status, 204);
    assert.equal(mockHits.length, 0);
    assert.equal(enqueued.length, 0);
  });

  await t.test('upstream errors, redirect, timeout, and delayed body handling on secondary path', async () => {
    const tsSec = String(Math.floor(NOW / 1000));
    cfg.deadlineMs = 500;
    const validBody = Buffer.from('{"event":"recording.completed"}');
    const validSig = hmac(K_SEC_1, tsSec, validBody);
    const validH = {
      'content-length': String(validBody.length),
      'x-zm-request-timestamp': tsSec,
      'x-zm-signature': validSig
    };

    // upstream 302 -> returns 502 without following
    reset();
    mockResponder = (r, s) => { s.writeHead(302, { location: '/target' }); s.end(); };
    let res = await req(`${baseUri}/webhook/secondary`, { headers: validH, body: validBody });
    assert.equal(res.status, 502);
    assert.equal(mockHits.length, 1);

    // upstream 500 / 503 -> 502/503/504 not 200
    reset();
    mockResponder = (r, s) => { s.writeHead(500); s.end('upstream error'); };
    res = await req(`${baseUri}/webhook/secondary`, { headers: validH, body: validBody });
    assert.ok([502, 503, 504].includes(res.status));

    // stalled upstream bounded -> 504
    reset();
    mockResponder = () => { /* never answer */ };
    res = await req(`${baseUri}/webhook/secondary`, { headers: validH, body: validBody });
    assert.equal(res.status, 504);

    // delayed request body times out -> 504, no forwarding
    reset();
    res = await req(`${baseUri}/webhook/secondary`, {
      headers: validH,
      body: validBody, slowBodyMs: 1000
    });
    assert.equal(res.status, 504);
    assert.equal(mockHits.length, 0);
  });
});
