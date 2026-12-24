#!/usr/bin/env python3
"""Sheet-7 one-off generator (H9255) — nkrya_gloss_lint_sheet.py with the sheet-7
identity, the 3 sheet-6 overflow rows carded (dhvṛ, tṛd, lip), and the ready
rule-3 stance texts injected at the module boundary (reused VERBATIM from the
H9252 sheet-6 generator STANCES — they carry the shade/register paragraphs).

The sheet-4 recut stays byte-identical (its lines are inside the stale-base
guard's 3-day recency window — the H9247 route); this generator ADDS a new
sheet instead of editing the base. Everything sheet 7 needs is either already
in the base module (screen() pools swap rows, decided_ids() excludes the
sheet-2/3/4/5/6 verdicts — the decisions JSONs are globbed, sheet-6's included)
or is injected here:

  SHEET_ID   — rare-swaps7_22-12-2026;
  PASS       — exactly the 3 sheet-6 overflow rows (the cardable strict-rare
               remainder; the 11 stay-skipped rows are NOT carded — MG's call
               only; they stay counted in the pool label);
  STANCES    — the three ready per-card shade/register paragraphs + agent
               stances, verbatim from nkrya_gloss_lint_sheet6_gen.py;
               dhvṛ leads with the SEMANTIC-ERROR fix (false war sense), not
               frequency; tṛd carries the boring-tool imagery note (бурав vs
               сверло); lip honestly states frequency does NOT grow (circular
               band 1↔1) and a keep-verdict is legitimate (sheet-2 circular
               precedent) — the agent position is NEUTRAL;
  the screening labels — "pooled for sheet 5" becomes the sheet-7 class-closure
               census; "sheets 2-3" becomes sheets 2-6 (decided_ids() globs all
               six decisions files); there is no overflow — after this sheet the
               strict-rare tail is proposal-less (one generation pass pending).

  python scripts/nkrya_gloss_lint_sheet7_gen.py \
      --out review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps7_22-12-2026_review.html
"""

import html
import json
import re
import sys
from pathlib import Path

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8")

sys.path.insert(0, str(Path(__file__).resolve().parent))
import nkrya_gloss_lint_sheet as S  # noqa: E402

S.SHEET_ID = "systema-sanscriticum-nkrya-gloss-lint_rare-swaps7_22-12-2026"

# The 3 sheet-6 overflow rows (roots deck), keyed (deck, key_col_value, gloss_ru).
PASS = {
    ("roots", "dhvṛ", "чтобы сражать"),
    ("roots", "tṛd", "пробуравить"),
    ("roots", "lip", "пятнаться"),
}

# §sheet-5 rule 3: shade/register paragraph + agent stance per card.
# VERBATIM from scripts/nkrya_gloss_lint_sheet6_gen.py STANCES (H9252) — the
# three overflow entries, unchanged.
STANCES = {
    ("roots", "lip", "пятнаться"): (
        "Частота НЕ растёт: оба слова полосы 1 (0,69 ipm — круговая пара, как "
        "кунжут↔сезам, которые лист 2 пропускал). Выигрыш другой: lip переходный "
        "«мазать, умащать», а «пятнаться» возвратный и учит неверный залог. "
        "Оттенок ритуального умащения в примерах не передаёт ни одна "
        "из двух сторон; «пятнать» добавляет лёгкий негативный оттенок «испачкать».",
        "заменять только ради залога и словарной формы, не ради частоты — частота "
        "круговая, названо честно; возможен и вердикт «оставить» (класс листа 2: "
        "круговые пары пропускали)"),
    ("roots", "tṛd", "пробуравить"): (
        "«Пробуравить» — архаичный инструмент (бурав), «просверлить» — современное "
        "сверло; действие одно (прорезать отверстие). Теряется старинный "
        "инструментальный оттенок (класс khud листа 5: знакомость для новичка "
        "важнее оттенка силы), приобретается привычное слово. Выигрыш скромный: "
        "полоса 1→2 (×5), оба слова редковаты.",
        "заменить — знакомый инструмент и словарная форма; выигрыш скромный (×5), "
        "оттенок бурава уходит — названо честно"),
    ("roots", "dhvṛ", "чтобы сражать"): (
        "Текущая глосса — целевой оборот из примера («чтобы сражать»), она учит "
        "ложный воинский смысл; dhvṛ по словарю — «вредить, наносить ущерб». Здесь "
        "не потеря образа (класс vīj не применим: образ текущей глоссы — ошибка "
        "чтения, а не ценная метафора), а исправление семантической ошибки. "
        "«Навредить» — нейтральное частое слово, негативный оттенок у корня и так "
        "есть.",
        "заменить — текущая глосса учит неверный смысл корня; «навредить» — "
        "словарное значение, полоса 1→2"),
}

_AUTO_SWAP_STANCE = "заменить — синоним из наших же данных, и он частотнее"
_LAST_SCREEN = {}


_orig_screen = S.screen


def screen(all_rows, proposals):
    counts, cards, negation, pref_skip, swap_pool, already = _orig_screen(all_rows, proposals)
    # Card exactly the sheet-6 overflow: the 3 PASS rows (rare + glossary synonym).
    # The 11 stay-skipped rows stay in swap_pool — counted, never carded (MG's call).
    voted = S.decided_ids()
    for name, rows in all_rows.items():
        key_col = S.SOURCES[name][1]
        for r in rows:
            flags = set(filter(None, r["flags"].split(",")))
            if "rare" not in flags or not r["synonym_proposal"]:
                continue
            if S.card_id(name, r) in voted:
                continue          # sheets 2-6 decided it; never re-card
            k = (name, r.get(key_col, ""), r["gloss_ru"])
            if k in PASS:
                cards.append(("swap", name, r, None))
    _LAST_SCREEN["counts"] = counts
    _LAST_SCREEN["swap_pool"] = swap_pool
    _LAST_SCREEN["already"] = already
    return counts, cards, negation, pref_skip, swap_pool, already


S.screen = screen


_orig_row_card = S.row_card


def row_card(kind, name, r, prop):
    item, stamp = _orig_row_card(kind, name, r, prop)
    st = STANCES.get((name, r.get(S.SOURCES[name][1], ""), r["gloss_ru"]))
    if st:
        shade, stance = st
        item["question"] = item["question"].replace(
            "<p>✓ заменить",
            "<p><b>Оттенок и регистр (правило листа 5):</b> %s</p><p>✓ заменить"
            % html.escape(shade), 1)
        item["panels"] = [
            (t, body.replace(_AUTO_SWAP_STANCE, html.escape(stance)))
            if _AUTO_SWAP_STANCE in body else (t, body)
            for t, body in item["panels"]]
        stamp["verified_date"] = "22-12-2026"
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
    pool = _LAST_SCREEN.get("swap_pool", 0)
    already = _LAST_SCREEN.get("already", 0)
    subs = [
        (r"\d+ rows already decided on sheets 2-3",
         "%d rows already decided on sheets 2-6" % already),
        (r"\d+ synonym swaps pooled for sheet 5",
         "%d synonym swaps in the pool: 3 carded here (the sheet-6 overflow — "
         "the last cardable strict-rare rows), 11 stay-skipped (sheet-5 "
         "dispositions — MG's call only)" % pool),
        ("в следующем листе.",
         "строгий редкий хвост закрывается (после этого листа оставшиеся строки "
         "без предложений — см. §sheet-7 отчёта)."),
        ('"verified_date": "21-12-2026"', '"verified_date": "22-12-2026"'),
        ("Generated 21-12-2026", "Generated 22-12-2026"),
        ('GENERATED = "21-12-2026"', 'GENERATED = "22-12-2026"'),
        ('"generated": "21-12-2026"', '"generated": "22-12-2026"'),
        ('generated: "21-12-2026"', 'generated: "22-12-2026"'),
    ]
    changed = []
    for pat, rep in subs:
        page, n = re.subn(pat, rep.replace("\\", "\\\\"), page)
        if n:
            changed.append(pat[:40])
    p.write_text(page, encoding="utf-8")
    res["labels_rewritten"] = changed
    print(json.dumps(res, ensure_ascii=False, indent=1))
    return 0


if __name__ == "__main__":
    sys.exit(main())
