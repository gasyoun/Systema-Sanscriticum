#!/usr/bin/env python3
"""Mechanically verifiable repo invariants extracted from AGENTS.md / CLAUDE.md."""
from __future__ import annotations

import re
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def test_no_preg_split_backslash_r_without_u() -> None:
    """preg_split('/\\R/', ...) without /u splits Cyrillic; use /\\r\\n|\\n|\\r/."""
    pattern = re.compile(r"preg_split\s*\(\s*['\"]/[^/'\"]*\\R[^/'\"]*/(?![a-zA-Z]*u)")
    hits: list[str] = []
    for folder in ("app", "config", "routes", "database"):
        base = ROOT / folder
        if not base.exists():
            continue
        for path in base.rglob("*.php"):
            for lineno, line in enumerate(path.read_text(encoding="utf-8", errors="ignore").splitlines(), 1):
                if pattern.search(line):
                    hits.append(f"{path.relative_to(ROOT)}:{lineno}")
    assert not hits, f"preg_split with \\R without /u found: {hits}"


def test_readme_no_p0_p3_roadmap_headings() -> None:
    """README.md roadmap must use Now / Next / Later, not P0/P1/P2/P3 headings."""
    readme = (ROOT / "README.md").read_text(encoding="utf-8")
    hits = re.findall(r"(?m)^#+\s*P[0-3]\b.*$", readme)
    assert not hits, f"Stale P0-P3 roadmap headings in README.md: {hits}"
