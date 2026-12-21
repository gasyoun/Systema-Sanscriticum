#!/usr/bin/env python3
"""Review sheet for the NKRYa gloss lint's rare-word fixes (H5285).

Reads the lint TSVs written by scripts/nkrya_gloss_lint.py and cuts one review sheet
of at most 10 cards. Three card kinds, all about rows flagged `rare` (NKRYa band 1 /
zero ipm) plus the approved negation rule's band-2 applications (sheet 3, H9097):

  swap    — a more frequent synonym already in sa_ru_glossary.json (`synonym_proposal`)
  reword  — no in-data synonym; the agent's wording from reword_proposals.tsv, banded
            by the same NKRYa evidence cache (`nkrya_gloss_lint.py --measure`)
  policy  — one systemic question the flagged rows share (a-/an- negation glosses);
            RETIRED after sheet 2 approved the rule (16-12 vote, card
            policy-negation-glosses) — sheets 3+ card the rule's applications:
            band-2 negation rows whose wording the agent proposed and banded.

Sheet 4 (H9221, 21-12-2026) cards the REWORD family only: the negation-class
overflow rows plus the pre-sheet-3 legacy proposals (whose roots rows now key by
root_iast — the pass-1 rank-number keys never matched the regenerated lint).
The sheet-3 voter preference (band-2 measured dictionary current beats a
colloquial pair) keeps those rows off the sheet — counted, not hidden. Swap
cards pool for sheet 5.

Approve = show the proposal on the card; Reject = keep the current gloss. Nothing is
applied here — the seeds are generated fixtures; the upstream feeds carry the fix.

Screening (review-sheet Phase 0-bis): `inflected` rows are resolved deterministically
(dictionary form, grill 23-09-2026 Q2 — no vote); `inflected_ambiguous` rows are resolved
by the Sanskrit part of speech (lookup); `soft_rare` is a note (Q4); `rare` rows with no
proposal of either kind are counted, not carded. Only the cards reach a human.

  python scripts/nkrya_gloss_lint_sheet.py --out review/<sheet_id>_review.html

Sanskrit keys render in prose (titles, questions, policy lists, visible id chips)
as IAST: every token the csl-pyutil 0.25.0 SLP1-in-prose preflight would flag is
transcoded at emit time with the org-standard sanskrit_util.from_slp1 (registry
unblock 20-11-2026). Encoding only — wording, card semantics and id derivation
are untouched.
"""

import argparse
import csv
import html
import json
import re
import sys
from pathlib import Path

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8")

REPO = Path(__file__).resolve().parent.parent
LINT_DIR = REPO / "resources" / "data" / "nkrya_lint"
PROPOSALS = LINT_DIR / "reword_proposals.tsv"
BLOB = "https://github.com/gasyoun/Systema-Sanscriticum/blob/main/"
REPORT = "docs/NKRYA_GLOSS_LINT_BEGINNER_SRS_REPORT_23-09-2026.md"
SOURCES = {
    "lemmas": ("«Старт чтения» — слова для SRS", "lemma_slp1",
               "resources/data/cohort_start_chteniya/lemmas_for_srs.tsv"),
    "roots": ("Топ-570 корней (колода корней)", "root_iast",
              "database/seeders/data/roots_frequency_ru.tsv"),
}
SHEET_ID = "systema-sanscriticum-nkrya-gloss-lint_rare-swaps4_21-12-2026"
MAX_CARDS = 10
VERIFIER = "GLM 5.3 Flash (zai-coding-plan/glm-5.3-flash)"
NEG_PREFIX = ("не", "бес", "без")
FLAG_RU = {"inflected": "не в словарной форме", "inflected_ambiguous": "форма неоднозначна",
           "phrase": "фраза", "rare": "полоса 1", "soft_rare": "полоса 2",
           "c19_only": "только XIX век", "unknown": "не всё измерено",
           "not_russian": "не по-русски", "name": "имя собственное"}


def flags_ru(flags):
    return ", ".join(FLAG_RU.get(f, f) for f in flags.split(",") if f)


def iast(text):
    """SLP1 -> IAST for human-facing strings, token-wise and conservative.

    Only the tokens find_slp1 (the csl-pyutil 0.25.0 SLP1-in-prose preflight's
    own detector) reports are transcoded, with the org-standard
    sanskrit_util.from_slp1. IAST, Cyrillic and English pass through untouched —
    from_slp1 is the identity on IAST-diacritic forms — so this changes the
    *encoding* of a Sanskrit token in prose, never the wording around it.
    Applied to card keys, agent `why` texts, policy-list lemmas and card ids
    (the id chip is visible text); `lemma_slp1` values already in IAST are
    byte-identical before and after.
    """
    from csl_pyutil.evidence import find_slp1
    from sanskrit_util import from_slp1
    text = text or ""
    for tok in find_slp1(text):
        text = re.sub(r"\b%s\b" % re.escape(tok), from_slp1(tok), text)
    return text


def read(name):
    p = LINT_DIR / ("%s_gloss_lint.tsv" % name)
    if not p.exists():
        return []
    with open(p, encoding="utf-8", newline="") as f:
        return list(csv.DictReader(f, delimiter="\t"))


def read_proposals(path=PROPOSALS):
    if not Path(path).exists():
        return {}
    with open(path, encoding="utf-8", newline="") as f:
        return {(r["source"], r["key"], r["gloss_ru"]): r
                for r in csv.DictReader(f, delimiter="\t")}


def rarest(tokens):
    """(lemma, band, ipm) of the rarest measured token in an nkrya_tokens cell."""
    best = None
    for t in (tokens or "").split():
        lemma, _pos, cat, ipm = (t.split(":") + ["-"] * 4)[:4]
        if cat == "-":
            continue
        rec = (lemma, int(cat), float(ipm) if ipm != "-" else None)
        if best is None or rec[1] < best[1]:
            best = rec
    return best


def measure(gloss):
    """Band a proposal from the committed evidence cache only (never the network)."""
    sys.path.insert(0, str(REPO / "scripts"))
    import nkrya_gloss_lint as L
    ev = L.Evidence(L.EVIDENCE_TSV, client=None, offline=True)
    r = L.lint_gloss(gloss, L.Lemmatizer(), ev)
    lo = rarest(" ".join(r["tokens"]))
    return {"band": r["min_cat"], "tokens": r["tokens"], "rarest": lo,
            "complete": ev.misses == 0}


def decided_ids():
    """Card ids already put to the voter (sheets 2-3 decisions JSONs).

    A decided row never re-cards: rejects stay rejected (the proposals file keeps
    them as proposals; no status column exists — verdicts live here), approves
    were applied upstream. Sheet-2 ids (pre-#796 regeneration) match by pack +
    lemma + empty locus where the row survived; H9096's phantom-walk fix dropped
    the rest of that pack's voted rows.
    """
    import glob, json
    ids = set()
    for p in glob.glob(str(REPO / "review" / "systema-sanscriticum-nkrya-gloss-lint"
                               "_*_decisions.json")):
        with open(p, encoding="utf-8") as f:
            ids |= {d.get("id") for d in json.load(f).get("decisions", [])}
    return ids


def screen(all_rows, proposals):
    # sheet 4 (H9221): the reword family only — the negation-class overflow rows and
    # the pre-sheet-3 legacy proposals. Rules changed against sheet 3:
    #   1) rows already decided on sheets 2-3 (decisions JSONs) never re-card;
    #   2) the sheet-3 VOTER PREFERENCE (recorded in the report §sheet-3, 6 of 8
    #      contested two-word cards rejected): when the current gloss is a measured
    #      band-2 dictionary word and the proposal is a colloquial multi-word pair,
    #      the compact current stays — the row is counted, not carded;
    #   3) swap cards (rare rows with a sa_ru_glossary synonym) pool for sheet 5 —
    #      sheet 4 cards the agent-wording family the handoff scopes.
    voted = decided_ids()
    counts = {"deterministic": 0, "lookup": 0, "agent": 0, "human": 0}
    cards, negation, pref_skip, swap_pool, already = [], [], 0, 0, 0
    for name, rows in all_rows.items():
        key_col = SOURCES[name][1]
        for r in rows:
            flags = set(filter(None, r["flags"].split(",")))
            low = r["gloss_ru"].strip().lower()
            if flags & {"rare", "soft_rare"} and low.startswith(NEG_PREFIX):
                negation.append((name, r))
            if card_id(name, r) in voted:
                already += 1                # sheets 2-3 decided it; counted, not re-carded
                continue
            if "rare" in flags:
                prop = proposals.get((name, r.get(key_col, ""), r["gloss_ru"]))
                if r["synonym_proposal"]:
                    swap_pool += 1          # sheet 5's cards; counted, not hidden
                elif prop:
                    cards.append(("reword", name, r, prop))
                else:
                    counts["agent"] += 1          # rare, nothing to propose yet: report only
            elif "soft_rare" in flags:
                # sheet 3 (H9097) carded band-2 negation rows that carry a banded
                # proposal. Sheet 4 (H9221) applies the sheet-3 voter preference first:
                # band-2 measured dictionary current + colloquial multi-word pair
                # proposal -> keep the current (deterministic, no vote).
                prop = proposals.get((name, r.get(key_col, ""), r["gloss_ru"]))
                cur = rarest(r["nkrya_tokens"])
                if (low.startswith(NEG_PREFIX) and prop and " " in prop["proposal"]
                        and cur is not None and cur[1] == 2):
                    pref_skip += 1          # voter preference (sheet-3 vote): no card
                elif low.startswith(NEG_PREFIX) and prop:
                    cards.append(("reword", name, r, prop))
                else:
                    counts["agent"] += 1          # band 2: a note, no vote (Q4)
            elif "inflected_ambiguous" in flags:
                counts["lookup"] += 1             # resolved by the Sanskrit part of speech
            elif "inflected" in flags:
                counts["deterministic"] += 1      # dictionary form, no vote (Q2)
    counts["deterministic"] += pref_skip
    return counts, cards, negation, pref_skip, swap_pool, already


def card_id(name, r):
    # stable across regenerations: roots by frequency rank, lemmas by lemma + text locus
    # (lemma transcoded to IAST — the id chip is visible text, so SLP1 may not leak)
    if name == "roots":
        return "roots-%s" % r.get("rank")
    return "lemmas-%s-%s-%s" % (r.get("pack"), iast(r.get("lemma_slp1")), r.get("locus"))


def fmt_band(rec):
    if not rec:
        return "нет в корпусе (0 ipm)"
    return "«%s»: полоса %s из 6, %s ipm" % (rec[0], rec[1],
                                             "%.2f" % rec[2] if rec[2] is not None else "0")


def row_card(kind, name, r, prop):
    from csl_pyutil import mark_cyrillic
    e = html.escape
    label, key_col, src = SOURCES[name]
    key = iast(r.get(key_col, ""))
    cur = rarest(r["nkrya_tokens"])
    flags = r["flags"].split(",")
    c19 = "только в XIX веке (0 вхождений после 1950 г.)" if "c19_only" in flags else ""
    if kind == "swap":
        new, band = r["synonym_proposal"], r["synonym_band"]
        new_txt = "полоса %s из 6, %s ipm" % (band, r["synonym_ipm"])
        origin = ("Её уже даёт наш корпусный глоссарий "
                  "(<a href=\"%sresources/data/sa_ru_glossary.json\">sa_ru_glossary.json</a>) "
                  "для этого же слова." % BLOB)
        stance = "заменить — синоним из наших же данных, и он частотнее"
    else:
        m = measure(prop["proposal"])
        new, band = prop["proposal"], m["band"]
        new_txt = ("самое редкое слово — " + fmt_band(m["rarest"])) if m["rarest"] else "нет данных"
        origin = ("В нашем глоссарии синонима нет, поэтому формулировку предлагает агент: %s."
                  % e(iast(prop["why"])))
        stance = "заменить — формулировка агента, её нужно одобрить"
    cur_txt = fmt_band(cur) if cur else "в НКРЯ не найдено ни одного вхождения"
    rarity_note = ("для начинающего это слово реже 1 раза на миллион слов русских текстов"
                   if "rare" in flags else
                   "для начинающего это редкое слово — полоса 2 из 6")
    q = ("<p><b>Что это?</b> Карточка <b>%s</b> в колоде «%s». На обороте сейчас: %s.</p>"
         "<p><b>Что изменится?</b> На обороте будет %s.</p>"
         "<p><b>Почему?</b> Сейчас: %s%s — %s. Предложение: %s. %s</p>"
         "<p>✓ заменить · ✕ оставить как есть · ⏸ позже</p>") % (
        e(key), e(label), mark_cyrillic("«%s»" % e(r["gloss_ru"])),
        mark_cyrillic("«%s»" % e(new)), e(cur_txt), (", " + c19) if c19 else "",
        rarity_note, e(new_txt), origin)
    ev = ("<p>НКРЯ (ruscorpora.ru API, основной корпус, «портрет слова», частотность, "
          "23-09–16-12-2026). Сейчас: %s. Предложено «%s»: %s.%s</p>"
          "<p>Числа: <a href=\"%sresources/data/nkrya_lint/nkrya_evidence_cache.tsv\">"
          "nkrya_evidence_cache.tsv</a>; строка линта: "
          "<a href=\"%sresources/data/nkrya_lint/%s_gloss_lint.tsv\">%s_gloss_lint.tsv</a>. "
          "Позиция агента: %s.</p>") % (
        e(cur_txt), e(new), e(new_txt), (" " + c19.capitalize() + ".") if c19 else "",
        BLOB, BLOB, name, name, e(stance))
    src_row = "<p>Источник строки: <a href=\"%s%s\">%s</a> · отметки линта: %s</p>" % (
        BLOB, src, e(src), e(flags_ru(r["flags"])))
    item = {"id": card_id(name, r), "filt": name,
            "title": "%s: «%s» → «%s»?" % (key, r["gloss_ru"], new),
            "title_href": "%sresources/data/nkrya_lint/%s_gloss_lint.tsv" % (BLOB, name),
            "badges": ["полоса %s → %s" % (cur[1] if cur else "0", band if band else "?"),
                       "синоним из глоссария" if kind == "swap" else "формулировка агента"]
            + (["XIX век"] if c19 else []),
            "question": q,
            "panels": [("Evidence", ev), ("Строка", src_row)],
            "note_placeholder": "своя формулировка, если обе не годятся"}
    stamp = {"verifier": VERIFIER, "method": "corpus_number",
             "sources": ["ruscorpora.ru API word-portrait PORTRAIT_FREQUENCY",
                         "resources/data/nkrya_lint/nkrya_evidence_cache.tsv",
                         "resources/data/sa_ru_glossary.json" if kind == "swap"
                         else "resources/data/nkrya_lint/reword_proposals.tsv"],
             "verified_date": "21-12-2026"}
    return item, stamp



def build(out):
    from csl_pyutil import render_review_sheet
    all_rows = {n: read(n) for n in SOURCES}
    counts, cand, negation, pref_skip, swap_pool, already = screen(all_rows, read_proposals())
    # sheet 4 (H9221): the reword family only — negation-class cards first (the
    # approved rule's band-1 remainder), then the legacy proposals: lemmas before
    # roots. Swap cards pool for sheet 5 (screen()).
    neg_ids = {(n, r.get(SOURCES[n][1], "")) for n, r in negation}
    cand.sort(key=lambda c: ((c[1], c[2].get(SOURCES[c[1]][1], "")) not in neg_ids,
                             c[0] != "swap", c[1] != "lemmas",
                             -float(c[2]["synonym_ipm"] or 0)))
    room = MAX_CARDS
    items, stamps = [], {}
    for kind, name, r, prop in cand[:room]:
        it, st = row_card(kind, name, r, prop)
        items.append(it)
        stamps[it["id"]] = st
    counts["human"] = len(items)
    from csl_pyutil.evidence import EvidenceManifest
    manifest = EvidenceManifest(SHEET_ID, [it["id"] for it in items], repo_root=str(REPO))
    for name in SOURCES:
        manifest.declare_joined("resources/data/nkrya_lint/%s_gloss_lint.tsv" % name,
                                ["gloss_ru", "flags", "nkrya_tokens", "synonym_proposal"])
    manifest.declare_joined("resources/data/nkrya_lint/nkrya_evidence_cache.tsv",
                            ["ipm", "category", "hits"])
    manifest.declare_joined("resources/data/nkrya_lint/reword_proposals.tsv",
                            ["proposal", "why"])
    manifest.declare_joined("resources/data/sa_ru_glossary.json", ["g"])
    for it in items:
        manifest.add_card(it["id"], ["nkrya_band_current", "nkrya_band_proposed"])
    overflow = len(cand) - min(len(cand), room)
    counts["agent"] += overflow        # carded next sheet; counted, not hidden
    config = {
        "sheet_id": SHEET_ID,
        "title": "НКРЯ: редкие слова на карточках для начинающих — заменить?",
        "subtitle": ("%d карточек — замены книжных редких слов: слово полосы 1 (реже "
                     "одного на миллион) на формулировку из частых слов или частый "
                     "словарный синоним.%s") % (
            len(items), (" Ещё %d таких строк — в следующем листе." % overflow) if overflow else ""),
        "footer": "H5285 · nkrya_gloss_lint.py · " + VERIFIER,
        "approve_label": "Заменить", "reject_label": "Оставить",
        "filters": [(n, SOURCES[n][0]) for n in SOURCES],
        "generated": "21-12-2026",
        "show_ids": True, "note_min_height_px": 88,
        # card ids are the Sanskrit lemma itself (SLP1/IAST); the only opaque ids a card could
        # mention are handoff numbers — none do, and the gate would demand a label if one did
        "identity_gate": {"patterns": [r"\bH\d{3,5}\b"], "labels": {}},
        "save_as": "Systema-Sanscriticum/review/%s_decisions.json" % SHEET_ID,
        # English lint flag names in the screening banner, not Sanskrit
        "preflight": {"allow_slp1_tokens": ("inflected", "inflected_ambiguous", "soft_rare")},
    }
    screening = {**counts, "evidence_path": BLOB + REPORT,
                 "rules": ["inflected -> dictionary form (grill Q2, no vote)",
                           "inflected_ambiguous -> Sanskrit part of speech (lookup)",
                           "%d rows already decided on sheets 2-3 (decisions files; "
                           "rejects stay rejected) -> no card" % already,
                           "%d band-2 negation rows keep the compact dictionary word over "
                           "the colloquial pair (sheet-3 voter preference, 6/8 rejected "
                           "16-12) -> no card" % pref_skip,
                           "%d synonym swaps pooled for sheet 5" % swap_pool,
                           "rare without any proposal -> report only"]}
    page = render_review_sheet(items, config, screening=screening, manifest=manifest)
    page = page.replace("</body>", "<!-- ssb-evidence: %s -->\n</body>" %
                        json.dumps(stamps, ensure_ascii=False))
    Path(out).parent.mkdir(parents=True, exist_ok=True)
    Path(out).write_text(page, encoding="utf-8")
    return {"cards": len(items), "candidates": len(cand), "negation_rows": len(negation),
            "screening": counts, "out": str(out)}


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--out", default=str(REPO / "review" / (SHEET_ID + "_review.html")))
    a = ap.parse_args(argv)
    print(json.dumps(build(a.out), ensure_ascii=False, indent=1))
    return 0


if __name__ == "__main__":
    sys.exit(main())
