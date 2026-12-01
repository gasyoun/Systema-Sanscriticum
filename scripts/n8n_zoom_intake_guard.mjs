import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { createHmac, timingSafeEqual } from 'node:crypto';
import process from 'node:process';
import { fileURLToPath } from 'node:url';
import {
  openRecordingQueue,
  startRecordingWorker,
  RecordingQueueError,
} from './n8n_zoom_recording_queue.mjs';

const MAX_BODY_BYTES = 2 * 1024 * 1024;
const DEFAULT_DEADLINE_MS = 2400;
const MAX_SKEW_SECONDS = 300;
const UTF8_DEC = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });

const isPath = (p) => typeof p === 'string' && p.length >= 1 && p.length <= 96 && /^\/webhook\/[a-z0-9-]+(?![\s\S])/.test(p);
const isDec = (s, min, max) => /^\d+(?![\s\S])/.test(s) && Number(s) >= min && Number(s) <= max && String(Number(s)) === s;

function parseSecretList(raw) {
  let p;
  try { p = JSON.parse(raw); } catch { throw new Error(); }
  if (!Array.isArray(p) || p.length < 1 || p.length > 4) throw new Error();
  const s = new Set();
  for (const k of p) {
    if (typeof k !== 'string' || !k.length || /\s/.test(k) || s.has(k)) throw new Error();
    s.add(k);
  }
  return p;
}

export function loadConfig(env = process.env) {
  const [pPath, sPath] = [env.ZOOM_INTAKE_PRIMARY_PATH, env.ZOOM_INTAKE_SECONDARY_PATH];
  if (!isPath(pPath) || !isPath(sPath) || pPath === sPath) throw new Error();

  const routes = new Map([
    [pPath, parseSecretList(env.ZOOM_INTAKE_PRIMARY_SECRETS)],
    [sPath, parseSecretList(env.ZOOM_INTAKE_SECONDARY_SECRETS)],
  ]);

  const origin = env.ZOOM_INTAKE_N8N_ORIGIN;
  const m = /^http:\/\/(?:n8n:5678|127\.0\.0\.1:([0-9]{1,5}))\/?(?![\s\S])/.exec(origin || '');
  if (!m || (m[1] && !isDec(m[1], 1, 65535))) throw new Error();

  const host = env.ZOOM_INTAKE_BIND || '127.0.0.1';
  if (host !== '127.0.0.1' && host !== '0.0.0.0') throw new Error();

  const portStr = env.ZOOM_INTAKE_PORT;
  if (portStr !== undefined && portStr !== '' && !isDec(portStr, 1, 65535)) throw new Error();

  const rawQueuePath = env.ZOOM_INTAKE_QUEUE_PATH;
  if (!rawQueuePath || typeof rawQueuePath !== 'string' || !path.isAbsolute(rawQueuePath)) {
    throw new Error();
  }
  const queuePath = path.resolve(rawQueuePath);
  const secondaryQueuePath = `${queuePath}.secondary`;

  return {
    host,
    port: portStr ? Number(portStr) : 8787,
    routes,
    upstreamOrigin: new URL(origin).origin,
    now: Date.now,
    deadlineMs: DEFAULT_DEADLINE_MS,
    queuePath,
    secondaryQueuePath,
    primaryPath: pPath,
    secondaryPath: sPath,
    queues: new Map(),
  };
}

const getHdr = (req, n) => {
  const d = req.headersDistinct?.[n];
  return d ? (d.length === 1 ? d[0] : null) : undefined;
};

export function createIntakeServer(config) {
  return http.createServer({
    headersTimeout: 4000,
    requestTimeout: 5000,
    connectionsCheckingInterval: 500,
    maxHeaderSize: 16 * 1024,
  }, (req, res) => {
    let done = false;

    const end = (status, body = '', headers = {}) => {
      if (done) return;
      done = true;
      if (!res.writableEnded) {
        res.writeHead(status, headers);
        res.end(body);
      }
    };

    const timer = setTimeout(() => {
      req.pause();
      end(504, 'Gateway Timeout', { Connection: 'close' });
    }, config.deadlineMs ?? DEFAULT_DEADLINE_MS);

    res.on('finish', () => clearTimeout(timer));
    res.on('close', () => {
      clearTimeout(timer);
      done = true;
    });

    const secrets = config.routes.get(req.url);
    if (!secrets) return end(404, 'Not Found');
    if (req.method !== 'POST') return end(405, 'Method Not Allowed', { Allow: 'POST' });

    const ts = getHdr(req, 'x-zm-request-timestamp');
    const sig = getHdr(req, 'x-zm-signature');
    if (!ts || !sig || !/^\d{10}(?![\s\S])/.test(ts) || !/^v0=[0-9a-f]{64}(?![\s\S])/.test(sig)) {
      return end(403, 'Forbidden');
    }

    const getNow = config.now ?? Date.now;
    const tsInt = parseInt(ts, 10);
    if (Math.abs(Math.floor(getNow() / 1000) - tsInt) > MAX_SKEW_SECONDS) return end(403, 'Forbidden');

    const ce = getHdr(req, 'content-encoding');
    if (ce === null || (ce !== undefined && ce.toLowerCase() !== 'identity')) {
      return end(415, 'Unsupported Media Type');
    }

    const ct = getHdr(req, 'content-type');
    if (!ct) return end(415, 'Unsupported Media Type');
    const [mime, ...params] = ct.split(';').map((s) => s.trim().toLowerCase());
    if (mime !== 'application/json') return end(415, 'Unsupported Media Type');
    for (const p of params) {
      if (p.startsWith('charset=') && p.slice(8).replace(/^["']|["']$/g, '').trim() !== 'utf-8') {
        return end(415, 'Unsupported Media Type');
      }
    }

    const cl = getHdr(req, 'content-length');
    if (cl !== undefined && (cl === null || !isDec(cl, 0, MAX_BODY_BYTES))) {
      return end(413, 'Payload Too Large', { Connection: 'close' });
    }

    const chunks = [];
    let bytes = 0;

    req.on('data', (c) => {
      if (done) return;
      bytes += c.length;
      if (bytes > MAX_BODY_BYTES) {
        req.pause();
        return end(413, 'Payload Too Large', { Connection: 'close' });
      }
      chunks.push(c);
    });

    req.on('error', () => { if (!done) end(400, 'Bad Request'); });

    req.on('end', () => {
      if (done) return;
      if (Math.abs(Math.floor(getNow() / 1000) - tsInt) > MAX_SKEW_SECONDS) return end(403, 'Forbidden');

      const raw = Buffer.concat(chunks);
      const expected = Buffer.from(sig.slice(3), 'hex');
      let matchedKey = null;

      if (expected.length === 32) {
        for (const k of secrets) {
          const calc = createHmac('sha256', k).update(`v0:${ts}:`).update(raw).digest();
          if (calc.length === 32 && timingSafeEqual(calc, expected)) {
            matchedKey = k;
            break;
          }
        }
      }
      if (!matchedKey) return end(403, 'Forbidden');

      let json;
      try { json = JSON.parse(UTF8_DEC.decode(raw)); } catch { return end(400, 'Bad Request'); }
      if (!json || typeof json !== 'object' || typeof json.event !== 'string') return end(400, 'Bad Request');

      if (json.event === 'endpoint.url_validation') {
        const token = json.payload?.plainToken;
        if (typeof token !== 'string' || !/^[A-Za-z0-9_-]{1,512}(?![\s\S])/.test(token)) {
          return end(400, 'Bad Request');
        }
        const enc = createHmac('sha256', matchedKey).update(token).digest('hex');
        const resBody = JSON.stringify({ plainToken: token, encryptedToken: enc });
        return end(200, resBody, {
          'Content-Type': 'application/json; charset=utf-8',
          'Content-Length': Buffer.byteLength(resBody),
        });
      }

      if (json.event === 'recording.completed') {
        const targetQueue = config.queues?.get(req.url);
        if (!targetQueue) {
          return end(503, 'Service Unavailable');
        }
        try {
          targetQueue.enqueue(raw);
          return end(204);
        } catch (err) {
          if (err instanceof RecordingQueueError) {
            if (err.code === 'BAD_RECORDING') {
              return end(400, 'Bad Request');
            }
            if (err.code === 'CONFLICT') {
              return end(409, 'Conflict');
            }
            if (err.code === 'FULL') {
              return end(503, 'Service Unavailable');
            }
          }
          process.stderr.write('[intake-guard error] Queue storage error\n');
          return end(503, 'Service Unavailable');
        }
      }

      return end(204);
    });
  });
}

function resolveQueuePath(env = process.env, route = 'primary') {
  const p = env.ZOOM_INTAKE_QUEUE_PATH;
  if (!p || typeof p !== 'string' || !path.isAbsolute(p)) {
    throw new Error('ZOOM_INTAKE_QUEUE_PATH must be an absolute path');
  }
  const canonicalPath = path.resolve(p);
  if (route === 'primary') return canonicalPath;
  if (route === 'secondary') return `${canonicalPath}.secondary`;
  throw new Error('Invalid route selection');
}

function withQueue(fn, route = 'primary') {
  const qPath = resolveQueuePath(process.env, route);
  process.umask(0o077);
  const queue = openRecordingQueue(qPath);
  try {
    return fn(queue);
  } finally {
    queue.close();
  }
}

function openReplayBoundedSync(filePath, maxBytes = MAX_BODY_BYTES) {
  const fd = fs.openSync(filePath, fs.constants.O_RDONLY | fs.constants.O_NONBLOCK);
  try {
    const stat = fs.fstatSync(fd);
    if (!stat.isFile()) {
      throw new Error('Not a regular file');
    }
    if (stat.size > maxBytes) {
      throw new Error('File exceeds maximum allowable size');
    }
    const readLimit = maxBytes + 1;
    const buf = Buffer.alloc(readLimit);
    let total = 0;
    while (total < readLimit) {
      const n = fs.readSync(fd, buf, total, readLimit - total, total);
      if (n === 0) break;
      total += n;
    }
    if (total > maxBytes) {
      throw new Error('File exceeds maximum allowable size');
    }
    return buf.subarray(0, total);
  } finally {
    fs.closeSync(fd);
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  let args = process.argv.slice(2);
  let selectedRoute = 'primary';

  if (args[0] === '--route') {
    if (args.length < 2) {
      process.stderr.write('[intake-guard error] Malformed --route option\n');
      process.exit(1);
    }
    const rVal = args[1];
    if (rVal !== 'primary' && rVal !== 'secondary') {
      process.stderr.write('[intake-guard error] Unknown route: must be primary or secondary\n');
      process.exit(1);
    }
    selectedRoute = rVal;
    args = args.slice(2);
    if (args.length === 0) {
      process.stderr.write('[intake-guard error] Route option provided without a subcommand\n');
      process.exit(1);
    }
  } else if (typeof args[0] === 'string' && args[0].startsWith('--route')) {
    process.stderr.write('[intake-guard error] Malformed --route option\n');
    process.exit(1);
  }

  const mode = args[0];

  if (mode === 'queue-status') {
    if (args.length !== 1) {
      process.stderr.write('[intake-guard error] Usage: [--route primary|secondary] queue-status\n');
      process.exit(1);
    }
    try {
      const rows = withQueue((q) => q.list(), selectedRoute);
      process.stdout.write(JSON.stringify(rows) + '\n');
    } catch {
      process.stderr.write('[intake-guard error] Queue status error\n');
      process.exit(1);
    }
  } else if (mode === 'resolve') {
    const id = args[1];
    const outcome = args[2];
    if (args.length !== 3 || !/^[0-9a-f]{64}$/.test(id || '') || (outcome !== 'handed_off' && outcome !== 'not_started')) {
      process.stderr.write('[intake-guard error] Usage: [--route primary|secondary] resolve <64-char-hex-id> handed_off|not_started\n');
      process.exit(1);
    }
    try {
      const ok = withQueue((q) => q.resolve(id, outcome), selectedRoute);
      if (!ok) {
        process.stderr.write('[intake-guard error] Resolution failed\n');
        process.exit(1);
      }
    } catch {
      process.stderr.write('[intake-guard error] Resolve error\n');
      process.exit(1);
    }
  } else if (mode === 'replay') {
    const targetFile = args[1];
    if (args.length !== 2 || !targetFile) {
      process.stderr.write('[intake-guard error] Usage: [--route primary|secondary] replay <file>\n');
      process.exit(1);
    }
    try {
      const raw = openReplayBoundedSync(targetFile);
      const item = withQueue((q) => q.enqueue(raw), selectedRoute);
      process.stdout.write(JSON.stringify({ id: item.id, state: item.state }) + '\n');
    } catch (err) {
      if (err instanceof RecordingQueueError) {
        process.stderr.write(`[intake-guard error] Replay queue error: ${err.code}\n`);
      } else {
        process.stderr.write('[intake-guard error] Replay error\n');
      }
      process.exit(1);
    }
  } else if (mode !== undefined) {
    process.stderr.write('[intake-guard error] Unknown command. Usage: [--route primary|secondary] queue-status | resolve <id> <outcome> | replay <file>\n');
    process.exit(1);
  } else {
    try {
      const config = loadConfig(process.env);
      process.umask(0o077);

      let primaryQueue = null;
      let secondaryQueue = null;

      try {
        primaryQueue = openRecordingQueue(config.queuePath);
        secondaryQueue = openRecordingQueue(config.secondaryQueuePath);
      } catch (err) {
        if (primaryQueue) {
          try { primaryQueue.close(); } catch {}
        }
        throw err;
      }

      config.queues = new Map([
        [config.primaryPath, primaryQueue],
        [config.secondaryPath, secondaryQueue],
      ]);

      const server = createIntakeServer(config);
      let primaryWorker = null;
      let secondaryWorker = null;
      let shuttingDown = false;
      let shutdownPromise = null;

      const gracefulShutdown = () => {
        if (shutdownPromise) return shutdownPromise;
        shuttingDown = true;

        shutdownPromise = (async () => {
          const serverClose = new Promise((resolve) => {
            const timer = setTimeout(() => server.closeAllConnections(), 2500);
            server.close(() => {
              clearTimeout(timer);
              resolve();
            });
          });
          await Promise.all([
            serverClose,
            primaryWorker?.stop(),
            secondaryWorker?.stop(),
          ]);
          try { primaryQueue.close(); } catch {}
          try { secondaryQueue.close(); } catch {}
        })();

        return shutdownPromise;
      };

      const handleSignal = () => {
        gracefulShutdown().then(() => {
          process.exit(0);
        }).catch(() => {
          process.exit(1);
        });
      };

      process.on('SIGINT', handleSignal);
      process.on('SIGTERM', handleSignal);

      server.on('error', () => {
        process.stderr.write('[intake-guard error] Server error\n');
        if (!shuttingDown) {
          try { primaryQueue.close(); } catch {}
          try { secondaryQueue.close(); } catch {}
          process.exit(1);
        }
      });

      server.listen(config.port, config.host, () => {
        if (!primaryWorker) {
          primaryWorker = startRecordingWorker(primaryQueue, {
            upstreamOrigin: config.upstreamOrigin,
            primaryPath: config.primaryPath,
            dispatchTimeoutMs: 20000,
            pollMs: 250,
            onError: () => {
              process.stderr.write('[intake-guard error] Worker dispatch error\n');
            },
          });
        }
        if (!secondaryWorker) {
          secondaryWorker = startRecordingWorker(secondaryQueue, {
            upstreamOrigin: config.upstreamOrigin,
            primaryPath: config.secondaryPath,
            dispatchTimeoutMs: 20000,
            pollMs: 250,
            onError: () => {
              process.stderr.write('[intake-guard error] Worker dispatch error\n');
            },
          });
        }
      });
    } catch {
      process.stderr.write('[intake-guard error] Init error\n');
      process.exit(1);
    }
  }
}
