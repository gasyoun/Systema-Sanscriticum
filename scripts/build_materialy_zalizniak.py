#!/usr/bin/env python3
"""Build the Zalizniak konspekt web-reader fragment + TOC for /materialy.

Consumes the committed docx + the consumed snapshot of the SanskritGrammar
ANCHORS.tsv registry (source: SanskritGrammar/ZalizniakKonspekt_2004/ANCHORS.tsv)
and emits:
  - resources/data/materialy/zalizniak-reader.html      (HTML fragment)
  - resources/data/materialy/zalizniak-reader-toc.json  (TOC entries, from ANCHORS)

Every anchor's `first_words` phrase must be found in the document text,
otherwise the build FAILS (no silent drift). `--check` regenerates and
byte-compares (derive-don't-store parity gate).

The reader ships with LinLibertine G subsets (SIL OFL, bundled with
LibreOffice). ~230 special typographic glyphs from the author's original
fonts (Charter Indologique lineage, PUA-mapped) have no web glyph; the
reader page states this openly and points to the PDF/DOCX for exact forms.
No glyph is guessed or substituted (H8210 acceptance: no invented records).
"""

from __future__ import annotations

import argparse
import csv
import json
import re
import subprocess
import sys
import tempfile
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
DOCX = REPO / "public/materialy-assets/zalizniak/konspekt-2015-11.docx"
ANCHORS = REPO / "resources/data/materialy-zalizniak-anchors.tsv"
OUT_HTML = REPO / "resources/data/materialy/zalizniak-reader.html"
OUT_TOC = REPO / "resources/data/materialy/zalizniak-reader-toc.json"

# Section anchors (kind=section) head the TOC; rule anchors follow nested.
SECTION_KINDS = {"section"}


def run_pandoc() -> str:
    with tempfile.NamedTemporaryFile(suffix=".html", delete=False) as tf:
        tmp = Path(tf.name)
    subprocess.run(
        ["pandoc", str(DOCX), "-t", "html", "--section-divs", "--wrap=none",
         "-o", str(tmp)],
        check=True, capture_output=True,
    )
    html = tmp.read_text(encoding="utf-8")
    tmp.unlink(missing_ok=True)
    return html


def plain_text(html: str) -> str:
    text = re.sub(r"<[^>]+>", "", html)
    return text


def transform(html: str) -> tuple[str, list[dict]]:
    # 1. Demote spurious h1/h2 headings (the docx has no real heading styles;
    #    only h3 carry the Word character styles pandoc promotes). Keep inner
    #    markup — these are content lines, not headings.
    html = re.sub(r"<h[12][^>]*>(.*?)</h[12]>", r"<p>\1</p>", html, flags=re.S)
    # 2. Unwrap the now-headingless level2 section div (its long id is a
    #    misparsed content line, keep only inner HTML).
    html = re.sub(
        r'<section id="причастие-действительное[^"]*" class="level2">|'
        r'<section class="level2" id="причастие-действительное[^"]*">',
        "", html)

    plain = plain_text(html)

    # 3. Read the anchors registry and validate every phrase.
    toc: list[dict] = []
    missing: list[str] = []
    with ANCHORS.open(encoding="utf-8", newline="") as fh:
        for row in csv.DictReader(fh, delimiter="\t"):
            aid, first, title, kind = (
                row["id"], row["first_words"], row["title_ru"], row["kind"],
            )
            if first not in plain:
                missing.append(f"{aid}: {first!r}")
            html = inject_id(html, first, f"za-{aid}")
            toc.append({
                "id": aid,
                "anchor": f"za-{aid}",
                "title": title,
                "kind": kind,
            })
    if missing:
        print("ANCHORS phrases not found in the document:", file=sys.stderr)
        for m in missing:
            print("  -", m, file=sys.stderr)
        raise SystemExit(f"build_materialy_zalizniak: {len(missing)} anchor(s) missing")

    return html, toc


def inject_id(html: str, phrase: str, anchor_id: str) -> str:
    """Add id=<anchor_id> to the block element containing <phrase> (first hit)."""
    needle = esc(phrase)
    idx = html.find(needle)
    if idx == -1:
        return html  # validated earlier; multi-tag phrase falls back to :~:text=
    # Walk back to the nearest OPENING block-level tag (skip inline tags like
    # <u>/<em>/<strong> the phrase may start inside).
    m = None
    for m in re.finditer(r"<(p|h[1-6]|section|li|td|th)\b", html[:idx]):
        pass
    if m is None:
        return html
    open_tag_start = m.start()
    open_end = html.find(">", open_tag_start)
    tag_text = html[open_tag_start: open_end + 1]
    if f'id="{anchor_id}"' in tag_text:
        return html
    return html[:open_end] + f' id="{anchor_id}"' + html[open_end:]


def esc(text: str) -> str:
    return (
        text.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")
    )


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--check", action="store_true",
                    help="regenerate and byte-compare, write nothing")
    args = ap.parse_args()

    html, toc = transform(run_pandoc())
    toc_view = {
        "sections": [t for t in toc if t["kind"] in SECTION_KINDS],
        "rules": [t for t in toc if t["kind"] not in SECTION_KINDS],
    }
    toc_json = json.dumps(toc_view, ensure_ascii=False, indent=2) + "\n"

    if args.check:
        ok = (OUT_HTML.read_text(encoding="utf-8") == html
              and OUT_TOC.read_text(encoding="utf-8") == toc_json)
        print("check:", "OK" if ok else "DRIFT")
        return 0 if ok else 1

    OUT_HTML.parent.mkdir(parents=True, exist_ok=True)
    OUT_HTML.write_text(html, encoding="utf-8")
    OUT_TOC.write_text(toc_json, encoding="utf-8")
    print(f"wrote {OUT_HTML.relative_to(REPO)} ({len(html)} bytes), "
          f"{len(toc)} anchors ({len(toc_view['sections'])} sections)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
