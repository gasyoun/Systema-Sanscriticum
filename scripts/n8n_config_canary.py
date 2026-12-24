#!/usr/bin/env python3
"""n8n config canary (H9028) - snapshot, diff and lint ACTIVE n8n workflows.

WHY. The n8n UI autosaves a workflow whenever a human merely opens a node and
clicks away. A bad autosave silently wipes node parameters (an input becomes
an empty string, an options object loses its keys), and the workflow keeps
being active - so the damage is invisible until a run fails or, worse, runs
with defaults. This canary takes a nightly snapshot of every ACTIVE workflow,
diffs it against a golden baseline and lints the result. A suspicious diff
(parameter lost / emptied, node or connection removed) pages through the
standing backup alert sink (backup_alert.py -> Telegram) instead of waiting
for a human to notice.

WHAT IS COMPARED. Per active workflow: name, triggerCount, every node's
name/type/typeVersion/parameters/credentials-name/behaviour flags and the
connection edge set. Sticky notes, node positions and internal ids are
volatile bookkeeping and are dropped before comparison. Parameters are
canonicalised (sorted keys) and compared leaf by leaf.

VERDICTS (per run).
  clean             - no findings.
  drift-accepted    - warnings/info only; the golden baseline ADVANCES.
  alert             - at least one critical finding; the golden baseline is
                      KEPT, so the condition stays visible until it is fixed
                      or a human runs --accept. Telegram is deduplicated by
                      the finding fingerprint.
  initialized       - first run: golden written from the live estate.
  accepted          - --accept: the current estate becomes the new golden.

SAFETY. Values are never printed: a diff line carries the field path and a
shape (``str(len=42) -> str(len=0)``), because n8n parameters can hold tokens.
The database is opened read-only; this script never writes to n8n.

USAGE.
  n8n_config_canary.py                     # nightly run (systemd timer)
  n8n_config_canary.py --selftest          # hermetic positive+negative tests
  n8n_config_canary.py --accept            # re-baseline after human review
  n8n_config_canary.py --export X.json --state-dir /tmp/c --json

Exit codes: 0 ok, 2 alert, 3 operational error, 1 selftest failure.
"""

from __future__ import annotations

import argparse
import glob
import hashlib
import json
import os
import re
import shlex
import socket
import sqlite3
import subprocess
import sys
import tempfile
from datetime import datetime, timezone

DEFAULT_DB = "/opt/n8n/storage/database.sqlite"
DEFAULT_STATE_DIR = "/opt/n8n/backups/canary"
DEFAULT_ALERT = "/usr/local/sbin/systema-backup/backup_alert.py"
DEFAULT_KEEP = 14

SEV_CRIT = "critical"
SEV_WARN = "warning"
SEV_INFO = "info"

EXIT_OK = 0
EXIT_SELFTEST = 1
EXIT_ALERT = 2
EXIT_ERROR = 3

STICKY_TYPE = "n8n-nodes-base.stickyNote"
# Node types that legitimately carry no parameters at all. n8n-nodes-base.merge
# runs its default append mode on empty parameters; toolThink is a built-in
# agent tool that has no parameters by design (ZL6 adjudication, 16-12-2026).
NO_PARAM_OK = {"n8n-nodes-base.noOp", "n8n-nodes-base.start",
               "n8n-nodes-base.merge", "@n8n/n8n-nodes-langchain.toolThink"}

_MISSING = object()

_EXPR_RE = re.compile(
    r"\$\(\s*['\"]([^'\"]+)['\"]\s*\)"          # $('Node Name')
    r"|\$node\[\s*['\"]([^'\"]+)['\"]\s*\]"     # $node["Node Name"]
)


class CanaryError(Exception):
    """Operational failure - exit 3, never a verdict."""


# --------------------------------------------------------------------------
# small helpers
# --------------------------------------------------------------------------

def now_utc():
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def stamp_compact():
    return datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%S%fZ")


def load_json(path):
    if not os.path.exists(path):
        return None
    try:
        with open(path, encoding="utf-8") as fh:
            return json.load(fh)
    except (OSError, ValueError) as exc:
        raise CanaryError(f"cannot read {path}: {exc}") from exc


def save_json(path, data):
    tmp = f"{path}.tmp.{os.getpid()}"
    with open(tmp, "w", encoding="utf-8") as fh:
        json.dump(data, fh, ensure_ascii=False, indent=1, sort_keys=True)
        fh.write("\n")
    os.replace(tmp, path)


def _canon(value):
    """JSON canonical form: dict keys sorted, lists keep order."""
    if isinstance(value, dict):
        return {str(k): _canon(v) for k, v in sorted(value.items(), key=lambda kv: str(kv[0]))}
    if isinstance(value, list):
        return [_canon(v) for v in value]
    return value


def _json_field(raw):
    if raw is None:
        return None
    if isinstance(raw, (dict, list)):
        return raw
    try:
        return json.loads(raw)
    except (TypeError, ValueError):
        return raw


def _shape(value):
    """Type/shape only - NEVER the value (parameters can hold secrets)."""
    if isinstance(value, str):
        return f"str(len={len(value)})"
    if isinstance(value, bool):
        return f"bool({value})"
    if isinstance(value, (int, float)):
        return f"num({value})"
    if isinstance(value, dict):
        return f"dict(n_keys={len(value)})"
    if isinstance(value, list):
        return f"list(len={len(value)})"
    return type(value).__name__


def _is_empty(value):
    return value is None or value == "" or value == {} or value == []


def _leaves(value, prefix=()):
    """Yield (path-tuple, leaf) for every leaf; empty containers are leaves."""
    if isinstance(value, dict) and value:
        for key in sorted(value, key=str):
            yield from _leaves(value[key], prefix + (key,))
    elif isinstance(value, list) and value:
        for idx, item in enumerate(value):
            yield from _leaves(item, prefix + (idx,))
    else:
        yield prefix, value


def _finding(sev, code, wf_id, wf_name, node=None, path=None, detail=""):
    return {
        "severity": sev,
        "code": code,
        "workflow_id": wf_id,
        "workflow": wf_name,
        "node": node,
        "path": path,
        "detail": detail,
    }


# --------------------------------------------------------------------------
# export: live read-only DB or a fixture file
# --------------------------------------------------------------------------

DB_COLUMNS = ("id, name, active, nodes, connections, settings, triggerCount, isArchived")


def load_db_rows(db_path):
    if not os.path.exists(db_path):
        raise CanaryError(f"n8n database not found: {db_path}")
    uri = "file:" + db_path.replace("\\", "/") + "?mode=ro"
    try:
        con = sqlite3.connect(uri, uri=True, timeout=30)
    except sqlite3.Error as exc:
        raise CanaryError(f"cannot open {db_path} read-only: {exc}") from exc
    try:
        cur = con.execute(f"SELECT {DB_COLUMNS} FROM workflow_entity")
        names = [d[0] for d in cur.description]
        return [dict(zip(names, row)) for row in cur.fetchall()]
    except sqlite3.Error as exc:
        raise CanaryError(
            f"cannot read workflow_entity from {db_path}: {exc} "
            "(n8n schema drift? check the table/columns)"
        ) from exc
    finally:
        con.close()


def read_export(args):
    if args.export:
        data = load_json(args.export)
        if data is None:
            raise CanaryError(f"export file not found: {args.export}")
        if isinstance(data, dict) and isinstance(data.get("workflows"), list):
            rows = data["workflows"]
        elif isinstance(data, list):
            rows = data
        else:
            raise CanaryError(
                f"{args.export}: expected a workflow list or {{'workflows': [...]}}"
            )
    else:
        rows = load_db_rows(args.db or DEFAULT_DB)
    return snapshot(rows)


# --------------------------------------------------------------------------
# normalization
# --------------------------------------------------------------------------

NODE_FLAGS = ("disabled", "alwaysOutputData", "executeOnce", "retryOnFail",
              "continueOnFail", "onError")


def normalize_workflow(row):
    nodes_raw = _json_field(row.get("nodes")) or []
    conns_raw = _json_field(row.get("connections")) or {}
    settings = _json_field(row.get("settings")) or {}

    nodes = []
    for node in nodes_raw if isinstance(nodes_raw, list) else []:
        if not isinstance(node, dict) or node.get("type") == STICKY_TYPE:
            continue
        item = {
            "name": node.get("name"),
            "type": node.get("type"),
            "typeVersion": node.get("typeVersion"),
            "parameters": _canon(node.get("parameters") or {}),
        }
        creds = node.get("credentials") or {}
        if isinstance(creds, dict) and creds:
            item["credentials"] = {
                str(k): (v or {}).get("name") if isinstance(v, dict) else v
                for k, v in sorted(creds.items())
            }
        for flag in NODE_FLAGS:
            if node.get(flag):
                item[flag] = node.get(flag)
        nodes.append(item)
    nodes.sort(key=lambda n: (str(n.get("name")), str(n.get("type"))))

    connections = {}
    for src, by_type in (conns_raw or {}).items():
        if not isinstance(by_type, dict):
            continue
        per_type = {}
        for ctype, outputs in by_type.items():
            per_type[str(ctype)] = [
                [t.get("node") for t in (out or []) if isinstance(t, dict) and t.get("node")]
                for out in (outputs or [])
            ]
        connections[str(src)] = per_type

    wf = {
        "id": row.get("id"),
        "name": row.get("name"),
        "triggerCount": row.get("triggerCount"),
        "nodes": nodes,
        "connections": connections,
    }
    if settings:
        wf["settings"] = _canon(settings)
    return wf


def snapshot(rows):
    workflows = {}
    known = {}
    for row in rows:
        if not isinstance(row, dict) or not row.get("id"):
            continue
        active = row.get("active", True)
        archived = row.get("isArchived", False)
        known[row["id"]] = {"name": row.get("name"), "active": bool(active)}
        if active and not archived:
            workflows[row["id"]] = normalize_workflow(row)
    return {"generated_at": now_utc(), "workflows": workflows, "known_ids": known}


# --------------------------------------------------------------------------
# diff
# --------------------------------------------------------------------------

def diff_tree(kind, old, new, wf, node=None):
    findings = []
    old_leaves = dict(_leaves(old))
    new_leaves = dict(_leaves(new))
    paths = set(old_leaves) | set(new_leaves)
    for path in sorted(paths, key=lambda p: tuple(map(str, p))):
        ov = old_leaves.get(path, _MISSING)
        nv = new_leaves.get(path, _MISSING)
        if ov is not _MISSING and nv is not _MISSING and ov == nv:
            continue
        pretty = f"{kind}." + ".".join(str(p) for p in path) if path else f"({kind})"
        prefix = kind.upper()
        if ov is _MISSING:
            sev, code, detail = SEV_INFO, f"{prefix}_ADDED", _shape(nv)
        elif nv is _MISSING:
            detail = "was " + _shape(ov)
            if _is_empty(ov):
                sev, code = SEV_INFO, f"{prefix}_DROPPED"
            else:
                sev, code = SEV_CRIT, f"{prefix}_LOST"
        elif _is_empty(nv) and not _is_empty(ov):
            sev, code = SEV_CRIT, f"{prefix}_EMPTIED"
            detail = f"{_shape(ov)} -> {_shape(nv)}"
        elif _is_empty(ov) and not _is_empty(nv):
            sev, code = SEV_WARN, f"{prefix}_FILLED"
            detail = f"{_shape(ov)} -> {_shape(nv)}"
        else:
            sev, code = SEV_WARN, f"{prefix}_CHANGED"
            detail = f"{_shape(ov)} -> {_shape(nv)}"
        findings.append(_finding(sev, code, wf.get("id"), wf.get("name"), node=node,
                                 path=pretty, detail=detail))
    return findings


def _edges(connections):
    edges = set()
    for src, by_type in (connections or {}).items():
        for ctype, outputs in (by_type or {}).items():
            for idx, targets in enumerate(outputs or []):
                for target in targets or []:
                    edges.add((src, ctype, idx, target))
    return edges


def diff_workflow(old, new):
    findings = []
    wf_id, wf_name = new.get("id"), new.get("name")
    if old.get("name") != new.get("name"):
        findings.append(_finding(SEV_WARN, "WF_RENAMED", wf_id, wf_name,
                                 detail=f"{old.get('name')!r} -> {new.get('name')!r}"))
    if old.get("triggerCount") != new.get("triggerCount"):
        findings.append(_finding(SEV_WARN, "WF_TRIGGER_COUNT", wf_id, wf_name,
                                 detail=f"{old.get('triggerCount')} -> {new.get('triggerCount')}"))

    old_nodes = {n.get("name"): n for n in old.get("nodes") or []}
    new_nodes = {n.get("name"): n for n in new.get("nodes") or []}
    for name in sorted(set(old_nodes) - set(new_nodes), key=str):
        findings.append(_finding(SEV_CRIT, "NODE_REMOVED", wf_id, wf_name, node=name,
                                 detail=old_nodes[name].get("type") or ""))
    for name in sorted(set(new_nodes) - set(old_nodes), key=str):
        findings.append(_finding(SEV_WARN, "NODE_ADDED", wf_id, wf_name, node=name,
                                 detail=new_nodes[name].get("type") or ""))
    for name in sorted(set(old_nodes) & set(new_nodes), key=str):
        a, b = old_nodes[name], new_nodes[name]
        if a.get("type") != b.get("type"):
            findings.append(_finding(SEV_CRIT, "NODE_TYPE_CHANGED", wf_id, wf_name, node=name,
                                     detail=f"{a.get('type')} -> {b.get('type')}"))
        if a.get("typeVersion") != b.get("typeVersion"):
            findings.append(_finding(SEV_WARN, "NODE_TYPEVERSION", wf_id, wf_name, node=name,
                                     detail=f"{a.get('typeVersion')} -> {b.get('typeVersion')}"))
        if a.get("credentials") != b.get("credentials"):
            findings += diff_tree("credentials", a.get("credentials") or {},
                                  b.get("credentials") or {}, new, node=name)
        findings += diff_tree("parameters", a.get("parameters") or {},
                              b.get("parameters") or {}, new, node=name)

    old_edges, new_edges = _edges(old.get("connections")), _edges(new.get("connections"))
    for edge in sorted(old_edges - new_edges):
        findings.append(_finding(SEV_CRIT, "CONN_LOST", wf_id, wf_name,
                                 detail=f"{edge[0]} -> {edge[3]} ({edge[1]}[{edge[2]}])"))
    for edge in sorted(new_edges - old_edges):
        findings.append(_finding(SEV_WARN, "CONN_ADDED", wf_id, wf_name,
                                 detail=f"{edge[0]} -> {edge[3]} ({edge[1]}[{edge[2]}])"))
    return findings


def diff_snapshots(old, new):
    findings = []
    old_wfs = old.get("workflows") or {}
    new_wfs = new.get("workflows") or {}
    known = new.get("known_ids") or {}
    for wf_id in sorted(set(old_wfs) - set(new_wfs)):
        name = old_wfs[wf_id].get("name")
        if wf_id in known:
            findings.append(_finding(SEV_WARN, "WF_DEACTIVATED", wf_id, name))
        else:
            findings.append(_finding(SEV_CRIT, "WF_DELETED", wf_id, name))
    for wf_id in sorted(set(new_wfs) - set(old_wfs)):
        findings.append(_finding(SEV_INFO, "WF_ADDED", wf_id, new_wfs[wf_id].get("name")))
    for wf_id in sorted(set(old_wfs) & set(new_wfs)):
        findings += diff_workflow(old_wfs[wf_id], new_wfs[wf_id])
    return findings


# --------------------------------------------------------------------------
# lint (golden-independent structural checks)
# --------------------------------------------------------------------------

def _is_trigger_type(node_type):
    t = (node_type or "").lower()
    return "trigger" in t or "webhook" in t or t.endswith(".start")


def _strings(value):
    if isinstance(value, dict):
        for item in value.values():
            yield from _strings(item)
    elif isinstance(value, list):
        for item in value:
            yield from _strings(item)
    elif isinstance(value, str):
        yield value


def _expr_refs(value):
    refs = []
    for text in _strings(value):
        for match in _EXPR_RE.finditer(text):
            refs.append((match.group(1) or match.group(2),
                         text.startswith("=") or "{{" in text))
    return refs


def lint_workflow(wf):
    findings = []
    wf_id, wf_name = wf.get("id"), wf.get("name")
    names = [n.get("name") for n in wf.get("nodes") or []]
    if len(names) != len(set(names)):
        findings.append(_finding(SEV_CRIT, "LINT_DUP_NODE_NAME", wf_id, wf_name,
                                 detail="duplicate node names"))
    nodes = {n.get("name"): n for n in wf.get("nodes") or []}
    if wf.get("nodes") and not any(_is_trigger_type(n.get("type")) for n in wf.get("nodes")):
        findings.append(_finding(SEV_WARN, "LINT_NO_TRIGGER", wf_id, wf_name,
                                 detail="active workflow has no trigger node"))
    for src, ctype, idx, target in sorted(_edges(wf.get("connections"))):
        if src not in nodes:
            findings.append(_finding(SEV_CRIT, "LINT_DANGLING", wf_id, wf_name,
                                     detail=f"connection source {src!r} is not a node"))
        if target not in nodes:
            findings.append(_finding(SEV_CRIT, "LINT_DANGLING", wf_id, wf_name, node=target,
                                     detail=f"connection target {target!r} is not a node"))
    for node in wf.get("nodes") or []:
        name, ntype = node.get("name"), node.get("type")
        params = node.get("parameters") or {}
        if not params and not _is_trigger_type(ntype) and ntype not in NO_PARAM_OK:
            findings.append(_finding(SEV_WARN, "LINT_EMPTY_PARAMS", wf_id, wf_name,
                                     node=name, detail=ntype or ""))
        for ref, is_expr in _expr_refs(params):
            if ref in nodes:
                continue
            sev = SEV_CRIT if is_expr else SEV_WARN
            findings.append(_finding(sev, "LINT_EXPR_NODE_REF", wf_id, wf_name, node=name,
                                     detail=f"expression references missing node {ref!r}"))
    return findings


def lint_snapshot(snap):
    findings = []
    for wf_id in sorted(snap.get("workflows") or {}):
        findings += lint_workflow(snap["workflows"][wf_id])
    return findings


# --------------------------------------------------------------------------
# alerting
# --------------------------------------------------------------------------

def fingerprint(findings):
    payload = sorted(
        (f["code"], f["workflow_id"] or "", f["node"] or "", f["path"] or "")
        for f in findings
    )
    return hashlib.sha256(json.dumps(payload).encode()).hexdigest()[:16]


def format_alert(host, golden_at, findings):
    crit = [f for f in findings if f["severity"] == SEV_CRIT]
    subject = f"n8n config canary: {len(crit)} critical finding(s) on {host}"
    lines = [f"Golden baseline: {golden_at}", ""]
    for f in crit[:20]:
        loc = f"wf={f['workflow']!r}"
        if f.get("node"):
            loc += f" node={f['node']!r}"
        if f.get("path"):
            loc += f" path={f['path']}"
        lines.append(f"- {f['code']} {loc}: {f.get('detail', '')}")
    if len(crit) > 20:
        lines.append(f"... and {len(crit) - 20} more")
    lines += [
        "",
        "Golden NOT advanced. Fix the workflow (re-save it in the UI) and re-run,",
        "or run `n8n_config_canary.py --accept` after a human review.",
    ]
    return subject, "\n".join(lines)


def send_alert(args, subject, body):
    alert = args.alert_cmd
    env = dict(os.environ, ALERT_SUBJECT=subject, ALERT_LEVEL="ERROR",
               ALERT_KIND="n8n-config-canary")
    try:
        if alert:
            argv = list(alert) if isinstance(alert, (list, tuple)) else shlex.split(alert)
            proc = subprocess.run(argv, input=body, text=True, capture_output=True,
                                  timeout=120, env=env)
        else:
            if not os.path.exists(DEFAULT_ALERT):
                print(f"n8n_config_canary: alert sink missing: {DEFAULT_ALERT}", file=sys.stderr)
                return False
            proc = subprocess.run([DEFAULT_ALERT, "ERROR", "n8n-config-canary", subject, body],
                                  text=True, capture_output=True, timeout=120)
    except (OSError, subprocess.SubprocessError) as exc:
        print(f"n8n_config_canary: alert command failed: {exc}", file=sys.stderr)
        return False
    if proc.returncode != 0:
        print(f"n8n_config_canary: alert command exit {proc.returncode}: "
              f"{(proc.stderr or '').strip()[:300]}", file=sys.stderr)
        return False
    return True


# --------------------------------------------------------------------------
# report
# --------------------------------------------------------------------------

def format_report(ts, verdict, findings, alert_status=None):
    lines = [f"# n8n config canary {ts}", "", f"verdict: **{verdict}**"]
    if alert_status:
        lines.append(f"alert: {alert_status}")
    counts = {}
    for f in findings:
        counts[f["severity"]] = counts.get(f["severity"], 0) + 1
    if counts:
        lines.append("findings: " + ", ".join(f"{k}={v}" for k, v in sorted(counts.items())))
    lines.append("")
    if findings:
        lines.append("| sev | code | workflow | node | path | detail |")
        lines.append("|---|---|---|---|---|---|")
        for f in findings[:80]:
            cells = [f["severity"], f["code"], f["workflow"] or "", f["node"] or "",
                     f["path"] or "", f["detail"] or ""]
            lines.append("| " + " | ".join(str(c).replace("|", "\\|") for c in cells) + " |")
        if len(findings) > 80:
            lines.append(f"| ... | {len(findings) - 80} more | | | | |")
    return "\n".join(lines)


def rotate(history_dir, keep):
    if keep < 1:
        return
    files = sorted(glob.glob(os.path.join(history_dir, "*.json")))
    for path in files[:-keep]:
        try:
            os.remove(path)
        except OSError:
            pass


# --------------------------------------------------------------------------
# one run
# --------------------------------------------------------------------------

def run_once(args):
    ts = now_utc()
    state_dir = os.path.abspath(os.path.expanduser(args.state_dir or DEFAULT_STATE_DIR))
    history_dir = os.path.join(state_dir, "history")
    golden_path = os.path.join(state_dir, "golden.json")
    state_path = os.path.join(state_dir, "state.json")
    try:
        os.makedirs(history_dir, exist_ok=True)
        snap = read_export(args)
        golden = load_json(golden_path)
        state = load_json(state_path) or {}
    except (CanaryError, OSError) as exc:
        print(f"n8n_config_canary: {exc}", file=sys.stderr)
        return EXIT_ERROR

    findings = []
    if golden is None or args.accept:
        verdict = "initialized" if golden is None else "accepted"
        save_json(golden_path, {"golden_at": ts, "snapshot": snap})
        findings = lint_snapshot(snap)
    else:
        findings = diff_snapshots(golden.get("snapshot") or {}, snap) + lint_snapshot(snap)
        has_crit = any(f["severity"] == SEV_CRIT for f in findings)
        if has_crit:
            verdict = "alert"
        elif any(f["severity"] == SEV_WARN for f in findings):
            verdict = "drift-accepted"
        else:
            verdict = "clean"
        if not has_crit:
            save_json(golden_path, {"golden_at": ts, "snapshot": snap})

    crit = [f for f in findings if f["severity"] == SEV_CRIT]
    history_file = os.path.join(history_dir, stamp_compact() + ".json")
    save_json(history_file, {"ts": ts, "verdict": verdict, "findings": findings,
                             "snapshot": snap})
    rotate(history_dir, args.keep if args.keep is not None else DEFAULT_KEEP)

    alert_status = None
    if crit and not args.no_alert and not args.accept:
        fp = fingerprint(crit)
        if state.get("last_alert") == fp:
            alert_status = "dedup"
        else:
            subject, body = format_alert(socket.gethostname(), golden.get("golden_at", "none")
                                         if golden else "none", findings)
            if send_alert(args, subject, body):
                alert_status = "delivered"
                state["last_alert"] = fp
                state["last_alert_at"] = ts
            else:
                alert_status = "failed"
                state.pop("last_alert", None)
    elif not crit:
        state["last_alert"] = None
    if args.accept:
        state["last_alert"] = None

    state.update({"last_run": ts, "last_verdict": verdict,
                  "last_had_critical": bool(crit), "last_alert_status": alert_status})
    try:
        save_json(state_path, state)
    except OSError as exc:
        print(f"n8n_config_canary: cannot write state: {exc}", file=sys.stderr)

    if not args.quiet:
        print(format_report(ts, verdict, findings, alert_status))
    if args.json:
        print(json.dumps({
            "ts": ts, "verdict": verdict, "exit": EXIT_ALERT if crit else EXIT_OK,
            "critical": len(crit),
            "warning": sum(1 for f in findings if f["severity"] == SEV_WARN),
            "alert": alert_status, "history": history_file,
        }, ensure_ascii=False))
    return EXIT_ALERT if crit else EXIT_OK


# --------------------------------------------------------------------------
# selftest - hermetic, positive AND negative
# --------------------------------------------------------------------------

_SINK = """import os, sys
body = sys.stdin.read()
with open(sys.argv[1], "a", encoding="utf-8") as fh:
    fh.write("SUBJECT=" + os.environ.get("ALERT_SUBJECT", "") + "\\n" + body + "\\n---\\n")
"""


def _fixture_workflow(url="https://example.com", text="hello", dangling=False,
                      expr=None):
    nodes = [
        {"name": "Telegram Trigger", "type": "n8n-nodes-base.telegramTrigger",
         "typeVersion": 1.1, "parameters": {"updates": ["message"]}},
        {"name": "HTTP Request", "type": "n8n-nodes-base.httpRequest",
         "typeVersion": 4.2, "parameters": {"url": url, "options": {}}},
        {"name": "Send message", "type": "n8n-nodes-base.telegram",
         "typeVersion": 1.2,
         "parameters": {"text": expr if expr is not None else text,
                        "chatId": "={{ $json.message.chat.id }}"}},
    ]
    connections = {
        "Telegram Trigger": {"main": [[{"node": "HTTP Request"}]]},
        "HTTP Request": {"main": [[{"node": "Send message"}]]},
    }
    if dangling:
        connections["Send message"] = {"main": [[{"node": "Ghost Node"}]]}
    return {"id": "wf-selftest", "name": "Selftest workflow", "active": True,
            "triggerCount": 1, "nodes": nodes, "connections": connections}


def selftest():
    results = []

    def check(name, cond, detail=""):
        results.append(bool(cond))
        print(("PASS " if cond else "FAIL ") + name + ("" if cond else f": {detail}"))

    tmp = tempfile.mkdtemp(prefix="n8n-canary-selftest-")
    try:
        state = os.path.join(tmp, "state")
        alerts = os.path.join(tmp, "alerts.txt")
        sink = os.path.join(tmp, "sink.py")
        with open(sink, "w", encoding="utf-8") as fh:
            fh.write(_SINK)
        alert_cmd = [sys.executable, sink, alerts]

        def write_export(name, wf):
            path = os.path.join(tmp, name)
            save_json(path, {"workflows": [wf]})
            return path

        def run(export, accept=False, keep=None, no_alert=False):
            ns = argparse.Namespace(
                export=export, db=None, state_dir=state, keep=keep,
                alert_cmd=alert_cmd, no_alert=no_alert, accept=accept,
                json=False, quiet=True, selftest=False,
            )
            return run_once(ns)

        def alert_count():
            if not os.path.exists(alerts):
                return 0
            with open(alerts, encoding="utf-8") as fh:
                return fh.read().count("SUBJECT=")

        def alert_text():
            with open(alerts, encoding="utf-8") as fh:
                return fh.read()

        good = write_export("e1.json", _fixture_workflow())
        rc = run(good)
        check("negative: first run initializes the golden silently",
              rc == 0 and os.path.exists(os.path.join(state, "golden.json")) and alert_count() == 0,
              f"rc={rc} alerts={alert_count()}")
        rc = run(good)
        check("negative: unchanged estate stays silent and exits 0", rc == 0 and alert_count() == 0,
              f"rc={rc} alerts={alert_count()}")

        benign = write_export("e2.json", _fixture_workflow())
        data = load_json(benign)
        data["workflows"][0]["nodes"][1]["parameters"]["options"] = {"timeout": 30}
        save_json(benign, data)
        rc = run(benign)
        golden = load_json(os.path.join(state, "golden.json"))
        golden_nodes = golden["snapshot"]["workflows"]["wf-selftest"]["nodes"]
        http_node = next(n for n in golden_nodes if n["name"] == "HTTP Request")
        timeout_seen = http_node["parameters"].get("options") == {"timeout": 30}
        check("negative: a benign addition is accepted without an alert",
              rc == 0 and alert_count() == 0 and timeout_seen,
              f"rc={rc} alerts={alert_count()} golden_advanced={timeout_seen}")

        washed = write_export("e3.json", _fixture_workflow(url="", text=""))
        rc = run(washed)
        text = alert_text() if alert_count() else ""
        check("positive: a washed node parameter alerts (exit 2)",
              rc == EXIT_ALERT and alert_count() == 1
              and "PARAMETERS_EMPTIED" in text and "HTTP Request" in text,
              f"rc={rc} alerts={alert_count()} alert_has_code={'PARAMETERS_EMPTIED' in text}")

        rc = run(washed)
        check("negative: an identical alert is deduplicated",
              rc == EXIT_ALERT and alert_count() == 1,
              f"rc={rc} alerts={alert_count()}")

        rc = run(washed, accept=True)
        rc2 = run(washed)
        check("negative: --accept re-baselines and silences the next run",
              rc == 0 and rc2 == 0 and alert_count() == 1,
              f"accept_rc={rc} rerun_rc={rc2} alerts={alert_count()}")

        dangling = write_export("e4.json", _fixture_workflow(url="", text="", dangling=True))
        rc = run(dangling)
        text = alert_text()
        check("positive: lint flags a dangling connection as critical",
              rc == EXIT_ALERT and "LINT_DANGLING" in text,
              f"rc={rc} alert_has_LINT_DANGLING={'LINT_DANGLING' in text}")

        bad_expr = write_export(
            "e5.json",
            _fixture_workflow(url="", text="", expr="{{ $('Missing Node').item.json.x }}"))
        rc = run(bad_expr)
        text = alert_text()
        check("positive: lint flags an expression referencing a missing node",
              rc == EXIT_ALERT and "LINT_EXPR_NODE_REF" in text,
              f"rc={rc} alert_has_LINT_EXPR_NODE_REF={'LINT_EXPR_NODE_REF' in text}")

        def last_findings():
            hist = sorted(glob.glob(os.path.join(state2, "history", "*.json")))
            with open(hist[-1], encoding="utf-8") as fh:
                return json.load(fh).get("findings", [])

        defaultish = write_export("e6.json", {
            "id": "wf-defaults", "name": "Defaults workflow", "active": True,
            "triggerCount": 1,
            "nodes": [
                {"name": "Manual Trigger", "type": "n8n-nodes-base.manualTrigger",
                 "typeVersion": 1, "parameters": {}},
                {"name": "Merge", "type": "n8n-nodes-base.merge",
                 "typeVersion": 3, "parameters": {}},
                {"name": "Think", "type": "@n8n/n8n-nodes-langchain.toolThink",
                 "typeVersion": 1, "parameters": {}},
            ],
            "connections": {"Manual Trigger": {"main": [[{"node": "Merge"}]]}},
        })
        state2 = os.path.join(tmp, "state2")
        ns = argparse.Namespace(
            export=defaultish, db=None, state_dir=state2, keep=None,
            alert_cmd=alert_cmd, no_alert=True, accept=False,
            json=False, quiet=True, selftest=False,
        )
        rc = run_once(ns)
        codes = {f["code"] for f in last_findings()}
        check("negative: default-parameter node types (merge, toolThink) are not flagged",
              rc == 0 and "LINT_EMPTY_PARAMS" not in codes,
              f"rc={rc} codes={sorted(codes)}")

        rot_state = os.path.join(tmp, "rot")
        for _ in range(5):
            ns = argparse.Namespace(
                export=good, db=None, state_dir=rot_state, keep=3,
                alert_cmd=alert_cmd, no_alert=True, accept=False,
                json=False, quiet=True, selftest=False,
            )
            run_once(ns)
        kept = glob.glob(os.path.join(rot_state, "history", "*.json"))
        check("negative: history rotation keeps exactly --keep files", len(kept) == 3,
              f"kept={len(kept)}")

        ns = argparse.Namespace(
            export=None, db=os.path.join(tmp, "missing.sqlite"), state_dir=state,
            keep=None, alert_cmd=alert_cmd, no_alert=True, accept=False,
            json=False, quiet=True, selftest=False,
        )
        check("negative: an unreadable database is a loud operational error",
              run_once(ns) == EXIT_ERROR)

        passed = sum(1 for r in results if r)
        print(f"\nselftest: {passed}/{len(results)} passed")
        return EXIT_OK if passed == len(results) else EXIT_SELFTEST
    finally:
        import shutil
        shutil.rmtree(tmp, ignore_errors=True)


# --------------------------------------------------------------------------
# CLI
# --------------------------------------------------------------------------

def build_parser():
    ap = argparse.ArgumentParser(description="n8n config canary (H9028)")
    ap.add_argument("--db", default=DEFAULT_DB, help="n8n sqlite database (read-only)")
    ap.add_argument("--export", help="use a pre-exported workflow JSON instead of the live DB")
    ap.add_argument("--state-dir", default=DEFAULT_STATE_DIR,
                    help="golden/state/history directory (default %(default)s)")
    ap.add_argument("--keep", type=int, default=DEFAULT_KEEP, help="history files kept")
    ap.add_argument("--alert-cmd", help="argv template run on a critical finding "
                    "(gets the alert body on stdin, ALERT_SUBJECT in env); "
                    "default: backup_alert.py")
    ap.add_argument("--no-alert", action="store_true", help="never send alerts")
    ap.add_argument("--accept", action="store_true",
                    help="re-baseline the golden to the current estate (after review)")
    ap.add_argument("--json", action="store_true", help="print a machine summary")
    ap.add_argument("--quiet", action="store_true", help="suppress the Markdown report")
    ap.add_argument("--selftest", action="store_true", help="run hermetic positive+negative tests")
    return ap


def main(argv=None):
    args = build_parser().parse_args(argv)
    if args.selftest:
        return selftest()
    return run_once(args)


if __name__ == "__main__":
    sys.exit(main())
