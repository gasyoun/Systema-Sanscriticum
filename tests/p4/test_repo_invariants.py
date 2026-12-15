"""Repository-level static invariants extracted from AGENTS.md / CLAUDE.md."""

from __future__ import annotations

import re
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]

# Matches preg_split('/\R/', ...) or preg_split("/\R/", ...) without the /u modifier.
_PREG_SPLIT_R_NO_U = re.compile(r"""preg_split\s*\(\s*(['"])/\\R/(?!u)[a-zA-Z]*\1""")


def test_no_preg_split_backslash_r_without_u_modifier() -> None:
    """preg_split('/\\R/', ...) without /u splits multibyte UTF-8 (Cyrillic); use /\\r\\n|\\n|\\r/."""
    offenders: list[str] = []
    for folder in ("app", "routes", "config"):
        base = REPO_ROOT / folder
        if not base.exists():
            continue
        for php_file in base.rglob("*.php"):
            text = php_file.read_text(encoding="utf-8", errors="replace")
            for lineno, line in enumerate(text.splitlines(), start=1):
                if _PREG_SPLIT_R_NO_U.search(line):
                    rel = php_file.relative_to(REPO_ROOT).as_posix()
                    offenders.append(f"{rel}:{lineno}: {line.strip()}")
    assert not offenders, "Found preg_split('/\\R/') without /u:\n" + "\n".join(offenders)


def test_finance_threshold_configs_exist() -> None:
    """Finance thresholds live in dedicated config files rather than hardcoded constants."""
    for name in ("receivables.php", "profit_funds.php", "conversion.php", "investment.php"):
        assert (REPO_ROOT / "config" / name).is_file(), f"Missing config/{name}"


def test_repo_guards_and_env_inventory_exist() -> None:
    """Core git hooks and env inventory generator referenced by CI are present."""
    for rel in (
        ".githooks/pre-commit",
        ".githooks/post-checkout",
        "scripts/generate_env_inventory.php",
    ):
        assert (REPO_ROOT / rel).is_file(), f"Missing {rel}"
