#!/usr/bin/env python3
"""Sheet-6 one-off generator (H9252) — nkrya_gloss_lint_sheet.py with the sheet-6
identity, the §sheet-5 pass list carded (13 swap rows), and the §sheet-5 rule-3
stance texts injected at the module boundary.

The sheet-4 recut stays byte-identical (its lines are inside the stale-base
guard's 3-day recency window — the H9247 route); this generator ADDS a new
sheet instead of editing the base. Everything sheet 6 needs is either already
in the base module (screen() pools swap rows, decided_ids() excludes the
sheet-2/3/4/5 verdicts — 36 id-matches incl. mantra and kṛṣ/kfz) or is
injected here:

  SHEET_ID   — rare-swaps6_22-12-2026;
  PASS       — the 13 cardable swap rows of the §sheet-5 pass list (11
               stay-skipped rows are NOT carded — MG's call only; they stay
               counted in the pool label);
  STANCES    — per-card shade/register paragraph (injected into the question)
               and agent stance (replaces the auto «синоним из наших же
               данных» line in Evidence), per §sheet-5 rule 3: every card
               presents which side loses/gains imagery, register or a negative
               shade and cites the governing precedent (ghrā/prasad/tim/vīj
               rejects = register loss loses even ×20+; śuj/khud approvals =
               shade-neutralization and beginner-familiarity are wins);
  the screening labels — "pooled for sheet 5" becomes the sheet-6 pool
               arithmetic; "sheets 2-3" becomes sheets 2-5 (decided_ids()
               globs all four decisions files); the overflow line points at
               sheet 7 (3 rows: dhvṛ, tṛd, lip).

  python scripts/nkrya_gloss_lint_sheet6_gen.py \
      --out review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps6_22-12-2026_review.html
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

S.SHEET_ID = "systema-sanscriticum-nkrya-gloss-lint_rare-swaps6_22-12-2026"

# §sheet-5 pass list (13 rows: 4 lemmas + 9 roots), keyed (deck, key_col_value, gloss_ru)
PASS = {
    ("lemmas", "kaNkaRa", "Канкану"),
    ("lemmas", "mAlatI", "малати"),
    ("lemmas", "duh", "доится"),
    ("lemmas", "snA", "омывшись"),
    ("roots", "1 śrī / 2 śrī", "Шри"),
    ("roots", "snā", "омыться"),
    ("roots", "duh", "доиться"),
    ("roots", "lip", "пятнаться"),
    ("roots", "mṛḍ", "смиловаться"),
    ("roots", "tṛd", "пробуравить"),
    ("roots", "dhvṛ", "чтобы сражать"),
    ("roots", "tarj", "оскорбляемая (угрожаемая)"),
    ("roots", "pruth", "Храпением прогоняя"),
}

# §sheet-5 rule 3: shade/register paragraph + agent stance per card.
# The three overflow rows (dhvṛ, tṛd, lip) carry stances too — sheet 7 reuses them.
STANCES = {
    ("lemmas", "kaNkaRa", "Канкану"): (
        "«Канкану» — транслитерация: для новичка это просто звук, образа в ней нет "
        "вовсе. «Браслет» — точное значение kaṅkaṇa (украшение на запястье), частое "
        "конкретное слово — картинка только приобретается. Регистр обеих сторон "
        "нейтральный, негативного оттенка нет ни у одной.",
        "заменить — транслит→значение, образ не теряется (текущая глосса образа не "
        "несёт, терять нечего); тот же класс замены, что guṇa/piṇḍa на листе 4 "
        "(обе одобрены): транслит→значение = авто-предложение"),
    ("lemmas", "mAlatI", "малати"): (
        "«Малати» новичок прочтёт как форму русского глагола (морфологический разбор "
        "и даёт «малатить») — не нейтральный транслит, а активная ловушка чтения. "
        "«Жасмин» — точное значение mālatī (цветок), регистр тот же нейтральный; "
        "образа текущая глосса не несёт, картинка приобретается.",
        "заменить — транслит, который активно читается неверно, против точного "
        "частого слова (полоса 2); образ не теряется — терять было нечего"),
    ("lemmas", "duh", "доится"): (
        "«Доится» — возвратная форма («корова доится»); оттенок молочного двора она "
        "несёт и после замены не теряется: у duh обе формы — про доение. Оттенок, "
        "регистр и образ не меняются; меняется вид: несловарная форма → словарный "
        "инфинитив (механика словарной формы, без голосования) плюс полоса 1→2.",
        "заменить — словарная форма + полоса 1→2 (×11); оттенок доения сохранён "
        "полностью, проигрышной стороны нет"),
    ("lemmas", "snA", "омывшись"): (
        "«Омывшись» — деепричастие («омывшись, сел у реки») с лёгким книжно-ритуальным "
        "оттенком омовения; «искупаться» — бытовое и знакомое, оттенок ритуала уходит. "
        "Теряется: лёгкий ритуальный оттенок. Приобретается: привычная форма (новичку "
        "деепричастие тяжело) и полоса 1→2 (×7). Это не срыв регистра (класс ghrā — "
        "книжное слово не падает в разговорное), а обмен оттенка на знакомость "
        "(класс khud листа 5: знакомость важнее).",
        "заменить — деепричастие не словарная форма, полоса 1→2 (×7); лёгкий "
        "ритуальный оттенок «омывшись» теряется — названо честно, решение за "
        "голосующим"),
    ("roots", "1 śrī / 2 śrī", "Шри"): (
        "«Шри» новичок знает как титул/имя (Шри-Ланка); корень śrī означает "
        "«процветать, богатство», а колода корней учит именно корневое значение. "
        "Имени замена не мешает: титул живёт своей жизнью в других карточках. "
        "Регистр нейтральный в обе стороны, негативного оттенка нет. Самый большой "
        "выигрыш листа: полоса 1→3 (×300).",
        "заменить — транслит→значение корня (колода корней учит корень), полоса 1→3; "
        "образ имени не теряется — он и не был значением корня"),
    ("roots", "snā", "омыться"): (
        "«Омыться» — книжная сторона пары с оттенком ритуального омовения (снана в "
        "примерах употребления); «искупаться» — повседневное купание. Теряется: "
        "лёгкий ритуальный оттенок. Приобретается: словарная привычная форма и "
        "полоса 1→2 (×7). Регистр не падает до разговорного (класс ghrā не задет) — "
        "обе стороны литературны; решение в духе khud (лист 5): знакомость для "
        "новичка важнее оттенка.",
        "заменить — полоса 1→2 (×7) и словарная форма; потеря ритуального оттенка "
        "«омыться» названа честно"),
    ("roots", "duh", "доиться"): (
        "«Доиться» — возвратный залог (животное доится — оно объект доения), "
        "«доить» — прямой инфинитив действия; корень duh означает именно «доить». "
        "Сдвиг залога отмечен в разборе листа 5; оттенок молочности общий обеим "
        "формам, регистр нейтральный в обе стороны.",
        "заменить — корректный залог корня + полоса 1→2 (×11); оттенок доения "
        "сохранён, проигрышной стороны нет"),
    ("roots", "lip", "пятнаться"): (
        "Частота НЕ растёт: оба слова полосы 1 (0,69 ipm — круговая пара, как "
        "кунжут↔сезам, которые лист 2 пропускал). Выигрыш другой: lip переходный "
        "«мазать, умащать», а «пятнаться» возвратный и учит неверный залог. "
        "Оттенок ритуального умащения в примерах не передаёт ни одна "
        "из двух сторон; «пятнать» добавляет лёгкий негативный оттенок «испачкать».",
        "заменять только ради залога и словарной формы, не ради частоты — частота "
        "круговая, названо честно; возможен и вердикт «оставить» (класс листа 2: "
        "круговые пары пропускали)"),
    ("roots", "mṛḍ", "смиловаться"): (
        "Обе стороны книжные — срыва регистра нет (класс ghrā не применим, "
        "разговорного слова в паре нет). «Смиловаться» — вспыхнувшее сострадание; "
        "«помиловать» — вынесенное официальное прощение (царское помилование). "
        "Теряется оттенок спонтанной жалости, приобретается оттенок решения; "
        "регистр остаётся высоким в обе стороны (класс prasad не задет: обе стороны "
        "литургично-книжные, замена не огрубляет).",
        "заменить — ×27 при сохранении книжного регистра; сдвиг оттенка "
        "«спонтанное сострадание → вынесенное прощение» назван честно"),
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
    ("roots", "tarj", "оскорбляемая (угрожаемая)"): (
        "Текущая глосса — страдательное причастие из примера («оскорбляемая "
        "(угрожаемая)»), не словарная форма; «угрожать» — инфинитив и основное "
        "значение корня tarj. Теряется вторичное значение «поносить» (названо); "
        "приобретаются словарная форма и полоса 3. Регистр в обе стороны "
        "нейтрально-книжный, негативный оттенок угрозы общий.",
        "заменить — причастие → инфинитив, основное значение корня, полоса 3; "
        "вторичный оттенок «поносить» уходит (названо честно)"),
    ("roots", "pruth", "Храпением прогоняя"): (
        "Текущая глосса — яркая сложная картинка («Храпением прогоняя» — образ "
        "коней), но это деепричастный оборот из примера, а не значение корня; "
        "«Храпеть» — базовое действие корня pruth. Теряется живой образ (он ценится "
        "— класс vīj листа 5), приобретаются словарная форма и полоса 1→2 (×13). "
        "Колода корней учит корень, а не картинку из одного примера.",
        "заменить — оборот не словарная форма, колода учит корень; потеря живого "
        "образа названа честно (класс vīj — образ может стоить частоты), решение "
        "за голосующим"),
}

_AUTO_SWAP_STANCE = "заменить — синоним из наших же данных, и он частотнее"
_LAST_SCREEN = {}


_orig_screen = S.screen


def screen(all_rows, proposals):
    counts, cards, negation, pref_skip, swap_pool, already = _orig_screen(all_rows, proposals)
    # card the §sheet-5 pass list: swap rows (rare + glossary synonym) in PASS only.
    # The 11 stay-skipped rows stay in swap_pool — counted, never carded (MG's call).
    voted = S.decided_ids()
    for name, rows in all_rows.items():
        key_col = S.SOURCES[name][1]
        for r in rows:
            flags = set(filter(None, r["flags"].split(",")))
            if "rare" not in flags or not r["synonym_proposal"]:
                continue
            if S.card_id(name, r) in voted:
                continue          # sheets 2-5 decided it; never re-card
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
         "%d rows already decided on sheets 2-5" % already),
        (r"\d+ synonym swaps pooled for sheet 5",
         "%d synonym swaps in the pool: 13 carded here (sheet-5 pass list), "
         "11 stay-skipped (sheet-5 dispositions — MG's call only)" % pool),
        ("в следующем листе.", "в листе 7 (dhvṛ, tṛd, lip)."),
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
