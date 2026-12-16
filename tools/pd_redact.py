#!/usr/bin/env python3
"""pd_redact — deterministic RU PII redactor (spike v0, 152-FZ December chain).

Masks structured identifiers before text leaves to external services
(logs, LLM prompts, analytics): email, RU phone, RF passport, SNILS,
INN (10/12 digits), bank cards. Names/free-form entities are NOT detected
in v0 — that is the Presidio/NER phase-2 decision (see
docs/PD_REDACT_SPIKE_2026-12-10.md). Stdlib only, no network.

Usage:
  python tools/pd_redact.py <file>        # redacted text to stdout
  python tools/pd_redact.py -             # stdin
  python tools/pd_redact.py --selftest    # built-in sample checks
"""
import re
import sys

PATTERNS = [
    ("EMAIL", re.compile(r"[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}")),
    ("PASSPORT_RF", re.compile(r"\b\d{2}\s\d{2}\s\d{6}\b")),
    ("SNILS", re.compile(r"\b\d{3}-\d{3}-\d{3}\s\d{2}\b")),
    ("CARD", re.compile(r"\b(?:\d{4}[ -]){3}\d{4}\b")),
    ("PHONE_RU", re.compile(r"(?:\+7|8)[\s\-]?\(?\d{3}\)?[\s\-]?\d{3}[\s\-]?\d{2}[\s\-]?\d{2}\b")),
    ("INN", re.compile(r"\b\d{10}\b|\b\d{12}\b")),
]


def redact(text: str) -> tuple[str, dict]:
    counts: dict[str, int] = {}
    for name, rx in PATTERNS:
        text, n = rx.subn(f"<{name}>", text)
        if n:
            counts[name] = counts.get(name, 0) + n
    return text, counts


SELFTEST_IN = (
    "Пишите ivan.petrov@example.ru или звоните +7 (916) 123-45-67, "
    "паспорт 45 21 123456, СНИЛС 112-233-445 95, ИНН 540861224623, "
    "карта 4276 1234 5678 9012 — дубль ivan.petrov@example.ru."
)
SELFTEST_OUT_PARTS = ["<EMAIL>", "<PHONE_RU>", "<PASSPORT_RF>", "<SNILS>", "<INN>", "<CARD>"]


def selftest() -> int:
    out, counts = redact(SELFTEST_IN)
    ok = all(p in out for p in SELFTEST_OUT_PARTS) and "ivan.petrov" not in out and "123456" not in out
    print(out)
    print("counts:", counts)
    print("SELFTEST", "PASS" if ok else "FAIL")
    return 0 if ok else 1


def main(argv: list[str]) -> int:
    if "--selftest" in argv:
        return selftest()
    paths = [a for a in argv[1:] if a not in ("-",)]
    if paths:
        text = open(paths[0], encoding="utf-8", errors="ignore").read()
    else:
        text = sys.stdin.read()
    out, counts = redact(text)
    sys.stdout.write(out)
    if "--stats" in argv:
        print(f"\n[pd_redact] masked: {counts}", file=sys.stderr)
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
