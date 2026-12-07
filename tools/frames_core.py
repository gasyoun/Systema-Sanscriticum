"""Card frames from lessons - core: codebook, move classification, gold.

Shared by tools/frames_data.py (corpus/works/report) and the CLI
tools/frame_classifier.py (Z8N). The 152-FZ safety contract lives in
frame_classifier.py; this module never prints corpus text.
"""

import collections
import hashlib
import json
import os
import re
import sys

import yaml

COURSE = "Бюлероведение 2023-2024"
WINDOW_RADIUS = 90
WINDOW_MAX = 220
MAX_WINDOWS_PER_MOVE = 2
GOLD_SIZE = 40
GOLD_SPAN = 900
HANDOFF = "Z8N"


# ---------------------------------------------------------------------------
# Local helpers - no corpus path or text is ever written to stdout.
# ---------------------------------------------------------------------------

def _detector(uprava_tools):
    """Import the estate detector fresh; never fork its logic."""
    if uprava_tools not in sys.path:
        sys.path.insert(0, uprava_tools)
    from stenogrammy_exposure_scan import Detector, WORD_RE, extract_text
    return Detector(), WORD_RE, extract_text


def _sha256_bytes(payload):
    return hashlib.sha256(payload).hexdigest()


def _read_jsonl(path):
    with open(path, "r", encoding="utf-8") as fh:
        return [json.loads(line) for line in fh if line.strip()]


def _write_bytes(path, payload):
    os.makedirs(os.path.dirname(os.path.abspath(path)), exist_ok=True)
    with open(path, "wb") as fh:
        fh.write(payload)


def deid(text, det, word_re):
    """Replace unambiguous personal tokens with [ИМЯ]. Ambiguous readings stay."""
    def repl(match):
        token = match.group(0)
        kind, _case = det.classify_token(token)
        if kind in ("name", "patr", "surn"):
            return "[ИМЯ]"
        return token
    return word_re.sub(repl, text)


def _window(text, start, end, det, word_re, max_len=WINDOW_MAX):
    a = max(0, start - WINDOW_RADIUS)
    b = min(len(text), end + WINDOW_RADIUS)
    snippet = re.sub(r"\s+", " ", text[a:b]).strip()
    snippet = deid(snippet, det, word_re)
    if len(snippet) > max_len:
        snippet = snippet[:max_len].rstrip() + "…"
    return snippet


def _episode_window(text, start, span, det, word_re):
    """Exactly `span` characters from the demand, de-identified, no radius."""
    snippet = re.sub(r"\s+", " ", text[start:start + span]).strip()
    return deid(snippet, det, word_re)


# ---------------------------------------------------------------------------
# Codebook and rubricator
# ---------------------------------------------------------------------------

def load_codebook(path):
    with open(path, "r", encoding="utf-8") as fh:
        raw = fh.read()
    book = yaml.safe_load(raw)
    if not isinstance(book, dict) or "moves" not in book:
        raise ValueError("codebook lacks moves")
    ids = [m.get("id") for m in book["moves"]]
    if len(set(ids)) != len(ids) or not all(ids):
        raise ValueError("codebook move ids are empty or duplicated")
    if "demand" not in ids or "check" not in ids:
        raise ValueError("codebook must define demand and check")
    compiled = {}
    for move in book["moves"]:
        compiled[move["id"]] = [
            (cue["name"], re.compile(cue["pattern"], re.IGNORECASE))
            for cue in move.get("cues", [])
        ]
    inv = {row["id"]: row for row in book.get("invariants", [])}
    return {"sha256": _sha256_bytes(raw.encode("utf-8")),
            "moves": ids, "compiled": compiled, "invariants": inv,
            "book": book}


def load_rubricator(path):
    """Read the canonical YAML as-is: hash it and extract op.sandhi_split."""
    with open(path, "r", encoding="utf-8") as fh:
        raw = fh.read()
    digest = _sha256_bytes(raw.encode("utf-8"))
    ops = {}
    current = None
    in_ops = False
    for line in raw.splitlines():
        if re.match(r"^operations:\s*$", line):
            in_ops = True
            continue
        if in_ops and re.match(r"^[A-Za-z_][\w-]*:", line):
            break
        if not in_ops:
            continue
        m = re.match(r"^  - id: (op\.[\w.]+)\s*$", line)
        if m:
            current = m.group(1)
            ops[current] = {}
            continue
        if current is None:
            continue
        for key in ("class_by_rung", "ai_mode_by_rung", "must_route_through_asset"):
            m = re.match(r"^    %s:\s*(.*?)\s*$" % key, line)
            if m:
                ops[current][key] = m.group(1)
    if "op.sandhi_split" not in ops:
        raise ValueError("rubricator lacks op.sandhi_split")
    return {"sha256": digest, "operations": ops}


def _check_frame(frame, rubric):
    """Mechanically compare one frame's boundaries with the rubricator."""
    problems = []
    op = frame.get("operation")
    if op not in rubric["operations"]:
        return ["%s: operation %r not in rubricator" % (frame.get("id"), op)]
    live = rubric["operations"][op]
    b = frame.get("boundaries", {})
    for key in ("class_by_rung", "ai_mode_by_rung", "must_route_through_asset"):
        want = live.get(key)
        got = b.get(key)
        if want is None:
            continue
        if isinstance(got, dict):
            live_map = dict(re.findall(r"(\w+):\s*([\w.-]+)", want))
            got = {str(k): str(v) for k, v in got.items()}
            if got != live_map:
                problems.append("%s: boundaries.%s %s != rubricator %s"
                                % (frame.get("id"), key, got, live_map))
        elif isinstance(got, list):
            live_list = [x.strip() for x in want.strip("[]").split(",")]
            if [str(x) for x in got] != live_list:
                problems.append("%s: boundaries.%s %s != rubricator %s"
                                % (frame.get("id"), key, got, live_list))
    if "ai_mode_by_rung" in live and not b.get("is_not"):
        problems.append("%s: empty is_not" % frame.get("id"))
    return problems


def load_frames(directory, rubric, codebook):
    frames = []
    problems = []
    required = codebook["book"].get("frame_keys", {}).get("required", [])
    for name in sorted(os.listdir(directory)):
        if not name.endswith((".yaml", ".yml")):
            continue
        path = os.path.join(directory, name)
        with open(path, "r", encoding="utf-8") as fh:
            frame = yaml.safe_load(fh)
        missing = [k for k in required if k not in frame]
        if missing:
            problems.append("%s: missing keys %s" % (name, ",".join(missing)))
        problems.extend(_check_frame(frame, rubric))
        for move in frame.get("moves", {}).get("admissible", []):
            if move not in codebook["moves"]:
                problems.append("%s: unknown move %s" % (name, move))
        for inv in frame.get("invariants", []):
            if inv not in codebook["invariants"]:
                problems.append("%s: unknown invariant %s" % (name, inv))
        frames.append(frame)
    if not frames:
        problems.append("no frame YAML found in %s" % directory)
    return frames, problems


# ---------------------------------------------------------------------------
# Classification
# ---------------------------------------------------------------------------

def markup_text(text, compiled):
    """Return ordered move events and per-move counts."""
    events = []
    counts = collections.Counter()
    for move_id, cues in compiled.items():
        for cue_name, pattern in cues:
            for match in pattern.finditer(text):
                counts[move_id] += 1
                events.append({"move": move_id, "cue": cue_name,
                               "offset": match.start(), "end": match.end()})
    events.sort(key=lambda e: (e["offset"], e["move"]))
    deduped = []
    for event in events:
        if deduped and event["move"] == deduped[-1]["move"] \
                and event["offset"] <= deduped[-1]["end"]:
            continue
        deduped.append(event)
    return deduped, counts


def segment_episodes(events):
    """Demand-anchored episodes: a demand opens one, the next demand closes it."""
    episodes = []
    current = None
    for event in events:
        if event["move"] == "demand":
            if current is not None:
                episodes.append(current)
            current = {"start": event["offset"], "events": [event]}
        elif current is not None:
            current["events"].append(event)
    if current is not None:
        episodes.append(current)
    for i, ep in enumerate(episodes):
        ep["index"] = i
        ep["moves"] = [e["move"] for e in ep["events"]]
        ep["end"] = ep["events"][-1]["end"]
    return episodes


def _between(seq, left_index, right_index, allowed):
    return any(m in allowed for m in seq[left_index + 1:right_index])


def check_invariants(moves, invariants, ai_mode="assist"):
    """Check codebook invariants inside one episode's move sequence."""
    violations = []
    for inv in invariants.values():
        targets = inv.get("applies_to", [])
        for i, move in enumerate(moves):
            if move not in targets:
                continue
            between = inv.get("requires_between")
            before = inv.get("requires_before")
            if inv["id"] == "INV1":
                j = i - 1
                while j >= 0 and moves[j] == move:
                    j -= 1
                if j >= 0 and moves[j] == "demand":
                    violations.append(inv["id"])
            elif inv["id"] == "INV3":
                prior = moves[:i]
                if "demand" not in prior:
                    violations.append(inv["id"])
                else:
                    d = len(prior) - 1 - prior[::-1].index("demand")
                    if not _between(moves, d, i, set(between or [])):
                        violations.append(inv["id"])
            elif inv["id"] == "INV5":
                if ai_mode == "prohibited" and "check" not in moves[:i]:
                    violations.append(inv["id"])
            else:
                if before and not any(m in before for m in moves[:i]):
                    violations.append(inv["id"])
    return sorted(set(violations))


def _matches_sequence(seq, pattern):
    it = iter(seq)
    return all(any(x == want for x in it) for want in pattern)


def classify_frames(episodes, frames, invariants):
    """Match episodes to frames; return per-frame counters and violations."""
    stats = {}
    for frame in frames:
        fid = frame["id"]
        moves = frame.get("moves", {})
        required = moves.get("required", [])
        minimal = frame.get("sequence", {}).get("minimal", [])
        # The strictest rung of the operation; reported, never assumed per episode.
        ai_mode = "prohibited" if frame["operation"] == "op.sandhi_split" else "assist"
        matched = 0
        minimal_matched = 0
        violations = collections.Counter()
        for ep in episodes:
            seq = ep["moves"]
            bad = check_invariants(seq, invariants, ai_mode)
            for b in bad:
                violations[b] += 1
            if all(m in seq for m in required) and not bad:
                matched += 1
            if minimal and _matches_sequence(seq, minimal):
                minimal_matched += 1
        stats[fid] = {"episodes": len(episodes), "matched": matched,
                      "minimal_matched": minimal_matched,
                      "violations": dict(violations)}
    return stats


# ---------------------------------------------------------------------------

# Gold scoring
# ---------------------------------------------------------------------------

def load_gold(path, move_ids):
    rows = _read_jsonl(path)
    problems = []
    ids = [(r.get("quote_id"), r.get("demand_offset")) for r in rows]
    if len(set(ids)) != len(ids):
        problems.append("gold rows are not unique by quote_id+demand_offset")
    for row in rows:
        if not row.get("moves"):
            problems.append("gold row %s has no moves" % (row.get("quote_id"),))
        unknown = [m for m in row.get("moves", []) if m not in move_ids]
        if unknown:
            problems.append("gold row %s has unknown moves %s"
                            % (row.get("quote_id"), unknown))
    return rows, problems


def score_gold(rows, meta):
    """Compare classifier episodes to gold by demand offset. Per-move P/R."""
    by_id = {row["quote_id"]: row for row in meta["labels"]}
    tp = collections.Counter()
    fp = collections.Counter()
    fn = collections.Counter()
    unmatched = 0
    for gold in rows:
        record = by_id.get(gold["quote_id"])
        if record is None:
            unmatched += 1
            continue
        hit = next((ep for ep in record.get("_episodes", [])
                    if ep["start"] == gold["demand_offset"]), None)
        if hit is None:
            unmatched += 1
            continue
        # Gold labels describe the bounded window, so prediction is bounded too.
        limit = gold["demand_offset"] + GOLD_SPAN
        pred = {e["move"] for e in hit["events"] if e["offset"] < limit}
        want = set(gold["moves"])
        for m in pred & want:
            tp[m] += 1
        for m in pred - want:
            fp[m] += 1
        for m in want - pred:
            fn[m] += 1
    per_move = {}
    for m in sorted(set(tp) | set(fp) | set(fn)):
        p = tp[m] / max(1, tp[m] + fp[m])
        r = tp[m] / max(1, tp[m] + fn[m])
        per_move[m] = {"tp": tp[m], "fp": fp[m], "fn": fn[m],
                       "precision": round(p, 3), "recall": round(r, 3)}
    micro_p = sum(tp.values()) / max(1, sum(tp.values()) + sum(fp.values()))
    micro_r = sum(tp.values()) / max(1, sum(tp.values()) + sum(fn.values()))
    f1 = 2 * micro_p * micro_r / max(1e-9, micro_p + micro_r)
    return {"episodes": len(rows), "unmatched": unmatched, "per_move": per_move,
            "precision": round(micro_p, 3), "recall": round(micro_r, 3),
            "f1": round(f1, 3)}


# ---------------------------------------------------------------------------
