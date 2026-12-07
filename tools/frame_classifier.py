#!/usr/bin/env python
"""Card frames from lessons -> move codebook classifier (Z8N).

152-FZ SAFETY CONTRACT - read before editing this file.

  Lesson bodies live only in the private sibling. This tool reads them locally
  and emits TWO different layers:

    * labels.jsonl - per-record markup with short de-identified windows.
      It stays OUTSIDE Git, in the gitignored `.frames-local/` directory.
    * report.md    - aggregate counts, coverage and a handful of de-identified
      fragments. This is the only layer that may be committed.

  stdout carries AGGREGATES ONLY: counts, hashes and verdicts. No corpus path,
  no body, no raw SHA-256 and no personal token is ever printed. The personal
  detector is imported from Uprava's `stenogrammy_exposure_scan` (never
  re-implemented) and every emitted window passes through it before writing.

  Homework works are personal data too: they are fetched into a local file
  outside Git, de-identified before any model reads them, and only aggregates
  reach the committed report.

  The canonical rubricator `ai_native_pedagogy_model.yaml` is consumed AS-IS:
  its bytes are hashed, its op.sandhi_split block is read, and the file is
  never edited. The move codebook is a mapping layer over that vocabulary.

Usage:
  python tools/frame_classifier.py --self-test
  python tools/frame_classifier.py --pilot
  python tools/frame_classifier.py --gold-run
  python tools/frame_classifier.py --works-run
  python tools/frame_classifier.py --check
  python tools/frame_classifier.py --emit-candidates

_Dr. Marcic Gasuns_
"""

import argparse
import collections
import hashlib
import json
import os
import re
import sys
import tempfile

sys.stdout.reconfigure(encoding="utf-8")
sys.stderr.reconfigure(encoding="utf-8")

try:
    import yaml
except ImportError:  # pragma: no cover
    print("FATAL: PyYAML is required (pip install pyyaml)")
    raise SystemExit(2) from None

_HERE = os.path.dirname(os.path.abspath(__file__))
_REPO = os.path.dirname(_HERE)
_HOME = os.path.expanduser("~")
_GITHUB = os.path.join(_HOME, "Documents", "GitHub")

COURSE = "Бюлероведение 2023-2024"
WINDOW_RADIUS = 90
WINDOW_MAX = 220
MAX_WINDOWS_PER_MOVE = 2
GOLD_SIZE = 40
GOLD_SPAN = 900
HANDOFF = "Z8N"


# ---------------------------------------------------------------------------

from frames_core import (  # noqa: E402
    COURSE,
    GOLD_SPAN,
    _detector,
    _read_jsonl,
    _write_bytes,
    _episode_window,
    check_invariants,
    deid,
    load_codebook,
    load_frames,
    load_gold,
    load_rubricator,
    markup_text,
    score_gold,
    segment_episodes,
)
from frames_data import (  # noqa: E402
    attach_episodes,
    build_report,
    run_pipeline,
    run_works,
    scan_report,
)

# CLI
# ---------------------------------------------------------------------------

def default_args(argv=None):
    ap = argparse.ArgumentParser(description=__doc__)
    uprava = os.path.join(_GITHUB, "Uprava")
    ap.add_argument("--manifest", default=os.environ.get(
        "STENOGRAMMY_MANIFEST", os.path.join(uprava, "stenogrammy", "MANIFEST.jsonl")))
    ap.add_argument("--inventory", default=os.path.join(
        uprava, "data", "stenogrammy_deid_inventory_2026-11-12.jsonl"))
    ap.add_argument("--private-root", default=os.environ.get(
        "STENOGRAMMY_PRIVATE_ROOT", os.path.join(_GITHUB, "Uprava-stenogrammy-private")))
    ap.add_argument("--uprava-tools", default=os.path.join(uprava, "tools"))
    ap.add_argument("--rubricator", default=os.environ.get(
        "H2585_YAML", os.path.join(_REPO, "docs", "schema", "ai_native_pedagogy_model.yaml")))
    ap.add_argument("--codebook", default=os.path.join(
        _REPO, "docs", "schema", "frame_codebook.yaml"))
    ap.add_argument("--frame-dir", default=os.path.join(
        _REPO, "docs", "schema", "frames"))
    ap.add_argument("--gold", default=os.path.join(
        _REPO, "docs", "pedagogy", "gold", "FRAMES_GOLD_40.jsonl"))
    ap.add_argument("--works", default=os.path.join(_REPO, ".frames-local", "works_deid.jsonl"))
    ap.add_argument("--course", default=COURSE)
    ap.add_argument("--labels-out", default=os.path.join(
        _REPO, ".frames-local", "frames_labels_2026-12-07.jsonl"))
    ap.add_argument("--report", default=os.path.join(
        _REPO, "docs", "pedagogy", "FRAMES_FROM_LESSONS_PILOT_2026-12-07.md"))
    ap.add_argument("--pilot", action="store_true")
    ap.add_argument("--gold-run", action="store_true")
    ap.add_argument("--works-run", action="store_true")
    ap.add_argument("--check", action="store_true")
    ap.add_argument("--self-test", action="store_true")
    ap.add_argument("--emit-candidates", action="store_true",
                    help="write de-identified gold candidates for hand labeling")
    return ap.parse_args(argv)


def _load_all(args):
    book = load_codebook(args.codebook)
    rubric = load_rubricator(args.rubricator)
    frames, problems = load_frames(args.frame_dir, rubric, book)
    if problems:
        raise ValueError("; ".join(problems))
    return book, rubric, frames


def cmd_selftest(args):
    det, word_re, _extract = _detector(args.uprava_tools)
    checks = []

    def check(name, ok):
        checks.append((name, bool(ok)))
        print("  %s %s" % ("PASS" if ok else "FAIL", name))

    book = load_codebook(args.codebook)
    rubric = load_rubricator(args.rubricator)
    _frames, problems = load_frames(args.frame_dir, rubric, book)
    check("codebook: moves parsed", len(book["moves"]) >= 6)
    check("rubricator: op.sandhi_split parsed", "op.sandhi_split" in rubric["operations"])
    check("frame: boundaries match rubricator", problems == [])

    positive = ("Давайте разберём: rāmeśvaraḥ. Подождите, попробуйте сами. "
                "Почему здесь е? Подсказка: посмотрите на стык гласных. "
                "Например, rāma + īśvaraḥ -> rāmeśvaraḥ. Правильно? Да, верно. "
                "На самом деле тут a + ī -> e. Запомните это правило.")
    events, counts = markup_text(positive, book["compiled"])
    check("positive control: demand/check fired",
          counts.get("demand", 0) > 0 and counts.get("check", 0) > 0)
    episodes = segment_episodes(events)
    check("positive control: episodes segmented", len(episodes) >= 1)
    bad = check_invariants(["demand", "hint"], book["invariants"])
    check("negative control: hint right after demand violates INV1", "INV1" in bad)
    good = check_invariants(["demand", "wait", "probe", "hint", "check", "repair"],
                            book["invariants"])
    check("positive control: well-formed episode has fewer violations",
          len(good) < len(bad))
    check("de-id: unambiguous name token replaced",
          "[ИМЯ]" in deid("Иван Петров объясняет сандхи.", det, word_re))

    leaked = ("stenogrammy/Бюлероведение 2023-2024/Файл 42.docx "
              "ef1f85b51da797089e8a78ea5aa536392cd6db82f6f3bb9980f29fb64c56a099 "
              "Иван Петров")
    fake_manifest = [{"old_path": "stenogrammy/Бюлероведение 2023-2024/Файл 42.docx",
                      "dest_path": "stenogrammy/x.docx",
                      "sha256": "ef1f85b51da797089e8a78ea5aa536392cd6db82f6f3bb9980f29fb64c56a099"}]
    check("negative control: leaked path/sha/name refused",
          len(scan_report("Note. " + leaked, det, word_re, fake_manifest)) >= 1)

    with tempfile.TemporaryDirectory() as td:
        one = os.path.join(td, "one.txt")
        two = os.path.join(td, "two.txt")
        for path in (one, two):
            with open(path, "w", encoding="utf-8") as fh:
                fh.write(positive)
        p1 = ("\n".join(json.dumps(e, ensure_ascii=False, sort_keys=True)
                        for e in markup_text(open(one, encoding="utf-8").read(),
                                             book["compiled"])[0])).encode()
        p2 = ("\n".join(json.dumps(e, ensure_ascii=False, sort_keys=True)
                        for e in markup_text(open(two, encoding="utf-8").read(),
                                             book["compiled"])[0])).encode()
        check("determinism: two runs byte-identical", p1 == p2 and bool(p1))

    failed = [name for name, ok in checks if not ok]
    print("SELF-TEST: %s (%d/%d checks)" % ("PASS" if not failed else "FAIL",
                                            len(checks) - len(failed), len(checks)))
    return 0 if not failed else 1


def _write_report(args, meta, det, word_re, **extra):
    report = build_report(meta, **extra)
    failures = scan_report(report, det, word_re, _read_jsonl(args.manifest))
    if failures:
        print("REPORT: FAIL - %s" % ", ".join(sorted(set(failures))))
        return 1
    _write_bytes(args.report, report.encode("utf-8"))
    print("REPORT: %s" % os.path.basename(args.report))
    return 0


def cmd_pilot(args, det, word_re, extract_text, book, rubric, frames):
    payload, meta = run_pipeline(args, det, word_re, extract_text, book, rubric, frames)
    _write_bytes(args.labels_out, payload)
    labeled = sum(1 for row in meta["labels"] if row["labeled"])
    print("PILOT: %d/%d records, %d labeled, %d skipped, course_ref=%s, episodes=%d" % (
        meta["processed"], meta["subset"], labeled, meta["skipped"], meta["course_ref"],
        sum(row["episodes"] for row in meta["labels"])))
    print("PILOT: labels_sha256=%s (local only)" % meta["labels_sha256"])
    return _write_report(args, meta, det, word_re)


def cmd_final(args, det, word_re, extract_text, book, rubric, frames,
              want_gold, want_works):
    """Build the committed report with any combination of gold and works."""
    _payload, meta = run_pipeline(args, det, word_re, extract_text, book, rubric, frames)
    gold = None
    works = None
    if want_gold:
        attach_episodes(meta, args, extract_text, book)
        gold_rows, problems = load_gold(args.gold, book["moves"])
        if problems:
            print("GOLD: FAIL - %s" % "; ".join(problems))
            return 1
        gold = score_gold(gold_rows, meta)
        print("GOLD: %d episodes, unmatched=%d, P=%.3f R=%.3f F1=%.3f" % (
            gold["episodes"], gold["unmatched"], gold["precision"],
            gold["recall"], gold["f1"]))
    if want_works:
        works = run_works(args.works, book, det, word_re)
        print("WORKS: %d works, %d with student text, %d with a student move" % (
            works["works"], works["with_text"], works["student_move_coverage"]))
        _write_bytes(os.path.join(_REPO, ".frames-local", "works_result.json"),
                     json.dumps(works, ensure_ascii=False, sort_keys=True).encode())
    return _write_report(args, meta, det, word_re, gold=gold, works=works)


def cmd_check(args, det, word_re, extract_text, book, rubric, frames):
    checks = []

    def check(name, ok):
        checks.append((name, bool(ok)))
        print("  %s %s" % ("PASS" if ok else "FAIL", name))

    check("frame boundaries match rubricator", not load_frames(
        args.frame_dir, rubric, book)[1])
    p1, m1 = run_pipeline(args, det, word_re, extract_text, book, rubric, frames)
    p2, m2 = run_pipeline(args, det, word_re, extract_text, book, rubric, frames)
    check("two pilot runs byte-identical", p1 == p2)
    check("all subset records processed",
          m1["subset"] == m1["processed"] and m1["skipped"] == 0)
    ids = [row["quote_id"] for row in m1["labels"]]
    check("unique quote_id", len(set(ids)) == len(ids) == m1["subset"])
    check("course_ref resolved to C022", m1["course_ref"] == "C022")
    check("coverage non-zero", any(row["labeled"] for row in m1["labels"]))
    check("episodes non-zero", sum(row["episodes"] for row in m1["labels"]) > 0)
    leaked = []
    for row in m1["labels"]:
        for window in row["windows"]:
            for token in word_re.findall(window["text"]):
                kind, _case = det.classify_token(token)
                if kind in ("name", "patr", "surn"):
                    leaked.append(token)
    check("no personal token in emitted windows", leaked == [])
    if os.path.isfile(args.report):
        failures = scan_report(open(args.report, encoding="utf-8").read(),
                               det, word_re, _read_jsonl(args.manifest))
        check("committed report zero-PII", failures == [])
    else:
        check("committed report present", False)
    check("labels layer stays outside Git",
          ".frames-local" in args.labels_out.replace("\\", "/"))
    if os.path.isfile(args.gold):
        _rows, problems = load_gold(args.gold, book["moves"])
        check("gold file valid", problems == [])
    failed = [name for name, ok in checks if not ok]
    print("CHECK: %s (%d/%d checks)" % ("PASS" if not failed else "FAIL",
                                        len(checks) - len(failed), len(checks)))
    return 0 if not failed else 1


def cmd_emit_candidates(args, det, word_re, extract_text, book, rubric, frames):
    _payload, meta = run_pipeline(args, det, word_re, extract_text, book, rubric, frames)
    manifest = _read_jsonl(args.manifest)
    subset = {row["sha256"][:16]: row for row in manifest
              if args.course in row["old_path"]}
    out = []
    for label in meta["labels"]:
        row = subset[label["quote_id"]]
        text = extract_text(os.path.join(args.private_root, row["dest_path"]))
        events, _counts = markup_text(text, book["compiled"])
        for ep in segment_episodes(events):
            start, end = ep["start"], min(len(text), ep["start"] + GOLD_SPAN)
            out.append({"quote_id": label["quote_id"], "demand_offset": start,
                        "moves_predicted": [e["move"] for e in ep["events"]
                                            if e["offset"] < end],
                        "window": _episode_window(text, start, GOLD_SPAN, det, word_re)})
    path = os.path.join(_REPO, ".frames-local", "gold_candidates.jsonl")
    _write_bytes(path, ("\n".join(json.dumps(r, ensure_ascii=False, sort_keys=True)
                                 for r in out) + "\n").encode())
    print("CANDIDATES: %d episodes written locally (.frames-local/gold_candidates.jsonl)"
          % len(out))
    return 0


def main():
    args = default_args()
    if args.self_test:
        return cmd_selftest(args)
    det, word_re, extract_text = _detector(args.uprava_tools)
    book, rubric, frames = _load_all(args)
    if args.pilot:
        return cmd_pilot(args, det, word_re, extract_text, book, rubric, frames)
    if args.gold_run or args.works_run:
        return cmd_final(args, det, word_re, extract_text, book, rubric, frames,
                         want_gold=args.gold_run, want_works=args.works_run)
    if args.check:
        return cmd_check(args, det, word_re, extract_text, book, rubric, frames)
    if args.emit_candidates:
        return cmd_emit_candidates(args, det, word_re, extract_text, book, rubric, frames)
    print("Choose one of: --self-test | --pilot | --gold-run | --works-run | --check | --emit-candidates")
    return 2


if __name__ == "__main__":
    raise SystemExit(main())
