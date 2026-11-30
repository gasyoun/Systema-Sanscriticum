import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import crypto from 'node:crypto';
import path from 'node:path';
import { RecordingQueueError } from './n8n_zoom_recording_queue.mjs';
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
      hostname: u.hostname,
      port: u.port,
      path: u.pathname + u.search,
      method,
      headers,
      agent: false
    }, (res) => {
      const chunks = [];
      res.on('error', reject);
      res.on('data', c => chunks.push(c));
      res.on('end', () => resolve({
        status: res.statusCode,
        headers: res.headers,
        body: Buffer.concat(chunks)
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

function sampleRecordingBody(account = 'acc-1', uuid = 'uuid-1', fileIds = ['file-1', 'file-2']) {
  return Buffer.from(JSON.stringify({
    event: 'recording.completed',
    payload: {
      account_id: account,
      object: {
        uuid,
        recording_files: fileIds.map(id => ({ id, download_url: `https://example.com/${id}` }))
      }
    }
  }));
}

test('n8n zoom intake guard dual-queue test suite', async (t) => {
  const queuePathEnv = '/tmp/test-intake-guard.queue';
  const baseEnv = {
    ZOOM_INTAKE_PRIMARY_PATH: '/webhook/primary',
    ZOOM_INTAKE_SECONDARY_PATH: '/webhook/secondary',
    ZOOM_INTAKE_PRIMARY_SECRETS: JSON.stringify([K_PRI_1, K_PRI_2]),
    ZOOM_INTAKE_N8N_ORIGIN: 'http://127.0.0.1:5678',
    ZOOM_INTAKE_SECONDARY_SECRETS: JSON.stringify([K_SEC_1]),
    ZOOM_INTAKE_QUEUE_PATH: queuePathEnv
  };

  const cfg = loadConfig(baseEnv);
  cfg.now = () => NOW;

  let primaryEnqueued = [];
  let secondaryEnqueued = [];
  let primaryEnqueueError = null;
  let secondaryEnqueueError = null;

  const mockPrimaryQueue = {
    enqueue: (buf) => {
      if (primaryEnqueueError) throw primaryEnqueueError;
      primaryEnqueued.push(buf);
      return { id: 'pri-rec-1', state: 'pending' };
    }
  };

  const mockSecondaryQueue = {
    enqueue: (buf) => {
      if (secondaryEnqueueError) throw secondaryEnqueueError;
      secondaryEnqueued.push(buf);
      return { id: 'sec-rec-1', state: 'pending' };
    }
  };

  cfg.queues = new Map([
    ['/webhook/primary', mockPrimaryQueue],
    ['/webhook/secondary', mockSecondaryQueue]
  ]);

  const guardServer = createIntakeServer(cfg);
  await new Promise(r => guardServer.listen(0, '127.0.0.1', r));
  const guardPort = guardServer.address().port;
  const baseUri = `http://127.0.0.1:${guardPort}`;

  t.after(async () => {
    guardServer.closeAllConnections?.();
    await new Promise(r => guardServer.close(r));
  });

  const reset = () => {
    primaryEnqueued = [];
    secondaryEnqueued = [];
    primaryEnqueueError = null;
    secondaryEnqueueError = null;
  };

  await t.test('config validation sets canonical queue paths, queue mappings, and rejects invalid options', () => {
    assert.equal(cfg.primaryPath, '/webhook/primary');
    assert.equal(cfg.secondaryPath, '/webhook/secondary');
    assert.equal(cfg.queuePath, path.resolve(queuePathEnv));
    assert.ok(path.isAbsolute(cfg.queuePath));
    assert.ok(cfg.queues instanceof Map);
    assert.ok(cfg.queues.has(cfg.primaryPath));
    assert.ok(cfg.queues.has(cfg.secondaryPath));

    const invalidEnvs = [
      { ...baseEnv, ZOOM_INTAKE_PRIMARY_PATH: 'not-a-path' },
      { ...baseEnv, ZOOM_INTAKE_SECONDARY_PATH: '/webhook/primary' },
      { ...baseEnv, ZOOM_INTAKE_PRIMARY_SECRETS: '[]' },
      { ...baseEnv, ZOOM_INTAKE_N8N_ORIGIN: 'ftp://invalid-origin' },
      { ...baseEnv, ZOOM_INTAKE_SECONDARY_SECRETS: '[]' },
      { ...baseEnv, ZOOM_INTAKE_QUEUE_PATH: undefined }
    ];
    for (const env of invalidEnvs) {
      const copy = { ...env };
      if (copy.ZOOM_INTAKE_QUEUE_PATH === undefined) delete copy.ZOOM_INTAKE_QUEUE_PATH;
      assert.throws(() => loadConfig(copy));
    }
  });

  await t.test('table-driven rejection cases assert expected status and no enqueue on either queue', async () => {
    const tsSec = String(Math.floor(NOW / 1000));
    const validBody = sampleRecordingBody();
    const validSig = hmac(K_PRI_1, tsSec, validBody);

    const cases = [
      { name: 'absent signature (no ct)', path: '/webhook/primary', h: {}, b: validBody, want: 403 },
      { name: 'forged signature', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': 'v0=' + 'a'.repeat(64) }, b: validBody, want: 403 },
      { name: 'duplicate signature header', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': [validSig, validSig] }, b: validBody, want: 403 },
      { name: 'duplicate timestamp header', path: '/webhook/primary', h: { 'x-zm-request-timestamp': [tsSec, tsSec], 'x-zm-signature': validSig }, b: validBody, want: 403 },
      { name: 'stale timestamp (>300s past)', path: '/webhook/primary', h: { 'x-zm-request-timestamp': String(Math.floor(NOW / 1000) - 305), 'x-zm-signature': hmac(K_PRI_1, String(Math.floor(NOW / 1000) - 305), validBody) }, b: validBody, want: 403 },
      { name: 'future timestamp (>300s future)', path: '/webhook/primary', h: { 'x-zm-request-timestamp': String(Math.floor(NOW / 1000) + 305), 'x-zm-signature': hmac(K_PRI_1, String(Math.floor(NOW / 1000) + 305), validBody) }, b: validBody, want: 403 },
      { name: 'wrong route key (sec key on pri path)', path: '/webhook/primary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': hmac(K_SEC_1, tsSec, validBody) }, b: validBody, want: 403 },
      { name: 'wrong route key (pri key on sec path)', path: '/webhook/secondary', h: { 'x-zm-request-timestamp': tsSec, 'x-zm-signature': hmac(K_PRI_1, tsSec, validBody) }, b: validBody, want: 403 },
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
      assert.equal(primaryEnqueued.length, 0);
      assert.equal(secondaryEnqueued.length, 0);
    }
  });

  await t.test('chunked oversize rejected with 413 and neither queue touched', async () => {
    reset();
    const tsSec = String(Math.floor(NOW / 1000));
    const oversized = Buffer.alloc(2 * 1024 * 1024 + 1, 'a');
    const res = await req(`${baseUri}/webhook/primary`, {
      method: 'POST',
      headers: {
        'transfer-encoding': 'chunked',
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': hmac(K_PRI_1, tsSec, oversized)
      },
      body: oversized
    });
    assert.equal(res.status, 413);
    assert.equal(primaryEnqueued.length, 0);
    assert.equal(secondaryEnqueued.length, 0);
  });

  await t.test('valid signed primary recording enqueues byte-exact body to primary queue and responds 204', async () => {
    reset();
    const tsSec = String(Math.floor(NOW / 1000));
    const exactBody = Buffer.from('{\n  "event": "recording.completed", \n  "payload": {\n    "account_id": "acc-1",\n    "object": {\n      "uuid": "u-1",\n      "recording_files": [{"id": "f-1"}]\n    }\n  },\n "topic": "नमः" \n}');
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
    assert.equal(primaryEnqueued.length, 1);
    assert.deepEqual(primaryEnqueued[0], exactBody);
    assert.equal(secondaryEnqueued.length, 0);
  });

  await t.test('valid signed secondary recording enqueues byte-exact body to secondary queue and responds 204', async () => {
    reset();
    const tsSec = String(Math.floor(NOW / 1000));
    const exactBody = Buffer.from('{\n  "event": "recording.completed", \n  "payload": {\n    "account_id": "acc-sec",\n    "object": {\n      "uuid": "u-sec",\n      "recording_files": [{"id": "f-sec"}]\n    }\n  },\n "topic": "नमः" \n}');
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
    assert.equal(res.status, 204);
    assert.equal(secondaryEnqueued.length, 1);
    assert.deepEqual(secondaryEnqueued[0], exactBody);
    assert.equal(primaryEnqueued.length, 0);
  });

  await t.test('queue enqueue failures map to 503 Service Unavailable on both routes', async () => {
    // Primary route queue failure
    reset();
    primaryEnqueueError = new Error('primary SQLite locked or storage exhausted');
    const tsSec = String(Math.floor(NOW / 1000));
    const bodyPri = sampleRecordingBody('acc-p', 'uuid-p', ['f-p']);
    const sigPri = hmac(K_PRI_1, tsSec, bodyPri);

    let res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-type': 'application/json',
        'content-length': String(bodyPri.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': sigPri
      },
      body: bodyPri
    });
    assert.equal(res.status, 503);
    assert.equal(primaryEnqueued.length, 0);
    assert.equal(secondaryEnqueued.length, 0);

    // Secondary route queue failure
    reset();
    secondaryEnqueueError = new Error('secondary SQLite locked or storage exhausted');
    const bodySec = sampleRecordingBody('acc-s', 'uuid-s', ['f-s']);
    const sigSec = hmac(K_SEC_1, tsSec, bodySec);

    res = await req(`${baseUri}/webhook/secondary`, {
      headers: {
        'content-type': 'application/json',
        'content-length': String(bodySec.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': sigSec
      },
      body: bodySec
    });
    assert.equal(res.status, 503);
    assert.equal(primaryEnqueued.length, 0);
    assert.equal(secondaryEnqueued.length, 0);
  });

  await t.test('recording payloads with malformed identity return 400 Bad Request', async () => {
    const tsSec = String(Math.floor(NOW / 1000));
    const malformedPayloads = [
      Buffer.from(JSON.stringify({ event: 'recording.completed', payload: {} })),
      Buffer.from(JSON.stringify({ event: 'recording.completed', payload: { account_id: '', object: { uuid: 'u', recording_files: [{ id: '1' }] } } })),
      Buffer.from(JSON.stringify({ event: 'recording.completed', payload: { account_id: 'a', object: { uuid: '', recording_files: [{ id: '1' }] } } })),
      Buffer.from(JSON.stringify({ event: 'recording.completed', payload: { account_id: 'a', object: { uuid: 'u', recording_files: [] } } })),
      Buffer.from(JSON.stringify({ event: 'recording.completed', payload: { account_id: 'a', object: { uuid: 'u', recording_files: [{ id: '' }] } } }))
    ];

    for (const body of malformedPayloads) {
      reset();
      primaryEnqueueError = new RecordingQueueError('BAD_RECORDING', 'test');
      const sig = hmac(K_PRI_1, tsSec, body);
      const res = await req(`${baseUri}/webhook/primary`, {
        headers: {
          'content-type': 'application/json',
          'content-length': String(body.length),
          'x-zm-request-timestamp': tsSec,
          'x-zm-signature': sig
        },
        body
      });
      assert.equal(res.status, 400);
      assert.equal(primaryEnqueued.length, 0);
      assert.equal(secondaryEnqueued.length, 0);
    }
  });

  await t.test('overlapping file IDs on different identity return 409 Conflict', async () => {
    reset();
    primaryEnqueueError = new RecordingQueueError('CONFLICT', 'test');

    const tsSec = String(Math.floor(NOW / 1000));
    const overlapBody = sampleRecordingBody('acc-1', 'uuid-diff', ['file-1']);
    const sig = hmac(K_PRI_1, tsSec, overlapBody);

    const res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-type': 'application/json',
        'content-length': String(overlapBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': sig
      },
      body: overlapBody
    });
    assert.equal(res.status, 409);
    assert.equal(primaryEnqueued.length, 0);
    assert.equal(secondaryEnqueued.length, 0);
  });

  await t.test('slow or incomplete body times out with 504 and neither queue is modified', async () => {
    reset();
    cfg.deadlineMs = 500;
    const tsSec = String(Math.floor(NOW / 1000));
    const validBody = sampleRecordingBody();
    const validSig = hmac(K_PRI_1, tsSec, validBody);

    const res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-length': String(validBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': validSig
      },
      body: validBody,
      slowBodyMs: 1000
    });
    assert.equal(res.status, 504);
    assert.equal(primaryEnqueued.length, 0);
    assert.equal(secondaryEnqueued.length, 0);
  });

  await t.test('Zoom URL validation challenges and unrelated signed events across both routes', async () => {
    const tsSec = String(Math.floor(NOW / 1000));
    const challengeBody = Buffer.from(JSON.stringify({
      event: 'endpoint.url_validation',
      payload: { plainToken: 'plain-token-xyz' }
    }));

    // Primary unsigned challenge -> 403
    reset();
    let res = await req(`${baseUri}/webhook/primary`, {
      headers: { 'content-length': String(challengeBody.length) },
      body: challengeBody
    });
    assert.equal(res.status, 403);
    assert.equal(primaryEnqueued.length, 0);

    // Primary signed challenge -> 200 JSON encryptedToken with matched rotation key (K_PRI_2)
    reset();
    const challengeSigPri = hmac(K_PRI_2, tsSec, challengeBody);
    res = await req(`${baseUri}/webhook/primary`, {
      headers: {
        'content-length': String(challengeBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': challengeSigPri
      },
      body: challengeBody
    });
    assert.equal(res.status, 200);
    const expectedHashPri = crypto.createHmac('sha256', K_PRI_2).update('plain-token-xyz').digest('hex');
    assert.deepEqual(JSON.parse(res.body.toString('utf8')), {
      plainToken: 'plain-token-xyz',
      encryptedToken: expectedHashPri
    });
    assert.equal(primaryEnqueued.length, 0);

    // Secondary signed challenge -> 200 JSON encryptedToken with secondary key (K_SEC_1)
    reset();
    const challengeSigSec = hmac(K_SEC_1, tsSec, challengeBody);
    res = await req(`${baseUri}/webhook/secondary`, {
      headers: {
        'content-length': String(challengeBody.length),
        'x-zm-request-timestamp': tsSec,
        'x-zm-signature': challengeSigSec
      },
      body: challengeBody
    });
    assert.equal(res.status, 200);
    const expectedHashSec = crypto.createHmac('sha256', K_SEC_1).update('plain-token-xyz').digest('hex');
    assert.deepEqual(JSON.parse(res.body.toString('utf8')), {
      plainToken: 'plain-token-xyz',
      encryptedToken: expectedHashSec
    });
    assert.equal(secondaryEnqueued.length, 0);

    // Unrelated signed events on primary and secondary -> 204, no enqueue
    for (const [rPath, key] of [['/webhook/primary', K_PRI_1], ['/webhook/secondary', K_SEC_1]]) {
      reset();
      const unrelatedBody = Buffer.from(JSON.stringify({ event: 'unrelated.ignored.event' }));
      const unrelatedSig = hmac(key, tsSec, unrelatedBody);
      res = await req(`${baseUri}${rPath}`, {
        headers: {
          'content-length': String(unrelatedBody.length),
          'x-zm-request-timestamp': tsSec,
          'x-zm-signature': unrelatedSig
        },
        body: unrelatedBody
      });
      assert.equal(res.status, 204);
      assert.equal(primaryEnqueued.length, 0);
      assert.equal(secondaryEnqueued.length, 0);
    }
  });
});
