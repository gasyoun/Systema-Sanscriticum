#!/usr/bin/env python3
"""Sheet-8 one-off generator (strict-rare tail generation pass) — nkrya_gloss_lint_sheet.py
with the sheet-8 identity and the two rule-7 semantic-error stances injected at the
module boundary.

This is the band-first generation pass the §sheet-7 class-closure census called for:
the 18 proposal-less strict-rare rows resolve to

  2 rule-7 cards (the only survivors of net rules 1-9):
    roots-262 carv «Посыпание порошком» -> «жевать» — Whitney's gloss is "chew"
      (§222); the RU gloss carries the cūrṇa "powder" family instead (the cūr
      variant-row conflation). Semantic-error class (sheet-7 dhvṛ precedent).
    roots-390 laṅgh «поглощаться» -> «перепрыгивать» — Whitney's gloss is "leap"
      (§669); the RU gloss is the later "swallow" sense, absent from Whitney.
      Alignment class, honestly neutral-leaning-replace (the late sense attests).

  16 standing-verdict dispositions, carded never:
    10 translit terms (dharma, saṃskāra, saṃsāra, sādhya, tīrtha, varṇa, āḍhaka,
       śāstra, brahman, tIrTa) — the 16-12-2026 skip-class verdict: the deck
       teaches the term; pool is empty or circular same-term forms;
    2  circular pairs (tila «сезам» — кунжут band 1 not more frequent; til
       «кунжут» — the mirror side; sheet-2 precedent);
    2  inflected deterministic (candana «сандалом», laNG «поглощается» — grill Q2;
       the laNG row is also a rule-7 sibling, kosha-side, residual);
    1  report-only empty-pool plausible gloss (ādṛ «проломитель» — no in-repo
       evidence of error, offline bar);
    1  faithful gloss with voter precedent (nikṣ «пробуравить» — Whitney "pierce";
       the only pool candidate is worse; the tṛd reject 22-12-2026 kept this
       exact gloss on this exact deck).

  The 11 stay-skipped rows (sheet-5 dispositions) remain MG's call, counted.

The base module cards these two automatically once the reword proposals exist in
reword_proposals.tsv (banded live: «жевать» band 3 / 16.28 ipm, «перепрыгивать»
band 2 / 2.44 ipm — 2 live lookups, cache 1103->1105, 0 back-offs). This
generator only injects the shade/register stances (rule-sheet-5 companion:
the shade dimension is presented explicitly) and rewrites the screening labels
to the closure census. Lint TSVs stay byte-identical.

  python scripts/nkrya_gloss_lint_sheet8_gen.py \
      --out review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps8_23-12-2026_review.html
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

S.SHEET_ID = "systema-sanscriticum-nkrya-gloss-lint_rare-swaps8_23-12-2026"

# §sheet-5 rule companion: shade/register paragraph + agent stance per card.
# Rule 7 (sheet-7): semantic-error fixes always card and always win; the stance
# still presents the shade/register dimension explicitly and names honest keeps.
STANCES = {
    ("roots", "carv", "Посыпание порошком"): (
        "Уитни даёт корню глоссу «chew» — «жевать» (§222); глосса «Посыпание "
        "порошком» переносит на корень смысл семейства cūrṇa «порошок» (вариант "
        "cūr стоит в таблице форм рядом с carv). Читатель учит «посыпать порошком», "
        "а корень значит «жевать». Это исправление семантической ошибки — класс "
        "dhvṛ листа 7: ложный смысл не сохраняется никогда (правило 7). Образа в "
        "текущей глоссе нет (терять нечего), «жевать» — обычное частое слово: "
        "полоса 1→3 (×203).",
        "заменить — текущая глосса учит неверный смысл корня; «жевать» — прямой "
        "перевод глоссы Уитни, полоса 1→3 (×203)"),
    ("roots", "laṅgh", "поглощаться"): (
        "Уитни даёт корню глоссу «leap» — «прыгать, перепрыгивать» (§669); глосса "
        "«поглощаться» отражает позднее значение «заглатывать»: в словарях оно "
        "есть, но в глоссе Уитни его нет, а колода корней учит значения по Уитни "
        "(прецедент dhvṛ листа 7). Семейство значений корня — перепрыгнуть, "
        "превзойти, нарушить (в примерах корня — «нарушив»); «поглощаться» уводит "
        "в еду. Выигрыш ×10, полоса 1→2. Честно: позднее значение «заглатывать» "
        "реально существует, поэтому возможен и вердикт «оставить».",
        "заменить — выравнивание с глоссой Уитни («leap»); «поглощаться» — поздний "
        "смысл вне глоссы Уитни, но не бессмыслица — названо честно"),
}

_REWORD_STANCE = "заменить — формулировка агента, её нужно одобрить"
_LAST_SCREEN = {}

_orig_screen = S.screen


def screen(all_rows, proposals):
    counts, cards, negation, pref_skip, swap_pool, already = _orig_screen(all_rows, proposals)
    _LAST_SCREEN["counts"] = counts
    _LAST_SCREEN["cards"] = [(k, n, r.get(S.SOURCES[n][1], ""), r["gloss_ru"])
                             for k, n, r, _p in cards]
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
            (t, body.replace(_REWORD_STANCE, html.escape(stance)))
            if _REWORD_STANCE in body else (t, body)
            for t, body in item["panels"]]
        stamp["verified_date"] = "23-12-2026"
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
    already = _LAST_SCREEN.get("already", 0)
    pool = _LAST_SCREEN.get("swap_pool", 0)
    subs = [
        (r"\d+ rows already decided on sheets 2-3",
         "%d rows already decided on sheets 2-7" % already),
        (r"\d+ synonym swaps pooled for sheet 5",
         "%d synonym swaps in the pool: 11 stay-skipped (sheet-5 dispositions — "
         "MG's call only). The strict-rare tail closes: the 18 proposal-less rows "
         "resolve to 2 semantic-error cards here + 16 standing-verdict "
         "dispositions (10 translit terms — the 16-12-2026 skip-class verdict, "
         "2 circular pairs — sheet-2 precedent, 2 inflected deterministic, "
         "1 report-only plausible gloss, 1 faithful gloss with the 22-12-2026 "
         "voter precedent)" % pool),
        ("rare without any proposal -&gt; report only",
         "16 proposal-less rows dispositioned to standing verdicts -&gt; report only"),
        ('"verified_date": "21-12-2026"', '"verified_date": "23-12-2026"'),
        ("Generated 21-12-2026", "Generated 23-12-2026"),
        ('GENERATED = "21-12-2026"', 'GENERATED = "23-12-2026"'),
        ('"generated": "21-12-2026"', '"generated": "23-12-2026"'),
        ('generated: "21-12-2026"', 'generated: "23-12-2026"'),
        ("21-12-2026", "23-12-2026"),
    ]
    changed = []
    for pat, rep in subs:
        page, n = re.subn(pat, rep.replace("\\", "\\\\"), page)
        if n:
            changed.append(pat[:40])
    # closure sentence appended to the subtitle (overflow is 0 — no default sentence)
    page, n_sub = re.subn(
        r"(на формулировку из частых слов или частый\s+словарный синоним\.)",
        r"\1 Строгий редкий хвост закрыт: 18 строк = 2 карточки (правило листа 7) "
        r"+ 16 вердиктов постоянных классов.", page)
    if n_sub:
        changed.append("subtitle closure")
    p.write_text(page, encoding="utf-8")
    res["labels_rewritten"] = changed
    res["pool"] = pool
    res["already"] = already
    res["card_keys"] = _LAST_SCREEN.get("cards", [])
    # hard assertions: exactly the two rule-7 survivors reached the page
    assert res["cards"] == 2, res["cards"]
    assert "roots-262" in page and "roots-390" in page, "card id chips missing"
    print(json.dumps(res, ensure_ascii=False, indent=1))
    return 0


if __name__ == "__main__":
    sys.exit(main())
