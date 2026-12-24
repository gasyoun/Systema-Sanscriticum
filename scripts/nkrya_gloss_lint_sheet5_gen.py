#!/usr/bin/env python3
"""Sheet-5 one-off generator (H9247) — nkrya_gloss_lint_sheet.py with the sheet-5
identity, the guRi sheet-4-precedent card text, and the swap-pool rule label
injected at the module boundary.

The sheet-4 recut itself stays byte-identical: its lines are inside the
stale-base guard's 3-day recency window (H9221 landed the same day), so an
in-place edit would refuse the push — and the token-size gate leaves the file
under 200 B of headroom. Everything sheet 5 needs is either already there
(decided_ids() globs ALL review/*_decisions*.json, so sheets 2-4 verdicts keep
29 rows off the sheet; screen() already cards rewords and pools swaps) or is
injected here:

  SHEET_ID  — rare-swaps5_21-12-2026;
  PRECEDENTS — guRi «гуны»→«качества» carries the sheet-4 guṇa precedent on the
              card, stating the approval does not cross decks (the samāna
              lesson);
  the screening rule label — sheet 4's "synonym swaps pooled for sheet 5" is
              rewritten in the OUTPUT to "deferred to sheet 6" (the §sheet-4
              net rule sends the 24 swap rows to sheet 6; dispositions live in
              the report §sheet-5 and the history companion).

  python scripts/nkrya_gloss_lint_sheet5_gen.py \
      --out review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps5_21-12-2026_review.html
"""

import html
import json
import sys
from pathlib import Path

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8")

sys.path.insert(0, str(Path(__file__).resolve().parent))
import nkrya_gloss_lint_sheet as S  # noqa: E402

S.SHEET_ID = "systema-sanscriticum-nkrya-gloss-lint_rare-swaps5_21-12-2026"
S.PRECEDENTS = {
    ("lemmas", "guRi", "гуны"):
        "Прецедент листа 4: ту же замену «гуны»→«качества» одобрили для guṇa "
        "(hitopadesa-0). Это другая колода — одобрение не переносится.",
}

# sheet 4 labelled the swap pool "for sheet 5"; sheet 5 defers it to sheet 6
RULE_LABEL_OUT = ("synonym swaps pooled for sheet 5",
                  "synonym swaps deferred to sheet 6 (§sheet-4 net rule)")

_orig_row_card = S.row_card


def row_card(kind, name, r, prop):
    item, stamp = _orig_row_card(kind, name, r, prop)
    prec = S.PRECEDENTS.get((name, r.get(S.SOURCES[name][1], ""), r["gloss_ru"]))
    if prec:
        item["question"] = item["question"].replace(
            "<p>✓ заменить",
            "<p><b>%s</b></p><p>✓ заменить" % html.escape(prec), 1)
    return item, stamp


S.row_card = row_card


def main(argv=None):
    import argparse
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--out", default=str(
        S.REPO / "review" / (S.SHEET_ID + "_review.html")))
    a = ap.parse_args(argv)
    res = S.build(a.out)
    p = Path(a.out)
    page = p.read_text(encoding="utf-8")
    if RULE_LABEL_OUT[0] in page:
        page = page.replace(RULE_LABEL_OUT[0], RULE_LABEL_OUT[1])
        p.write_text(page, encoding="utf-8")
        res["rule_label_rewritten"] = True
    print(json.dumps(res, ensure_ascii=False, indent=1))
    return 0


if __name__ == "__main__":
    sys.exit(main())
