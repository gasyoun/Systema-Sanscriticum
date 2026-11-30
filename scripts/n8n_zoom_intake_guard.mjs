import http from 'node:http';
import { createHmac, timingSafeEqual } from 'node:crypto';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const MAX_BODY_BYTES = 2 * 1024 * 1024;
const DEFAULT_DEADLINE_MS = 2400;
const MAX_SKEW_SECONDS = 300;
const UTF8_DEC = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });
const UPSTREAM_AGENT = new http.Agent({ keepAlive: false });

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

  return {
    host,
    port: portStr ? Number(portStr) : 8787,
    routes,
    upstreamOrigin: new URL(origin).origin,
    now: Date.now,
    deadlineMs: DEFAULT_DEADLINE_MS,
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
    let upReq = null;
    const ac = new AbortController();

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
      ac.abort();
    }, config.deadlineMs ?? DEFAULT_DEADLINE_MS);

    res.on('finish', () => clearTimeout(timer));
    res.on('close', () => {
      clearTimeout(timer);
      if (!ac.signal.aborted) ac.abort();
      if (upReq && !upReq.destroyed) upReq.destroy();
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
      if (done || ac.signal.aborted) return;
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
        upReq = http.request(new URL(req.url, config.upstreamOrigin), {
          method: 'POST',
          agent: UPSTREAM_AGENT,
          signal: ac.signal,
          headers: { 'Content-Type': 'application/json', 'Content-Length': raw.length },
        }, (upRes) => {
          const sc = upRes.statusCode || 502;
          upRes.resume();
          upRes.on('error', () => {});
          if (sc === 200 || sc === 204) return end(sc);
          return end(sc >= 500 && sc < 600 ? 503 : 502, sc >= 500 && sc < 600 ? 'Service Unavailable' : 'Bad Gateway');
        });

        upReq.on('error', (err) => {
          if (ac.signal.aborted) return end(504, 'Gateway Timeout');
          const code = err?.code;
          return end(code === 'ECONNREFUSED' || code === 'ECONNRESET' ? 503 : 502, code === 'ECONNREFUSED' || code === 'ECONNRESET' ? 'Service Unavailable' : 'Bad Gateway');
        });

        upReq.end(raw);
        return;
      }

      return end(204);
    });
  });
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  try {
    const config = loadConfig(process.env);
    const server = createIntakeServer(config);
    server.listen(config.port, config.host);
    server.on('error', () => {
      process.stderr.write('[intake-guard error] Server error\n');
      process.exitCode = 1;
    });
  } catch {
    process.stderr.write('[intake-guard error] Init error\n');
    process.exitCode = 1;
  }
}
