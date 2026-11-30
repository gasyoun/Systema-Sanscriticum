import assert from 'node:assert/strict';
import { execFile, spawn } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { once } from 'node:events';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import http from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { openRecordingQueue, startRecordingWorker } from './n8n_zoom_recording_queue.mjs';

const guardUrl = new URL('./n8n_zoom_intake_guard.mjs', import.meta.url);
const queueUrl = new URL('./n8n_zoom_recording_queue.mjs', import.meta.url);
const run = promisify(execFile);
const primary = '/webhook/primary';
const secondary = '/webhook/secondary';
const primaryKey = 'primary-fixture-key';
const secondaryKey = 'secondary-fixture-key';
const routes = [
  { name: 'primary', path: primary, key: primaryKey },
  { name: 'secondary', path: secondary, key: secondaryKey }
];

process.umask(0o077);

function recording(files, metadata = 'original') {
  return Buffer.from(JSON.stringify({
    event: 'recording.completed',
    payload: {
      account_id: 'fixture-account',
      object: { uuid: 'fixture-meeting', recording_files: files.map(id => ({ id })), topic: metadata }
    }
  }, null, 2));
}

async function listen(server) {
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  return server.address().port;
}

async function closeServer(server) {
  if (!server.listening) return;
  await new Promise(resolve => {
    server.close(resolve);
    server.closeAllConnections();
  });
}

async function until(predicate) {
  for (let i = 0; i < 100; i++) {
    const result = await predicate();
    if (result) return result;
    await sleep(40);
  }
  assert.fail('Timed out waiting for fixture state');
}

async function withDir(t) {
  const dir = await mkdtemp(path.join(tmpdir(), 'zoom-queue-test-'));
  t.after(() => rm(dir, { recursive: true, force: true }));
  return dir;
}

async function fixture(t) {
  const dir = await mkdtemp(path.join(tmpdir(), 'zoom-queue-process-'));
  const dbPath = path.join(dir, 'queue.sqlite');
  const children = [];
  const hits = [];
  let respond = (req, res) => res.writeHead(200).end();
  const upstream = http.createServer(async (req, res) => {
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    hits.push({ path: req.url, raw: Buffer.concat(chunks), id: req.headers['x-systema-zoom-delivery-id'] });
    respond(req, res);
  });
  t.after(async () => {
    for (const child of children) {
      if (child.exitCode === null && child.signalCode === null) child.kill('SIGKILL');
      await child.exited;
    }
    await closeServer(upstream);
    await rm(dir, { recursive: true, force: true });
  });
  const upstreamPort = await listen(upstream);
  const cli = async (...args) => {
    const { stdout } = await run(process.execPath, [fileURLToPath(guardUrl), ...args], {
      env: { ZOOM_INTAKE_QUEUE_PATH: dbPath }, timeout: 4000
    });
    return JSON.parse(stdout);
  };
  const cliRaw = async (...args) => {
    return run(process.execPath, [fileURLToPath(guardUrl), ...args], {
      env: { ZOOM_INTAKE_QUEUE_PATH: dbPath }, timeout: 4000
    });
  };
  async function start({ worker = true } = {}) {
    const reservation = http.createServer();
    const port = await listen(reservation);
    await closeServer(reservation);
    const args = worker ? [fileURLToPath(guardUrl)] : ['--input-type=module', '-e', `
      import {createIntakeServer,loadConfig} from ${JSON.stringify(guardUrl.href)};
      import {openRecordingQueue} from ${JSON.stringify(queueUrl.href)};
      process.umask(0o077);
      const config=loadConfig();
      const queues=new Map();
      queues.set(config.primaryPath,openRecordingQueue(config.queuePath));
      queues.set(config.secondaryPath,openRecordingQueue(config.secondaryQueuePath));
      config.queues=queues;
      createIntakeServer(config).listen(config.port,config.host);
    `];
    const child = spawn(process.execPath, args, {
      env: {
        ZOOM_INTAKE_PORT: String(port),
        ZOOM_INTAKE_QUEUE_PATH: dbPath,
        ZOOM_INTAKE_N8N_ORIGIN: `http://127.0.0.1:${upstreamPort}`,
        ZOOM_INTAKE_PRIMARY_PATH: primary,
        ZOOM_INTAKE_SECONDARY_PATH: secondary,
        ZOOM_INTAKE_PRIMARY_SECRETS: JSON.stringify([primaryKey]),
        ZOOM_INTAKE_SECONDARY_SECRETS: JSON.stringify([secondaryKey])
      },
      stdio: ['ignore', 'ignore', 'pipe']
    });
    child.exited = once(child, 'exit');
    children.push(child);
    let diagnostics = '';
    child.stderr.on('data', data => { diagnostics += data; });
    const url = `http://127.0.0.1:${port}`;
    await until(async () => {
      assert.equal(child.exitCode, null, diagnostics);
      try {
        return (await fetch(url, { signal: AbortSignal.timeout(200) })).status === 404;
      } catch {
        return false;
      }
    });
    const postRoute = (routePath, routeKey, raw) => {
      const ts = String(Math.floor(Date.now() / 1000));
      const signature = createHmac('sha256', routeKey).update(`v0:${ts}:`).update(raw).digest('hex');
      return fetch(url + routePath, {
        method: 'POST', body: raw, signal: AbortSignal.timeout(3000),
        headers: { 'content-type': 'application/json', 'x-zm-request-timestamp': ts, 'x-zm-signature': `v0=${signature}` }
      });
    };
    const post = raw => postRoute(primary, primaryKey, raw);
    return {
      post,
      postRoute,
      async stop(signal = 'SIGTERM') { child.kill(signal); return child.exited; }
    };
  }
  return { dir, hits, cli, cliRaw, start, setResponder(fn) { respond = fn; } };
}

test('recording identity is stable, mutually exclusive for overlaps, and deduplicates at capacity', async t => {
  const dir = await withDir(t);
  const queue = openRecordingQueue(path.join(dir, 'queue.sqlite'), { maxOutstanding: 1 });
  try {
    const first = recording(['two', 'one']);
    const { id } = queue.enqueue(first);
    assert.deepEqual(queue.enqueue(recording(['one', 'two'], 'changed')), { id, state: 'pending' });
    assert.throws(() => queue.enqueue(recording(['one', 'three'])), { code: 'CONFLICT' });
    assert.throws(() => queue.enqueue(recording(['four'])), { code: 'FULL' });
    assert.throws(() => queue.enqueue(Buffer.from('{"event":"meeting.started"}')), { code: 'BAD_RECORDING' });
    const job = queue.claim();
    assert.equal(job.id, id);
    assert.deepEqual(Buffer.from(job.raw), first);
    assert.equal(queue.claim(), null);
  } finally {
    queue.close();
  }
});

for (const { name: routeName, path: routePath, key: routeKey } of routes) {
  test(`a committed 204 survives SIGKILL before dispatch and concurrent replays hand off once [${routeName}]`, { timeout: 15000 }, async t => {
    const f = await fixture(t);
    const raw = recording(['a', 'b'], `token-${routeName}`);
    const ingress = await f.start({ worker: false });
    assert.equal((await ingress.postRoute(routePath, routeKey, raw)).status, 204);
    assert.equal(f.hits.length, 0);
    assert.deepEqual(await ingress.stop('SIGKILL'), [null, 'SIGKILL']);

    const relay = await f.start();
    const hit = await until(() => f.hits[0]);
    assert.match(hit.id, /^[0-9a-f]{64}$/);
    assert.equal(hit.path, routePath);
    assert.deepEqual(hit.raw, raw);
    await until(async () => (await f.cli('--route', routeName, 'queue-status'))[0]?.state === 'handed_off');
    const replayFile = path.join(f.dir, `replay-${routeName}.json`);
    const repeat = recording(['b', 'a'], `repeat-${routeName}`);
    await writeFile(replayFile, repeat);
    const [one, two, cli] = await Promise.all([
      relay.postRoute(routePath, routeKey, repeat),
      relay.postRoute(routePath, routeKey, raw),
      f.cli('--route', routeName, 'replay', replayFile)
    ]);
    assert.equal(one.status, 204);
    assert.equal(two.status, 204);
    assert.deepEqual(cli, { id: hit.id, state: 'handed_off' });
    await sleep(650);
    assert.equal(f.hits.length, 1);
    assert.deepEqual(await relay.stop(), [0, null]);
  });

  test(`SIGKILL after n8n receives the request quarantines it across restart and operator replay [${routeName}]`, { timeout: 15000 }, async t => {
    const f = await fixture(t);
    f.setResponder(() => {}); // Receive and record the bytes, but do not send any acknowledgement.
    const raw = recording([`ambiguous-${routeName}`]);
    const first = await f.start();
    assert.equal((await first.postRoute(routePath, routeKey, raw)).status, 204);
    const hit = await until(() => f.hits[0]);
    assert.deepEqual(await first.stop('SIGKILL'), [null, 'SIGKILL']);

    const second = await f.start();
    const replayFile = path.join(f.dir, `replay-${routeName}.json`);
    await writeFile(replayFile, raw);
    const [httpResult, cli] = await Promise.all([
      second.postRoute(routePath, routeKey, raw),
      f.cli('--route', routeName, 'replay', replayFile)
    ]);
    assert.equal(httpResult.status, 204);
    assert.deepEqual(cli, { id: hit.id, state: 'inflight' });
    await sleep(650);
    assert.equal(f.hits.length, 1);
    assert.deepEqual(await second.stop(), [0, null]);
    await f.cliRaw('--route', routeName, 'resolve', hit.id, 'handed_off');
    assert.equal((await f.cli('--route', routeName, 'queue-status'))[0].state, 'handed_off');
  });
}

test('route isolation: identical recording enqueued on both routes dispatches to each worker without ledger cross-claiming', { timeout: 15000 }, async t => {
  const f = await fixture(t);
  const raw = recording(['shared-uuid'], 'shared-recording');
  const service = await f.start();

  const [resPrimary, resSecondary] = await Promise.all([
    service.postRoute(primary, primaryKey, raw),
    service.postRoute(secondary, secondaryKey, raw)
  ]);
  assert.equal(resPrimary.status, 204);
  assert.equal(resSecondary.status, 204);

  await until(() => f.hits.length === 2);
  const primaryHit = f.hits.find(h => h.path === primary);
  const secondaryHit = f.hits.find(h => h.path === secondary);
  assert.ok(primaryHit);
  assert.ok(secondaryHit);
  assert.deepEqual(primaryHit.raw, raw);
  assert.deepEqual(secondaryHit.raw, raw);
  assert.equal(primaryHit.id, secondaryHit.id);

  await until(async () => {
    const pStatus = await f.cli('--route', 'primary', 'queue-status');
    const sStatus = await f.cli('--route', 'secondary', 'queue-status');
    return pStatus[0]?.state === 'handed_off' && sStatus[0]?.state === 'handed_off';
  });

  const pLedger = await f.cli('--route', 'primary', 'queue-status');
  const sLedger = await f.cli('--route', 'secondary', 'queue-status');
  assert.equal(pLedger.length, 1);
  assert.equal(sLedger.length, 1);
  assert.equal(pLedger[0].id, primaryHit.id);
  assert.equal(sLedger[0].id, secondaryHit.id);

  assert.deepEqual(await service.stop(), [0, null]);
});

test('a slow/never-answering mock on one route allows the other route to acknowledge durably and dispatch independently', { timeout: 15000 }, async t => {
  const f = await fixture(t);
  let releasePrimaryDeferred;
  const primaryDeferredPromise = new Promise(resolve => { releasePrimaryDeferred = resolve; });

  f.setResponder((req, res) => {
    if (req.url === primary) {
      primaryDeferredPromise.then(() => {
        if (!res.writableEnded) res.writeHead(200).end();
      });
      return;
    }
    res.writeHead(200).end();
  });

  const service = await f.start();
  const primaryRaw = recording(['primary-stalled']);
  const secondaryRaw = recording(['secondary-fast']);

  const pPostPromise = service.postRoute(primary, primaryKey, primaryRaw);
  assert.equal((await pPostPromise).status, 204);

  const sPostPromise = service.postRoute(secondary, secondaryKey, secondaryRaw);
  assert.equal((await sPostPromise).status, 204);

  const secHit = await until(() => f.hits.find(h => h.path === secondary));
  assert.deepEqual(secHit.raw, secondaryRaw);
  await until(async () => (await f.cli('--route', 'secondary', 'queue-status'))[0]?.state === 'handed_off');

  const pStatus = await f.cli('--route', 'primary', 'queue-status');
  assert.ok(['pending', 'inflight'].includes(pStatus[0]?.state));

  releasePrimaryDeferred();
  await until(async () => (await f.cli('--route', 'primary', 'queue-status'))[0]?.state === 'handed_off');
  assert.deepEqual(await service.stop(), [0, null]);
});

test('CLI route handling defaults to primary and rejects unknown route names', async t => {
  const f = await fixture(t);
  const raw = recording(['cli-default-check']);
  const service = await f.start({ worker: false });
  assert.equal((await service.postRoute(primary, primaryKey, raw)).status, 204);
  await service.stop();

  const defaultStatus = await f.cli('queue-status');
  assert.equal(defaultStatus.length, 1);
  assert.equal(defaultStatus[0].state, 'pending');

  const secondaryStatus = await f.cli('--route', 'secondary', 'queue-status');
  assert.equal(secondaryStatus.length, 0);

  await assert.rejects(
    () => f.cliRaw('--route', 'unknown', 'queue-status'),
    err => {
      assert.match(err.stderr + err.stdout, /route/i);
      return true;
    }
  );
});

test('an unanswered dispatch hits the worker deadline and is held without another attempt', async t => {
  const dir = await withDir(t);
  const queue = openRecordingQueue(path.join(dir, 'queue.sqlite'));
  let requests = 0;
  const upstream = http.createServer(req => { req.resume(); requests++; });
  const port = await listen(upstream);
  const worker = startRecordingWorker(queue, {
    upstreamOrigin: `http://127.0.0.1:${port}`, primaryPath: primary, dispatchTimeoutMs: 120, pollMs: 15
  });
  try {
    const raw = recording(['timeout']);
    const { id } = queue.enqueue(raw);
    await until(() => queue.list()[0]?.state === 'held');
    assert.deepEqual(queue.enqueue(raw), { id, state: 'held' });
    await sleep(75);
    assert.equal(requests, 1);
  } finally {
    await worker.stop();
    await closeServer(upstream);
    queue.close();
  }
});
