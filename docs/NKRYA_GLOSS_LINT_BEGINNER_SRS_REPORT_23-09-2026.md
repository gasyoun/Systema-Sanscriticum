_Created: 23-09-2026 · Last updated: 22-12-2026 (sheet-6 cut, H9252: 13 cardable swap rows carded with §sheet-5 rule-3 shade/register stances, 10 cards + 3 overflow to sheet 7 + 11 stay-skipped named; executor OxAlpha GLM 5.3 Flash `zai-coding-plan/glm-5.3-flash`)_

# НКРЯ-линт русских переводов в колодах для начинающих: отчёт первого прохода (H5285)

H5285 (Opus 5, 🔴3 hard) — NKRYa gloss lint for Russian beginner SRS decks and textbook answer keys. Executed by Claude Code Opus 5.5 (`claude-opus-5-5`); the filename tier «Opus» is provenance. Rulings applied: the written recommendations of [GRILL_NKRYA_USES_ROUND2_DECISIONS_23-09-2026.md](https://github.com/gasyoun/SanskritLexicography/blob/master/RussianTranslation/docs/GRILL_NKRYA_USES_ROUND2_DECISIONS_23-09-2026.md) (no MG answers recorded for H5285 yet): Q1 these two files first, Q2 mechanical normalization without a vote, Q3 teacher decks flag-only, Q4 band 1 / XIX-only is a flag and band 2 a note.

## What was built

1. [scripts/nkrya_gloss_lint.py](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/nkrya_gloss_lint.py) lemmatizes each Russian gloss with pymorphy3. It flags a one-word gloss not in dictionary form (`inflected`, with the proposed form in `gloss_lemma`) and looks up the NKRYa frequency band of every content word (band 1 = under 1 ipm … 6 = most frequent). Band 1 or zero ipm is `rare`, band 2 is `soft_rare`. For a rare word it counts modern (1950+) and 19th-century hits (`c19_only`). It proposes the most frequent synonym already in [sa_ru_glossary.json](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/sa_ru_glossary.json). `--selftest` covers 20 offline checks; `--offline` reads only the caches; `--measure` bands a proposed replacement.
2. [scripts/nkrya_gloss_lint_sheet.py](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/nkrya_gloss_lint_sheet.py) cuts a review sheet of 10 cards or fewer. It has three card kinds: a glossary synonym swap, an agent rewording (from [reword_proposals.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/reword_proposals.tsv), banded by the same cache), and one policy card.
3. Outputs: [lemmas_gloss_lint.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/lemmas_gloss_lint.tsv), [roots_gloss_lint.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/roots_gloss_lint.tsv), and the committed evidence cache [nkrya_evidence_cache.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/nkrya_evidence_cache.tsv) (67 keys: 57 frequency, 10 period hit counts).
4. The lint is a pre-import step (Phase 3-bis) of the claude-config skill [/anki-srs-import](https://github.com/gasyoun/claude-config/blob/main/commands/anki-srs-import.md).

The source TSVs are **not edited**: both are generated fixtures. Roots come from `database/seeders/data/build_roots_frequency_ru.py` (kosha × WhitneyRoots); lemmas come from the pinned start-chteniya feed (`scripts/vendor_cohort_start_chteniya_packs.py`). A fix belongs upstream; see residuals.

## Findings

| | lemmas_for_srs (1 286 rows) | roots_frequency_ru (570 rows) |
|---|---|---|
| empty `gloss_ru` (the card shows English only) | **841** | 0 |
| English text in the Russian field | **34** | 0 |
| one-word gloss not in dictionary form | 96 | **382** |
| … of which ambiguous (стоит = стоить/стоять) | 11 | 3 |
| phrase glosses (no dictionary form to propose) | 18 | 57 |
| proper names (not judged by frequency) | 11 | 8 |
| NKRYa band 1 (`rare`) | **45** (all measured) | **29** (all measured) |
| NKRYa band 2 (`soft_rare`) | 118 | 162 |
| glossary synonym swaps proposed (`synonym_proposal`) | 14 | 19 |
| Russian rows fully measured against NKRYa | **821 of 821** (live pass complete 16-12-2026) | **570 of 570** (live pass complete 16-12-2026) |

1. **The biggest defect is not rarity but absence.** 841 of 1 286 start-chteniya SRS rows (65%) have no Russian gloss at all. 34 more carry an English dictionary line in the Russian field (`adravya` «a nothing; a worthless thing; [medic.] …»). A Russian-speaking beginner meets these words in English or not at all.
2. **Root deck glosses are inflected verb forms from the source sentences.** 382 of 570 root glosses are one word not in dictionary form: `kṛ` «сделал», `bhū` «будет», `vac` «сказал», `gam` «пришел», `dṛś` «увидев». The proposed infinitive sits in `gloss_lemma`. Per Q2 this is mechanical and needs no vote, but it must be applied upstream in the builder, not in the seed.
3. **The fused не-/без- class is real but not the whole story.** The first rows measured were exactly such adjectives glossing a Sanskrit a-/an- negation: `ajara` «нестареющий» (0.35 ipm), `akṣaya` «нетленные» (2.68), `anuttama` «несравненный» (4.40), `apaṇḍita` «невежда» (4.31), `atandrita` «неустанно» (4.94), and `anartha` «не-артха» (a transliteration, absent from NKRYa). After the complete pass the rare set spans term transliterations, bookish Russian words, and rare verb forms — the sheet-2 policy card carries the full 19-row negation population.
4. **Now 33 of the 74 `rare` rows have a more frequent synonym in our own glossary** (the partial pass saw none). The remaining 41 get agent rewordings where a frequent equivalent exists ([reword_proposals.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/reword_proposals.tsv), 23 entries total); sheet 1's two agent cards («вечно молодой», «вред») are folded into the same file.
5. **No `c19_only` word yet.** Both rare lemmas measured have modern hits.

### Precision guards (found on real rows, each now a rule in the lint)

- Names are skipped: Бака is not «бак», Брихаспати is not «брихаспать». A capitalised token counts as a name only if pymorphy does not know it or tags it as a name; «Защищайте» stays a verb.
- Plural and short forms are kept where the form carries meaning: дети is not «ребёнок», гуны is not «гун», должен is not «должный». «Счастье» is not rewritten to «счастие».
- A fused не- participle is measured by its base verb: «неродившихся» is banded via «родиться», not a pymorphy-invented «неродиться».
- Ambiguous forms get no proposal: берегу = берег|беречь. They are counted as `inflected_ambiguous` and resolved by the Sanskrit part of speech (verb root vs noun).

## The rate limit

Moved to the [history companion](NKRYA_GLOSS_LINT_HISTORY_23-09-2026.md#the-rate-limit-measured-twice-the-pass-is-no-longer-partial) (16-12-2026). Current rule: ≈3 lookups/min sustained at the client's 12 s interval, the 429 back-off absorbs bursts.

### H8540 completion (16-12-2026): the band pass ran to zero

The H5397 residual (H8540, OxAlpha GLM 5.3 Flash `zai-coding-plan/glm-5.3-flash`) executed the live pass on the Mac on 16-12-2026: run-2 (nohup-detached, tee-captured, receipt [receipts/nkrya_h8540_live_run2.log on the worktree](https://github.com/gasyoun/Systema-Sanscriticum/tree/main/receipts) at close; the final stdout receipt beside this report) did **805 live lookups** in ~4 h 40 m sustained ≈ 3 lookups/min at the 12 s interval with **0 HTTP 429 back-offs**, lifting the evidence cache from 84 to **1091 keys**. The canonical offline receipt: `cached_keys: 1071, live_lookups: 0, offline_misses: 0, http_429_backoffs: 0` ([receipts/nkrya_h8540_offline_0miss_16-12-2026.txt](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/receipts/nkrya_h8540_offline_0miss_16-12-2026.txt)). Run-1's death the evening before was diagnosed as SIGHUP with its parent session — the Mac never sleeps (pmset log carries 0 Entering Sleep events) — which is why every relaunch is now detached.

New facts the complete pass adds:

- **33 `rare` rows do have glossary synonyms** (14 lemmas + 19 roots) — finding 4 was an artifact of the partial pass; they are carded on sheet 2.
- **21 agent rewordings** landed in [reword_proposals.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/reword_proposals.tsv) for band-1 rows without a glossary synonym (гуны→качества, пинд→тело, дротик→копьё, куккуры→собаки, самоистязание→мучение, 8 корневых глоссов…), each banded offline via `--measure` (batches: полоса 2–4 против текущей полосы 1). Pairs where the frequent alternative is itself band 1 (сезам↔кунжут, поглощаться↔впитываться) are honestly skipped as circular.
- **A skip-class verdict for transliteration terms** (дхарма, шастры, Брахман, сансара, тиртха, варна…): the lint flags them `rare` correctly, but the deck's intent is to teach the term; replacing the translit with a meaning would break that intent. These rows stay flagged, counted (report-only), and carry no proposal — a human ruling is welcome via the sheet's note field.
- **39 agent rows overflow** sheet 2's 10-card cap (swap-first policy) — carded on the next sheet, counted, not hidden.

## Review sheets 2–3 (moved 21-12-2026, token-size gate)

Both finished blocks (votes 16-12-2026: sheet 2 8/2/0 — 7 swaps applied upstream via kosha #795, negation rule approved; sheet 3 3/7/0 — ajara, anartha, gāmin applied via kosha #797) moved to the [history companion](NKRYA_GLOSS_LINT_HISTORY_23-09-2026.md#review-sheet-2-16-12-2026-moved-21-12-2026). **The live rule they left behind — §sheet-3 voter preference:** when the current gloss is already a measured dictionary word (band 2+), keep the compact bookish word over a colloquial two-word formulation; word 6 of 8 contested cards on sheet 3 this way, and sheet 4 applies it before carding.

## Review sheet 4 (21-12-2026, H9221)

Moved to the [history companion](NKRYA_GLOSS_LINT_HISTORY_23-09-2026.md#review-sheet-4-21-12-2026-h9221-moved-22-12-2026-the-reword-familys-tail-queue-criterion-fixed) (22-12-2026, token-size gate). The live rules it left: **§sheet-4 net rule** — translit→value = auto-propose; single→single only when specificity survives; no re-spellings of established compounds; never carry a verdict across decks. Roots proposal keys remapped rank→root_iast (197→mṛj, 275→ghrā, 514→tim, 522→tij, 536→vīj, 546→tṛd, 590→śuj, 604→khud); `lint_file` queues true cache misses only (band_queue stays header-only).

## Review sheet 5 (21-12-2026, H9247): voted 22-12-2026, applied

[Лист 5](https://gasyoun.github.io/vote/sheets/systema_nkrya_gloss_lint_rare_swaps5_21-12-2026.html) — **10 cards**, the ten reword rows §sheet-4 overflowed (guRi/guṇi, kukkura, prasad + 7 roots; the guRi card surfaced the sheet-4 precedent — no cross-deck carry). Screening 107/7/283/10; band_queue header-only, no live lookups; offline regen `offline_misses: 0`, lint TSVs byte-identical at cut time. Gates: evidence PASS 10/10, readiness YELLOW (the sheets 2–4 known-class). Generator: `scripts/nkrya_gloss_lint_sheet5_gen.py` (committed one-off; the sheet-4 recut byte-identical). Pool arithmetic: 34 = 24 swap + 10 overflow → 0 decided rows inside (29 sheet-2/3/4 id-matches excluded upstream) → 10 cards; **overflow to sheet 6: 24 swaps** (13 cardable / 11 stay-skipped unless MG rules — per-row dispositions in the [history companion](NKRYA_GLOSS_LINT_HISTORY_23-09-2026.md#sheet-5-net-rule-dispositions-21-12-2026-h9247)).

**Voted 22-12-2026 (interactive chat, one sitting): 6 approve / 4 reject / 0 defer, no notes** — decisions at `review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps5_21-12-2026_decisions.json` ([PR #5318](https://github.com/gasyoun/Systema-Sanscriticum/pull/5318)). Applied the same day (executor OxAlpha GLM 5.3 Flash `zai-coding-plan/glm-5.3-flash`): lemma half upstream kosha (feed + byte-identical pin + 2 surgical TSV rows + MANIFEST graft, no refreeze; [kosha PR #816](https://github.com/gasyoun/kosha/pull/816); freeze `--check` GOAL OK 5/5, phantom-walk tests 6/6), roots half in **WhitneyRoots** (4 `gloss_ru_1` rows, [PR #124](https://github.com/gasyoun/WhitneyRoots/pull/124)) — then `roots_frequency_ru.tsv` rebuilt by the documented join and the lint regenerated offline (`cached_keys: 1101, offline_misses: 0`; delta = exactly the 6 approved rows leaving `rare` — 3 `rare`→`ok` (guṇi, kukkura, mṛj «чистить» band 3) and 3 `rare`→`soft_rare` (tij «точить», śuj «набухать», khud «вставлять»: the approved roots wordings measure band 2, one band up, exactly as the cards stated — the Q4 note class keeps the improved gloss); the 4 rejects stay flagged `rare`; decisions + apply share PR #5318, unlike sheet 4's split).

**Provenance verdict for the roots deck (the route decision of this apply):** the card's source line (`database/seeders/data/roots_frequency_ru.tsv`) is a generated fixture, not a vendored kosha pack — the builder `build_roots_frequency_ru.py` joins kosha `roots_frequency.json` (frequencies) × **WhitneyRoots `crosswalk/ru_root_glosses.tsv`** (all RU glosses, H347). The gloss layer is WhitneyRoots-owned, so approved root wordings land there (the H5398/#91 route), not in Systema and not in kosha; Systema rebuilds the fixture from the merged sources. First roots-deck apply of this lane.

**§sheet-5 voter observation (refines the net rule): MG overrode BOTH agent recommendations in the last batch — the śakti precedent is NOT a blanket rule.** Approved beyond the rule: śuj «разбухать»→«набухать» (×2.6 gain only — approved because «набухать» neutralizes the negative shade of «разбухать») and khud «вталкивать»→«вставлять» (×22 gain, force-nuance lost — approved for beginner familiarity). The 4 rejects are ALL register/precision-preservation: prasad («смилуйся» keeps the liturgical register over the sharper «пощади»), ghrā («обонять»→«нюхать» rejected as register collapse, the anuttama/лист-3 precedent), tim («покой» kept as the шанти-class term over everyday «отдых»), vīj (figurative «овевать» kept over plain «веять» — root-card imagery valued). **Net rule additions for pass 6:** (1) a gain that neutralizes a negative shade counts as a win; (2) register/imagery loss rejects even a ×20+ frequency gain; (3) agent recommendations must present the shade/register dimension explicitly, not just frequency multiples.

**Sheet-6 readiness:** the 24 deferred swaps = 13 cardable + 11 stay-skipped (unless MG rules otherwise); no new rare rows enter the pool from this apply — the 4 root rejects stay flagged, report-only.

## Review sheet 6 (22-12-2026, H9252): awaiting vote

[Лист 6](https://gasyoun.github.io/vote/sheets/systema_nkrya_gloss_lint_rare_swaps6_22-12-2026.html) — **10 cards**, весь §sheet-5 pass list: 4 lemmas (kaNkaRa, mAlatI, duh «доится», snA) + 6 roots (śrī, tarj, mṛḍ, pruth, duh «доиться», snā). **Overflow to sheet 7: 3** — dhvṛ, tṛd, lip (полоса 1→1 — круговая пара, карточка честно это называет). **11 stay-skipped, MG's call only** (sheet-4 reject patterns, [разбор §sheet-5](NKRYA_GLOSS_LINT_HISTORY_23-09-2026.md#sheet-5-net-rule-dispositions-21-12-2026-h9247)): saMsf, duṣ, takṣ, tud, kam, dhanv, hīḍ, luṭh, gur, vic, mṛkṣ — counted, not dropped. Pool: 26 raw swap rows − 2 decided (mantra, kṛṣ/kfz id-matches) = 24 = 13 pass + 11 skip → 10 + 3. Каждая карточка несёт **§sheet-5 rule-3 абзац оттенка/регистра** (что теряет/приобретает каждая сторона: образ, регистр, негативный оттенок) и ведущий прецедент (ghrā/prasad/tim/vīj — срыв регистра дороже ×20+; śuj/khud — нейтрализация оттенка и знакомость — выигрыш). Screening 107/7/286/10; 39 id-matches листов 2–5 исключены; band_queue header-only, live 0, offline regen `offline_misses: 0` ([receipt](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/receipts/nkrya_h9252_offline_0miss_22-12-2026.txt)), lint TSV байт-в-байт. Gates: evidence PASS 10/10 exit 0; readiness YELLOW известного класса (R7; R6 закрывает строка индекса перед голосом). Generator: `scripts/nkrya_gloss_lint_sheet6_gen.py` (committed one-off; sheet-4 recut byte-identical).

**Vote record:** _placeholder — решения будут в `review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps6_22-12-2026_decisions.json` (PR по факту голоса)._

## History (moved 16-12-2026, token-size gate)

Sheet-1 section, the 24-09 H5397 keychain attempt, the rate-limit section and review sheets 2–3 moved to [NKRYA_GLOSS_LINT_HISTORY_23-09-2026.md](NKRYA_GLOSS_LINT_HISTORY_23-09-2026.md).

## Residuals

**Not yet minted.** The residual mint was blocked in the executing session by the harness safety check, not by a guard. The five mission texts and a ready batch spec are in [nkrya_gloss_lint_residuals_23-09-2026/](https://github.com/gasyoun/Systema-Sanscriticum/tree/main/docs/nkrya_gloss_lint_residuals_23-09-2026). Each duplicate-guard match is H5285 itself, the source these split from. Mint them from the Uprava root on the Mac:

```bash
python3 tools/mint_handoff.py --batch /Users/mac/Documents/GitHub/Systema-Sanscriticum/docs/nkrya_gloss_lint_residuals_23-09-2026/mint_spec.tsv --allow-dup
```

1. [m1](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/nkrya_gloss_lint_residuals_23-09-2026/m1.md) (🟡2 medium): ~~finish the NKRYa band pass (unattended, ~15 h), then cut the next sheet from new `rare` rows~~ **DONE 16-12-2026 by H8540** (misses 0; sheet 2 published; upstream apply of the approved wordings stays with the vote).
2. [m2](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/nkrya_gloss_lint_residuals_23-09-2026/m2.md) (🟡2 medium): apply the 478 mechanical dictionary-form fixes upstream (WhitneyRoots `ru_root_glosses.tsv`; kosha `reading/data/hitopadesa-0.json`), then rebuild the seeds.
3. [m3](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/nkrya_gloss_lint_residuals_23-09-2026/m3.md) (🔴3 hard): fill the 841 empty and 34 English-in-Russian glosses of the start-chteniya words.
4. [m4](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/nkrya_gloss_lint_residuals_23-09-2026/m4.md) (🔴3 hard): step 4 of the handoff, verb government (управление глаголов) in the Кочергина answer keys.
5. [m5](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/nkrya_gloss_lint_residuals_23-09-2026/m5.md) (🟡2 medium): the remaining decks, i.e. the Memrise teacher decks (flag-only, Q3) and `sa_ru_glossary.json`. The Бюлер dictionary is a later wave (Q5).

_Гасунс_
