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
const key = 'primary-fixture-key';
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
  let respond = res => res.writeHead(200).end();
  const upstream = http.createServer(async (req, res) => {
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    hits.push({ path: req.url, raw: Buffer.concat(chunks), id: req.headers['x-systema-zoom-delivery-id'] });
    respond(res);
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
  async function start({ worker = true } = {}) {
    const reservation = http.createServer();
    const port = await listen(reservation);
    await closeServer(reservation);
    const args = worker ? [fileURLToPath(guardUrl)] : ['--input-type=module', '-e', `
      import {createIntakeServer,loadConfig} from ${JSON.stringify(guardUrl.href)};
      import {openRecordingQueue} from ${JSON.stringify(queueUrl.href)};
      process.umask(0o077);
      const config=loadConfig();
      config.queue=openRecordingQueue(config.queuePath);
      createIntakeServer(config).listen(config.port,config.host);
    `];
    const child = spawn(process.execPath, args, {
      env: {
        ZOOM_INTAKE_PORT: String(port),
        ZOOM_INTAKE_QUEUE_PATH: dbPath,
        ZOOM_INTAKE_N8N_ORIGIN: `http://127.0.0.1:${upstreamPort}`,
        ZOOM_INTAKE_PRIMARY_PATH: primary,
        ZOOM_INTAKE_SECONDARY_PATH: '/webhook/secondary',
        ZOOM_INTAKE_PRIMARY_SECRETS: JSON.stringify([key]),
        ZOOM_INTAKE_SECONDARY_SECRETS: '["other-fixture-key"]'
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
    const post = raw => {
      const ts = String(Math.floor(Date.now() / 1000));
      const signature = createHmac('sha256', key).update(`v0:${ts}:`).update(raw).digest('hex');
      return fetch(url + primary, {
        method: 'POST', body: raw, signal: AbortSignal.timeout(3000),
        headers: { 'content-type': 'application/json', 'x-zm-request-timestamp': ts, 'x-zm-signature': `v0=${signature}` }
      });
    };
    return { post, async stop(signal = 'SIGTERM') { child.kill(signal); return child.exited; } };
  }
  return { dir, hits, cli, start, setResponder(fn) { respond = fn; } };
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

test('a committed 204 survives SIGKILL before dispatch and concurrent replays hand off once', { timeout: 15000 }, async t => {
  const f = await fixture(t);
  const raw = recording(['a', 'b'], 'नमः');
  const ingress = await f.start({ worker: false });
  assert.equal((await ingress.post(raw)).status, 204);
  assert.equal(f.hits.length, 0);
  assert.deepEqual(await ingress.stop('SIGKILL'), [null, 'SIGKILL']);

  const relay = await f.start();
  const hit = await until(() => f.hits[0]);
  assert.match(hit.id, /^[0-9a-f]{64}$/);
  assert.equal(hit.path, primary);
  assert.deepEqual(hit.raw, raw);
  await until(async () => (await f.cli('queue-status'))[0]?.state === 'handed_off');
  const replayFile = path.join(f.dir, 'replay.json');
  const repeat = recording(['b', 'a'], 'changed metadata');
  await writeFile(replayFile, repeat);
  const [one, two, cli] = await Promise.all([relay.post(repeat), relay.post(raw), f.cli('replay', replayFile)]);
  assert.equal(one.status, 204);
  assert.equal(two.status, 204);
  assert.deepEqual(cli, { id: hit.id, state: 'handed_off' });
  await sleep(650);
  assert.equal(f.hits.length, 1);
  assert.deepEqual(await relay.stop(), [0, null]);
});

test('SIGKILL after n8n receives the request quarantines it across restart and operator replay', { timeout: 15000 }, async t => {
  const f = await fixture(t);
  f.setResponder(() => {}); // Receive and record the bytes, but do not send any acknowledgement.
  const raw = recording(['ambiguous']);
  const first = await f.start();
  assert.equal((await first.post(raw)).status, 204);
  const hit = await until(() => f.hits[0]);
  assert.deepEqual(await first.stop('SIGKILL'), [null, 'SIGKILL']);

  const second = await f.start();
  const replayFile = path.join(f.dir, 'replay.json');
  await writeFile(replayFile, raw);
  const [httpResult, cli] = await Promise.all([second.post(raw), f.cli('replay', replayFile)]);
  assert.equal(httpResult.status, 204);
  assert.deepEqual(cli, { id: hit.id, state: 'inflight' });
  await sleep(650);
  assert.equal(f.hits.length, 1);
  assert.deepEqual(await second.stop(), [0, null]);
  await run(process.execPath, [fileURLToPath(guardUrl), 'resolve', hit.id, 'handed_off'], {
    env: { ZOOM_INTAKE_QUEUE_PATH: path.join(f.dir, 'queue.sqlite') }, timeout: 4000
  });
  assert.equal((await f.cli('queue-status'))[0].state, 'handed_off');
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
