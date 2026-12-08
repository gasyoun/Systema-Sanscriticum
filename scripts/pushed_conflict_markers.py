#!/usr/bin/env python3
"""Pushed-blob conflict-marker gate (H3355) — pre-push layer.

The 26-08-2026 incident: a CHANGELOG.md merge resolution was committed with
raw `<<<<<<<` / `>>>>>>>` markers and PUSHED to origin/main, then had to be
repaired by a follow-up commit 43 s later (bf8b7d3a8 -> cc3187cf1; the H3355
census measured 5 landed-marker commits / 14 days, one inside a release-cut).
The existing pre-commit marker guard (H1133) never saw it: commits reach a
push via --no-verify, plumbing update-ref paths, or sequencer continuations
that skip pre-commit. `git push` is the chokepoint every path must pass.

Rule (identical shape to the pre-commit H1133 guard): a changed blob is
flagged only when it contains BOTH marker ends (`^<<<<<<< ` AND `^>>>>>>> `),
so prose quoting a single end never trips it. Candidates are found cheaply
with `git diff --check` (which also skips binaries); each candidate is then
verified against the both-ends rule before accusing.

Usage (wired from .githooks/pre-push):
    pushed_conflict_markers.py <repo_toplevel> <local_sha> <remote_sha>

Exit 0 clean · 1 markers found · 2 internal error.
"""
from __future__ import annotations

import shutil
import subprocess
import sys

sys.stdout.reconfigure(encoding="utf-8")
sys.stderr.reconfigure(encoding="utf-8")

MARKER_START = "<<<<<<< "
MARKER_END = ">>>>>>> "
MAX_CANDIDATES = 200


def _git(repo: str, *args: str, check: bool = True) -> subprocess.CompletedProcess:
    git_bin = shutil.which("git") or "git"
    return subprocess.run([git_bin, "-C", repo, *args], capture_output=True,
                          text=True, encoding="utf-8", errors="replace",
                          timeout=120, check=check)


def candidate_files(repo: str, base: str, tip: str) -> list[str]:
    """Files `git diff --check` suspects, restricted to conflict-marker hits."""
    r = _git(repo, "diff", "--check", base, tip, check=False)
    files: list[str] = []
    for ln in r.stdout.splitlines():
        # shape: "<path>:<lineno>: leftover conflict marker."
        if "leftover conflict marker" in ln and ":" in ln:
            path = ln.split(":", 1)[0].strip()
            if path and path not in files:
                files.append(path)
    return files


def has_marker_pair_blob(repo: str, tip: str, path: str) -> bool:
    r = _git(repo, "show", f"{tip}:{path}", check=False)
    if r.returncode != 0:
        return False
    body = r.stdout
    return MARKER_START in body and MARKER_END in body


def scan(repo: str, base: str, tip: str) -> int:
    if base == tip:
        return 0
    if not base:
        # No resolvable base (e.g. brand-new orphan branch): fail OPEN but
        # LOUD — an inert guard must be distinguishable from a working one
        # (FINDINGS §263/§333 class), never a silent pass.
        print("pre-push: WARNING conflict-marker gate SKIPPED: no base commit "
              "resolvable for this push.", file=sys.stderr)
        return 0
    suspects = candidate_files(repo, base, tip)[:MAX_CANDIDATES]
    flagged: list[str] = []
    for path in suspects:
        r = _git(repo, "show", f"{tip}:{path}", check=False)
        if r.returncode != 0:
            continue
        body = r.stdout
        first = next((ln.strip()[:140] for ln in body.splitlines()
                      if ln.startswith(MARKER_START)), "")
        if MARKER_END in body:
            flagged.append(f"{path}: {first}")
    if not flagged:
        return 0
    print("")
    print("PRE-PUSH BLOCKED: committed conflict markers would land on the remote:")
    for f in flagged[:40]:
        print(f"    {f}")
    print("")
    print("A committed conflict corrupts the file SILENTLY (H1133: a 3/5 draft")
    print("published as a 2/5 outline for 7 h). Resolve before pushing —")
    print("pre-commit cannot catch this path (--no-verify / plumbing / rebase")
    print("--continue), which is how 5 spills reached origin/main in 14 days.")
    print("")
    print("Deliberate override (markers are quoted prose):")
    print("    ALLOW_CONFLICT_MARKER_PUSH=1 git push ...")
    return 1


def main(argv: list[str] | None = None) -> int:
    argv = list(sys.argv[1:] if argv is None else argv)
    if argv and argv[0] == "--selftest":
        return selftest()
    if len(argv) != 3:
        print(__doc__, file=sys.stderr)
        return 2
    repo, tip, base = argv
    try:
        return scan(repo, base, tip)
    except Exception as e:  # noqa: BLE001 — fail loud, classified exit
        print(f"[GATE ERROR] {e}", file=sys.stderr)
        return 2


def selftest() -> int:
    import tempfile
    from pathlib import Path

    with tempfile.TemporaryDirectory() as td:
        tdp = Path(td)
        origin = tdp / "origin.git"
        _git(str(tdp), "init", "--bare", "-q", "-b", "main", str(origin))
        cl = tdp / "clone"
        _git(str(tdp), "clone", "-q", str(origin), str(cl))
        ident = ["-c", "user.email=t@t", "-c", "user.name=t"]

        def w(name: str, text: str) -> None:
            with (cl / name).open("w", encoding="utf-8", newline="\n") as f:
                f.write(text)

        def commit(msg: str) -> None:
            r = _git(str(cl), *ident, "add", ".")
            assert r.returncode == 0, r.stderr
            r = _git(str(cl), *ident, "commit", "-qm", msg)
            assert r.returncode == 0, r.stderr

        w("CHANGELOG.md", "# C\n\n## [Unreleased]\n\n## [0.1.0]\n- b\n")
        commit("base")
        base_sha = _git(str(cl), "rev-parse", "HEAD").stdout.strip()
        _git(str(cl), "push", "-q", "origin", "main")

        # clean push incl. prose quoting ONE marker end: PASS
        w("CHANGELOG.md",
          "# C\n\n## [Unreleased]\n\n<!-- queue -->\n\n## [0.1.0]\n- b\n")
        w("notes.md", "prose quoting one end only: <<<<<<< HEAD is documented\n")
        commit("clean")
        tip_clean = _git(str(cl), "rev-parse", "HEAD").stdout.strip()

        # real spill (both ends): FLAGGED
        w("CHANGELOG.md",
          "# C\n\n## [Unreleased]\n<<<<<<< HEAD\n- a\n=======\n- b\n"
          ">>>>>>> other\n\n## [0.1.0]\n- b\n")
        commit("spill")
        tip_spill = _git(str(cl), "rev-parse", "HEAD").stdout.strip()

        assert scan(str(cl), base_sha, tip_clean) == 0, "clean push must pass"
        assert scan(str(cl), tip_clean, tip_spill) == 1, "spill must be blocked"
        assert scan(str(cl), tip_spill, tip_spill) == 0, "same-sha push is a no-op"
    print("selftest: OK")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
