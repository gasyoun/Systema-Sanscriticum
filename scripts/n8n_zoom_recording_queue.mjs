import { DatabaseSync } from 'node:sqlite';
import http from 'node:http';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

export class RecordingQueueError extends Error {
  constructor(code, message) {
    super(message);
    this.name = 'RecordingQueueError';
    this.code = code;
  }
}

const UTF8_DEC = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });

function parseAndValidate(raw) {
  if (!Buffer.isBuffer(raw) || raw.length === 0 || raw.length > 2 * 1024 * 1024) {
    throw new RecordingQueueError('BAD_RECORDING', 'Invalid buffer length');
  }
  let json;
  try {
    const text = UTF8_DEC.decode(raw);
    json = JSON.parse(text);
  } catch {
    throw new RecordingQueueError('BAD_RECORDING', 'Invalid JSON or UTF-8');
  }

  if (json?.event !== 'recording.completed') {
    throw new RecordingQueueError('BAD_RECORDING', 'Unexpected or missing event type');
  }

  const payload = json?.payload;
  const accountId = payload?.account_id;
  const uuid = payload?.object?.uuid;
  const files = payload?.object?.recording_files;

  // Exact non-empty string check: no surrounding whitespace allowed (trim equality)
  const isExactNonEmptyStr = (s, max = 256) =>
    typeof s === 'string' && s.length > 0 && s.trim() === s && Buffer.byteLength(s, 'utf8') <= max;

  if (
    !isExactNonEmptyStr(accountId) ||
    !isExactNonEmptyStr(uuid) ||
    !Array.isArray(files) ||
    files.length === 0 ||
    files.length > 512
  ) {
    throw new RecordingQueueError('BAD_RECORDING', 'Invalid payload structure');
  }

  const fileIds = new Set();
  for (const f of files) {
    const fid = f?.id;
    if (!isExactNonEmptyStr(fid)) {
      throw new RecordingQueueError('BAD_RECORDING', 'Invalid recording file ID');
    }
    fileIds.add(fid);
  }

  const sortedIds = Array.from(fileIds).sort();
  const canonical = JSON.stringify([accountId, uuid, sortedIds]);
  const id = crypto.createHash('sha256').update(canonical).digest('hex');
  const fileHashes = sortedIds.map((fid) =>
    crypto.createHash('sha256').update(JSON.stringify([accountId, fid])).digest('hex')
  );
  return { id, fileHashes };
}

export function openRecordingQueue(dbPath, { maxOutstanding = 256 } = {}) {
  if (typeof dbPath !== 'string' || !path.isAbsolute(dbPath)) {
    throw new Error('dbPath must be an absolute path');
  }
  if (!Number.isSafeInteger(maxOutstanding) || maxOutstanding <= 0) {
    throw new Error('maxOutstanding must be a positive safe integer');
  }

  const parentDir = path.dirname(dbPath);
  const parentStat = fs.lstatSync(parentDir);
  if (
    !parentStat.isDirectory() ||
    parentStat.isSymbolicLink() ||
    (parentStat.mode & 0o777) !== 0o700 ||
    parentStat.uid !== process.getuid()
  ) {
    throw new Error('Immediate parent directory must be an existing non-symlink private directory owned by current process');
  }

  // Direct lstatSync catching only ENOENT to avoid missing dangling symlinks
  try {
    const dbStat = fs.lstatSync(dbPath);
    if (!dbStat.isFile() || dbStat.isSymbolicLink() || (dbStat.mode & 0o077) !== 0 || dbStat.uid !== process.getuid()) {
      throw new Error('Existing DB must be a regular private non-symlink file owned by current process');
    }
  } catch (err) {
    if (err?.code !== 'ENOENT') {
      throw err;
    }
  }

  const db = new DatabaseSync(dbPath);
  try {
    db.exec('PRAGMA busy_timeout = 100;');
    const jm = db.prepare('PRAGMA journal_mode = WAL;').get();
    const jmVal = (jm?.journal_mode || Object.values(jm || {})[0] || '').toString().toLowerCase();
    if (jmVal !== 'wal') {
      throw new Error(`Failed to initialize WAL mode (got ${jmVal})`);
    }

    db.exec('PRAGMA synchronous = FULL;');
    const syncRes = db.prepare('PRAGMA synchronous;').get();
    const syncVal = Number(syncRes?.synchronous ?? Object.values(syncRes || {})[0]);
    // SQLite synchronous: 2 is FULL, 3 is EXTRA
    if (syncVal !== 2 && syncVal !== 3) {
      throw new Error(`Failed to verify FULL synchronous mode (got ${syncVal})`);
    }

    db.exec(`
      CREATE TABLE IF NOT EXISTS queue_jobs (
        id TEXT PRIMARY KEY,
        state TEXT NOT NULL,
        raw BLOB,
        created_at INTEGER NOT NULL,
        available_at INTEGER NOT NULL
      );
      CREATE TABLE IF NOT EXISTS file_tombstones (
        file_hash TEXT PRIMARY KEY,
        job_id TEXT NOT NULL
      );
      CREATE INDEX IF NOT EXISTS idx_queue_jobs_pending_claim
        ON queue_jobs (available_at, created_at)
        WHERE state = 'pending';
      CREATE INDEX IF NOT EXISTS idx_queue_jobs_active_count
        ON queue_jobs (state)
        WHERE state != 'handed_off';
    `);
  } catch (err) {
    try {
      db.close();
    } catch {}
    throw err;
  }

  let closed = false;

  const runTx = (fn) => {
    db.exec('BEGIN IMMEDIATE');
    try {
      const res = fn();
      db.exec('COMMIT');
      return res;
    } catch (err) {
      try {
        db.exec('ROLLBACK');
      } catch {}
      throw err;
    }
  };

  const stmtGetJob = db.prepare('SELECT state FROM queue_jobs WHERE id = ?');
  const stmtCountActive = db.prepare("SELECT COUNT(*) as count FROM queue_jobs WHERE state != 'handed_off'");
  const stmtInsertJob = db.prepare('INSERT INTO queue_jobs (id, state, raw, created_at, available_at) VALUES (?, ?, ?, ?, ?)');
  const stmtCheckTombstone = db.prepare('SELECT job_id FROM file_tombstones WHERE file_hash = ?');
  const stmtInsertTombstone = db.prepare('INSERT INTO file_tombstones (file_hash, job_id) VALUES (?, ?)');
  const stmtClaim = db.prepare(
    "SELECT id, raw FROM queue_jobs WHERE state = 'pending' AND available_at <= ? ORDER BY available_at ASC, created_at ASC LIMIT 1"
  );
  const stmtUpdateState = db.prepare('UPDATE queue_jobs SET state = ? WHERE id = ?');
  const stmtComplete = db.prepare("UPDATE queue_jobs SET state = 'handed_off', raw = NULL WHERE id = ? AND state = 'inflight'");
  const stmtHold = db.prepare("UPDATE queue_jobs SET state = 'held' WHERE id = ? AND state = 'inflight'");
  const stmtRetryCooldown = db.prepare("UPDATE queue_jobs SET state = 'pending', available_at = ? WHERE id = ? AND state = 'inflight'");
  // Retains all active/held rows plus caps terminal handed_off history to 1000 latest rows
  const stmtList = db.prepare(`
    SELECT id, state, created_at, available_at FROM (
      SELECT id, state, created_at, available_at FROM queue_jobs WHERE state != 'handed_off'
      UNION ALL
      SELECT id, state, created_at, available_at FROM (
        SELECT id, state, created_at, available_at FROM queue_jobs WHERE state = 'handed_off' ORDER BY created_at DESC LIMIT 1000
      )
    ) ORDER BY created_at ASC
  `);
  const stmtResolve = db.prepare("UPDATE queue_jobs SET state = ? WHERE id = ? AND state IN ('held', 'inflight')");
  const stmtClearRaw = db.prepare('UPDATE queue_jobs SET raw = NULL WHERE id = ?');

  return {
    enqueue(raw) {
      const { id, fileHashes } = parseAndValidate(raw);
      return runTx(() => {
        const existing = stmtGetJob.get(id);
        if (existing) {
          return { id, state: existing.state };
        }
        for (const fh of fileHashes) {
          const mapping = stmtCheckTombstone.get(fh);
          if (mapping && mapping.job_id !== id) {
            throw new RecordingQueueError('CONFLICT', 'File already claimed by different job');
          }
        }
        const { count } = stmtCountActive.get();
        if (count >= maxOutstanding) {
          throw new RecordingQueueError('FULL', 'Queue capacity reached');
        }
        const now = Date.now();
        stmtInsertJob.run(id, 'pending', raw, now, now);
        for (const fh of fileHashes) {
          stmtInsertTombstone.run(fh, id);
        }
        return { id, state: 'pending' };
      });
    },

    claim() {
      return runTx(() => {
        const row = stmtClaim.get(Date.now());
        if (!row) {
          return null;
        }
        stmtUpdateState.run('inflight', row.id);
        return { id: row.id, raw: row.raw };
      });
    },

    complete(id) {
      return runTx(() => stmtComplete.run(id).changes > 0);
    },

    hold(id) {
      return runTx(() => stmtHold.run(id).changes > 0);
    },

    retryBeforeConnection(id) {
      return runTx(() => stmtRetryCooldown.run(Date.now() + 1000, id).changes > 0);
    },

    list() {
      return stmtList.all();
    },

    resolve(id, outcome) {
      if (outcome !== 'handed_off' && outcome !== 'not_started') {
        throw new Error("Invalid resolution outcome; must be 'handed_off' or 'not_started'");
      }
      const targetState = outcome === 'not_started' ? 'pending' : 'handed_off';
      return runTx(() => {
        const res = stmtResolve.run(targetState, id);
        if (targetState === 'handed_off' && res.changes > 0) {
          stmtClearRaw.run(id);
        }
        return res.changes > 0;
      });
    },

    close() {
      if (closed) return;
      closed = true;
      db.close();
    }
  };
}

export function startRecordingWorker(queue, {
  upstreamOrigin,
  primaryPath,
  dispatchTimeoutMs = 20000,
  pollMs = 250,
  onError = () => {}
}) {
  const url = new URL(primaryPath, upstreamOrigin);
  let stopped = false;
  let timer = null;
  let runningDispatch = null;

  async function dispatch({ id, raw }) {
    let connected = false;
    let settled = false;

    return new Promise((resolve) => {
      let timeoutHandle = null;
      let req = null;

      const finishOnce = (action) => {
        if (settled) return;
        settled = true;
        if (timeoutHandle) {
          clearTimeout(timeoutHandle);
          timeoutHandle = null;
        }
        try {
          action();
        } catch {
          onError('DISPATCH_STATE_ERROR');
        }
        resolve();
      };

      // The deadline includes DNS, connect, request and response headers.
      timeoutHandle = setTimeout(() => {
        if (req && !req.destroyed) {
          req.destroy(new Error('TIMEOUT'));
        }
        finishOnce(() => {
          queue.hold(id);
          onError('UPSTREAM_TIMEOUT');
        });
      }, dispatchTimeoutMs);

      try {
        req = http.request(url, {
          method: 'POST',
          agent: false,
          headers: {
            'content-type': 'application/json',
            'content-length': raw.length,
            'x-systema-zoom-delivery-id': id
          }
        });
      } catch {
        finishOnce(() => {
          queue.hold(id);
          onError('REQUEST_CONSTRUCTION_ERROR');
        });
        return;
      }

      req.on('socket', (socket) => {
        if (socket.connecting) {
          socket.once('connect', () => {
            connected = true;
          });
        } else {
          connected = true;
        }
      });

      req.on('response', (res) => {
        const ok = res.statusCode === 200 || res.statusCode === 204;
        res.on('error', () => {});
        res.destroy();
        finishOnce(() => {
          if (ok) {
            queue.complete(id);
          } else {
            queue.hold(id);
            onError('UPSTREAM_STATUS_NON_SUCCESS');
          }
        });
      });

      req.on('error', (err) => {
        finishOnce(() => {
          if (!connected && err?.code === 'ECONNREFUSED') {
            queue.retryBeforeConnection(id);
          } else {
            queue.hold(id);
          }
          onError('UPSTREAM_REQUEST_ERROR');
        });
      });

      try {
        req.end(raw);
      } catch {
        req.destroy();
        finishOnce(() => {
          queue.hold(id);
          onError('UPSTREAM_WRITE_ERROR');
        });
      }
    });
  }

  async function step() {
    if (stopped) return;
    try {
      const item = queue.claim();
      if (item) {
        runningDispatch = dispatch(item);
        await runningDispatch;
        runningDispatch = null;
      }
    } catch {
      onError('WORKER_STEP_ERROR');
    } finally {
      if (!stopped) {
        timer = setTimeout(step, pollMs);
      }
    }
  }

  timer = setTimeout(step, pollMs);

  return {
    async stop() {
      stopped = true;
      if (timer) {
        clearTimeout(timer);
        timer = null;
      }
      if (runningDispatch) await runningDispatch;
    }
  };
}
