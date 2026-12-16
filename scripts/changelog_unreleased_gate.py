#!/usr/bin/env python3
"""[Unreleased]-section queue gate (H3355) — shared by pre-commit AND pre-push.

Convention (docs/CONVENTION_CHANGELOG_QUEUE_2026-08.md): entries NEVER become
bullets directly under ## [Unreleased] in CHANGELOG.md. They land as files in
changelog_queue/ (tools/changelog_queue_consume.py appends; cut_release.py
consumes them at release-cut). Two sessions appending bullets at the same
anchor line is the measured #1 contention source (H3355 census: 386 racing
appends / 14d, 5 landed marker spills) — per-file fragments cannot collide.

Rule enforced here, COMPARATIVE (only NEWLY ADDED bullet lines are flagged,
so branches written before the convention still push):

    every content line in the [Unreleased] zone must also exist in the BEFORE
    blob (HEAD for --staged, the pushed remote sha for --blob). Blank lines
    and <!-- --> comments are free.

THE ZONE IS TWO-SIDED (Y9X, 11-11-2026). It is everything BEFORE the first
version heading that cut_release will not promote: the body of
`## [Unreleased]` **and** the preamble above that heading. A three-hash
`### Unreleased` heading is not `## [Unreleased]` — cut_release's UNRELEASED
regex matches only the two-hash spelling, and the old body-only scan started
at the two-hash heading — so bullets parked above it were invisible to both
the release cut AND this gate: 7 of them sat un-promoted through v0.195.553
(H8045, H8024, H7851, H7754, H7661, 2× A68), and the zone kept regrowing the
same evening. A single-hash `# Title` line is a document title, not an entry
surface, and stays free.

Modes:
    changelog_unreleased_gate.py --staged
        pre-commit: index copy vs HEAD copy of CHANGELOG.md.
    changelog_unreleased_gate.py --blob <local_sha> [--base <remote_sha>]
        pre-push: <sha>:CHANGELOG.md vs <base>:CHANGELOG.md.

Exit 0 pass · 1 violation · 2 internal error (fail loud, never fail open
silently — FINDINGS §263/§333).
"""
from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

sys.stdout.reconfigure(encoding="utf-8")
sys.stderr.reconfigure(encoding="utf-8")

CHANGELOG = "CHANGELOG.md"
UNRELEASED_H = re.compile(r"^## \[Unreleased\]\s*$", re.M | re.I)
SECTION_H = re.compile(r"^## ", re.M)
# A document title is not an entry surface — `# Changelog` above the zone is
# free, everything deeper (`## `, `### `, bullets, prose) is a merge surface.
H1_TITLE = re.compile(r"^# \S")


def _run(cmd: list[str], cwd: str | None = None) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True,
                          encoding="utf-8", errors="replace", timeout=60)


def blob_text(rev: str, cwd: str | None = None) -> str | None:
    """Blob content of <rev>:CHANGELOG.md, or None when absent.

    cwd defaults to the process cwd — git runs hooks at the toplevel of the
    worktree being committed/pushed, which is the repo the gate must read.
    """
    r = _run(["git", "show", f"{rev}:{CHANGELOG}"], cwd)
    if r.returncode != 0:
        return None
    return r.stdout


def _content_lines(region: str) -> list[str]:
    """Non-blank, non-comment, non-H1 lines of ONE region — bullets AND stray
    prose (both are merge surfaces); blank lines and <!-- --> comments are
    exempt, an H1 title is a document title rather than an entry."""
    out: list[str] = []
    in_comment = False
    for ln in region.splitlines():
        s = ln.strip()
        if in_comment:
            if "-->" in s:
                in_comment = False
            continue
        if s.startswith("<!--"):
            if "-->" not in s:
                in_comment = True
            continue
        if not s:
            continue
        if H1_TITLE.match(s):
            continue
        out.append(s)
    return out


def unreleased_violations(text: str) -> list[str]:
    """Content lines of the [Unreleased] ZONE: the preamble ABOVE the
    `## [Unreleased]` heading (the Y9X zombie zone — cut_release never reads
    it, and until this half existed neither did this gate) plus that heading's
    own body, up to the next version heading."""
    m = UNRELEASED_H.search(text)
    if m:
        regions = [text[: m.start()]]
        rest = text[m.end():]
        stop = SECTION_H.search(rest)
        regions.append(rest[: stop.start()] if stop else rest)
    else:
        # No two-hash heading: everything before the first version heading is
        # the only zone there is (a bare `### Unreleased` + bullets lands here).
        stop = SECTION_H.search(text)
        regions = [text[: stop.start()] if stop else ""]
    out: list[str] = []
    for region in regions:
        out.extend(_content_lines(region))
    return out


def _report(added: list[str]) -> None:
    print("")
    print(f"GATE: {len(added)} new content line(s) in the [Unreleased] zone of "
          f"{CHANGELOG} (preamble above the heading + the section body):")
    for b in added[:20]:
        print(f"    {b[:160]}")
    print("")
    print("Entries belong in changelog_queue/ as ONE FILE PER ENTRY —")
    print("concurrent direct appends under [Unreleased] are the measured")
    print("#1 push-race/conflict source (H3355: 386 racing appends, 5 landed")
    print("marker spills / 14d), and content ABOVE that heading is invisible to")
    print("cut_release entirely (Y9X: 7 bullets stranded through v0.195.553 under")
    print("a three-hash '### Unreleased'). Append instead:")
    print("    python tools/changelog_queue_consume.py --append \"<bullet text>\"")
    print("")
    print("Deliberate override:  ALLOW_CHANGELOG_DIRECT_APPEND=1")


def _rev_exists(rev: str, cwd: str | None = None) -> bool:
    """True when <rev> resolves to ANY existing git object (H4669)."""
    return _run(["git", "cat-file", "-e", rev], cwd).returncode == 0


def check(after_rev: str, before_rev: str | None, cwd: str | None = None) -> int:
    after = blob_text(after_rev, cwd)
    if after is None:
        if not _rev_exists(after_rev, cwd):
            # H4669: a nonexistent/corrupt sha is an INTERNAL ERROR, not an
            # empty changelog — fail loud (exit 2), never silently pass.
            print(f"[GATE ERROR] --blob rev {after_rev[:12]} does not exist "
                  f"in this repo — failing loud, never open", file=sys.stderr)
            return 2
        print(f"gate: {CHANGELOG} absent at {after_rev[:10]} — nothing to enforce")
        return 0
    before = blob_text(before_rev, cwd) if before_rev else None
    before_set = set(unreleased_violations(before)) if before is not None else set()
    added = [b for b in unreleased_violations(after) if b not in before_set]
    if not added:
        return 0
    _report(added)
    return 1


def check_after_text(after_text: str | None, before_rev: str,
                     cwd: str | None = None) -> int:
    """Variant used by --staged: the AFTER side comes from the index."""
    if after_text is None:
        print(f"gate: {CHANGELOG} not staged — nothing to enforce")
        return 0
    before = blob_text(before_rev, cwd)
    before_set = set(unreleased_violations(before)) if before is not None else set()
    added = [b for b in unreleased_violations(after_text) if b not in before_set]
    if not added:
        return 0
    _report(added)
    return 1


def selftest() -> int:
    import tempfile

    with tempfile.TemporaryDirectory() as td:
        tdp = Path(td)
        cwd = str(tdp)

        def run(*a: str) -> subprocess.CompletedProcess:
            # EVERY fixture git call pins cwd — a default-cwd git call here
            # would stage/commit the REAL repo this script lives in (that is
            # how a stray "base" commit landed on a work branch on 26-08).
            return _run(list(a), cwd)

        _run(["git", "init", "-q", "-b", "main", str(tdp)])
        ident = ["-c", "user.email=t@t", "-c", "user.name=t"]

        def w(text: str) -> None:
            with (tdp / CHANGELOG).open("w", encoding="utf-8", newline="\n") as f:
                f.write(text)

        def commit(msg: str) -> None:
            r = run("git", *ident, "add", ".")
            assert r.returncode == 0, r.stderr
            r = run("git", *ident, "commit", "-qm", msg)
            assert r.returncode == 0, r.stderr

        w("# Changelog\n\n## [Unreleased]\n\n## [0.1.0] - 2026-01-01\n- birth\n")
        commit("base")

        # 1. pointer-comment-only section (post-migration steady state): PASS
        w("# Changelog\n\n## [Unreleased]\n"
          "<!-- entries land in changelog_queue/ (H3355) -->\n\n"
          "## [0.1.0] - 2026-01-01\n- birth\n")
        commit("pointer only")
        head = run("git", "rev-parse", "HEAD").stdout.strip()
        prev = run("git", "rev-parse", "HEAD~1").stdout.strip()
        assert check(head, prev, cwd) == 0

        # 2. adding a bullet: VIOLATION
        w("# Changelog\n\n## [Unreleased]\n- sneaky direct bullet\n"
          "<!-- entries land in changelog_queue/ (H3355) -->\n\n"
          "## [0.1.0] - 2026-01-01\n- birth\n")
        commit("direct append")
        head2 = run("git", "rev-parse", "HEAD").stdout.strip()
        assert check(head2, head, cwd) == 1

        # 3. release-cut shape (bullets moved OUT of Unreleased into a
        #    version section): PASS
        w("# Changelog\n\n## [Unreleased]\n"
          "<!-- entries land in changelog_queue/ (H3355) -->\n\n"
          "## [0.2.0] - 2026-08-26\n- sneaky direct bullet\n\n"
          "## [0.1.0] - 2026-01-01\n- birth\n")
        commit("release cut")
        head3 = run("git", "rev-parse", "HEAD").stdout.strip()
        assert check(head3, head2, cwd) == 0

        # 4. a zombie zone ABOVE ## [Unreleased] (Y9X, 11-11-2026): a
        #    three-hash heading + bullet parked over the two-hash heading is a
        #    VIOLATION — cut_release's UNRELEASED regex never matches it, so
        #    this is the half of the zone this gate used to skip. The fixture
        #    deliberately carries NO H1, so case 5 can add one and prove it
        #    stays free.
        w("### Unreleased\n- zombie bullet above the heading\n\n"
          "## [Unreleased]\n"
          "<!-- entries land in changelog_queue/ (H3355) -->\n\n"
          "## [0.2.0] - 2026-08-26\n- sneaky direct bullet\n\n"
          "## [0.1.0] - 2026-01-01\n- birth\n")
        commit("zombie zone above the heading")
        head4 = run("git", "rev-parse", "HEAD").stdout.strip()
        assert check(head4, head3, cwd) == 1

        # 5. an H1 document title added ABOVE the zone is NOT an entry
        #    surface: the zone is clean again and `# Changelog` lands free.
        w("# Changelog\n\n## [Unreleased]\n"
          "<!-- entries land in changelog_queue/ (H3355) -->\n\n"
          "## [0.2.0] - 2026-08-26\n- sneaky direct bullet\n\n"
          "## [0.1.0] - 2026-01-01\n- birth\n")
        commit("h1 title only")
        head5 = run("git", "rev-parse", "HEAD").stdout.strip()
        assert check(head5, head4, cwd) == 0

        # 6. CHANGELOG dropped at the base rev: AFTER has no Unreleased
        #    bullets → PASS (nothing new is being added under it)
        r = run("git", "rm", "-q", CHANGELOG)
        assert r.returncode == 0
        r = run("git", *ident, "commit", "-qm", "drop changelog")
        assert r.returncode == 0
        head6 = run("git", "rev-parse", "HEAD").stdout.strip()
        assert blob_text(head6, cwd) is None
        assert check(head5, head6, cwd) == 0

    print("selftest: OK")
    return 0


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    g = ap.add_mutually_exclusive_group()
    g.add_argument("--staged", action="store_true",
                   help="pre-commit: index blob vs HEAD blob")
    g.add_argument("--blob", metavar="LOCAL_SHA",
                   help="pre-push: LOCAL_SHA blob vs --base blob")
    ap.add_argument("--base", metavar="REMOTE_SHA", default=None)
    ap.add_argument("--selftest", action="store_true")
    args = ap.parse_args(argv)
    try:
        if args.selftest:
            return selftest()
        if not (args.staged or args.blob):
            ap.error("one of --staged / --blob is required")
        if args.staged:
            idx = _run(["git", "show", f":{CHANGELOG}"])
            return check_after_text(idx.stdout if idx.returncode == 0 else None,
                                    "HEAD")
        return check(args.blob, args.base or None)
    except Exception as e:  # noqa: BLE001 — a gate must never die unreported
        print(f"[GATE ERROR] {e}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
