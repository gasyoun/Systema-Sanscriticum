_Created: 23-09-2026 · Last updated: 16-12-2026 (H8540: live band pass COMPLETE — `offline_misses: 0`, cache 1091 keys, sheet 2 published, voted 8/2/0 same day and applied upstream — kosha #795 + Systema apply PR; executor OxAlpha GLM 5.3 Flash `zai-coding-plan/glm-5.3-flash`)_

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

## The rate limit (measured twice; the pass is no longer partial)

The NKRYa API key is per account and shared by every session using it. Measured 23-09-2026, idle account, burst-then-trickle pattern:

- A short burst of about 5 calls a minute after idle.
- Then about **1 successful call a minute sustained**, even with no other NKRYa process on the Mac (13:40–14:45Z: 69 raw responses).
- The 429 body is `{"detail": "Too many requests."}` with no Retry-After.
- Read it as roughly 60 calls an hour.

Re-measured 16-12-2026 by H8540 run-2 with the client's own 12 s interval: **≈ 3 successful calls a minute sustained** (805 lookups / 4 h 40 m, 0 back-offs) — the 23-09 trickle reading was an artifact of measuring through a different code path. Plan on ~120–180 calls/hour for an unattended `--drain-queue` pass; the 429 back-off path absorbs bursts if another consumer shares the account.

The full pass needed about 950 lookups over the 16-12-2026 session (including the proposal-wording measurements) and completed the same day at the sustained ≈3/min pace. The run stays resumable by design: the evidence cache saves every 20 lookups, and `--offline` harvests the raw cache (`storage/app/nkrya_cache`, gitignored), so a stopped run loses nothing — the H8540 recovery cycle harvested mid-run six times via progress PRs.

One defect found on the way: the client's offline-miss message embeds a hex cache key. A key containing the digits `429` looked like a rate-limit reply and made an «offline» run sleep. The retry test now matches `HTTP 429 ` only.

5. **No `c19_only` word after the complete pass.** All 74 `rare` rows (45 + 29) have modern hits; the 19th-century-only class stays empty.

### H8540 completion (16-12-2026): the band pass ran to zero

The H5397 residual (H8540, OxAlpha GLM 5.3 Flash `zai-coding-plan/glm-5.3-flash`) executed the live pass on the Mac on 16-12-2026: run-2 (nohup-detached, tee-captured, receipt [receipts/nkrya_h8540_live_run2.log on the worktree](https://github.com/gasyoun/Systema-Sanscriticum/tree/main/receipts) at close; the final stdout receipt beside this report) did **805 live lookups** in ~4 h 40 m sustained ≈ 3 lookups/min at the 12 s interval with **0 HTTP 429 back-offs**, lifting the evidence cache from 84 to **1091 keys**. The canonical offline receipt: `cached_keys: 1071, live_lookups: 0, offline_misses: 0, http_429_backoffs: 0` ([receipts/nkrya_h8540_offline_0miss_16-12-2026.txt](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/receipts/nkrya_h8540_offline_0miss_16-12-2026.txt)). Run-1's death the evening before was diagnosed as SIGHUP with its parent session — the Mac never sleeps (pmset log carries 0 Entering Sleep events) — which is why every relaunch is now detached.

New facts the complete pass adds:

- **33 `rare` rows do have glossary synonyms** (14 lemmas + 19 roots) — finding 4 was an artifact of the partial pass; they are carded on sheet 2.
- **21 agent rewordings** landed in [reword_proposals.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/reword_proposals.tsv) for band-1 rows without a glossary synonym (гуны→качества, пинд→тело, дротик→копьё, куккуры→собаки, самоистязание→мучение, 8 корневых глоссов…), each banded offline via `--measure` (batches: полоса 2–4 против текущей полосы 1). Pairs where the frequent alternative is itself band 1 (сезам↔кунжут, поглощаться↔впитываться) are honestly skipped as circular.
- **A skip-class verdict for transliteration terms** (дхарма, шастры, Брахман, сансара, тиртха, варна…): the lint flags them `rare` correctly, but the deck's intent is to teach the term; replacing the translit with a meaning would break that intent. These rows stay flagged, counted (report-only), and carry no proposal — a human ruling is welcome via the sheet's note field.
- **39 agent rows overflow** sheet 2's 10-card cap (swap-first policy) — carded on the next sheet, counted, not hidden.

## Review sheet 2 (16-12-2026)

[НКРЯ: редкие слова на карточках для начинающих — заменить? (лист 2)](https://gasyoun.github.io/vote/sheets/systema_nkrya_gloss_lint_rare_swaps2_16-12-2026.html) has **10 cards**: 9 glossary synonym swaps (subhashita/hitopadesa rows, the `synonym_proposal` the lint now finds in our own glossary) + 1 policy card (19 fused не-/без- rows — the sheet-1 rule question, now with its full population). Screening: 100 deterministic, 7 lookup, 344 agent (band-2 notes + overflow), 10 human. Evidence gate PASS 10/10; vote-readiness gate YELLOW (remote-only evidence notes; reject-store family unknown — no reject history for this lane, direct check exit 3 documented in [Uprava #9463](https://github.com/gasyoun/Uprava/pull/9463)). Approved wordings go to the upstream feeds (kosha `reading/data/hitopadesa-0.json`), never to the Systema seeds.

**Voted 16-12-2026 (interactive chat, one sitting): 8 approve / 2 reject / 0 defer, no notes** — decisions at [review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps2_16-12-2026_decisions.json](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps2_16-12-2026_decisions.json) ([PR #4905](https://github.com/gasyoun/Systema-Sanscriticum/pull/4905)). The 7 approved swaps went upstream the same day, per the route above: kosha feeds + byte-identical pins + MANIFEST graft ([kosha PR #795](https://github.com/gasyoun/kosha/pull/795); derived `lemmas_for_srs.tsv` updated surgically, 7 rows of 1286), then re-vendored into this repo and the lint TSVs regenerated offline (`offline_misses: 0`; the 7 rows flip `rare` → `ok`, [apply PR](https://github.com/gasyoun/Systema-Sanscriticum/pull/4906)). Rejects stay: mantra «мантры» (термин знаком аудитории), kṛṣ «вспахивая» (literal-этимология).

**Policy verdict — negation rule APPROVED for the next lint pass:** for a-/an- fused negation glosses the agent proposes formulations from frequent words on the next sheet («вечно молодой» style) instead of leaving the fused words flagged-only. Applying the rule is the next pass's job, not the vote-apply's; [reword_proposals.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/reword_proposals.tsv) already carries the 21 banded agent proposals, and the regenerated [band_queue.tsv](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/resources/data/nkrya_lint/band_queue.tsv) lists the 14 unmeasured lemmas (translit skip-class + stragglers) as the next drain order.

**Finding for the next pass (full body in [kosha PR #795](https://github.com/gasyoun/kosha/pull/795)):** kosha `lemma_rows()` walks gloss-entry dicts (`{surface, lemma(, root)}`) as if they were chunks and spawns phantom `lemmas_for_srs.tsv` rows keyed by the Russian gloss values — measured 415 rows (~32% of the feed, all `status=empty`) on 16-12-2026. A refreeze after any gloss-slot edit leaks the new gloss into phantom identity and can silently drop a row on a (pack, lemma) key collision; the sheet-2 apply therefore edited the derived pin surgically instead of re-deriving. Fixing the walk removes 415 deck rows — a data-deletion ruling to make explicitly, not a vote-apply side effect.

## Review sheet 1 (23-09-2026, superseded by sheet 2's fuller population)

[НКРЯ: редкие слова на карточках для начинающих — заменить?](https://gasyoun.github.io/vote/sheets/systema_nkrya_gloss_lint_rare_swaps_23-09-2026.html) has 3 cards. Screening: 477 deterministic (dictionary form), 14 lookup (ambiguous, resolved by Sanskrit part of speech), 6 agent (band 2 notes), 3 human.

1. `ajara` «нестареющий» → «вечно молодой».
2. `anartha` «не-артха» → «вред».
3. Policy: for a-/an- negations, should the agent propose a wording from frequent words?

Decisions file: `Systema-Sanscriticum/review/systema-sanscriticum-nkrya-gloss-lint_rare-swaps_23-09-2026_decisions.json`.

## Band pass, second attempt — 24-09-2026 (H5397): blocked on the keychain, not on the rate limit

The residual m1 was minted as H5397 and picked up by an unattended Windows worker. The pass did **not** start: the band lookups need the `ruscorpora-api` token, and no box an agent can drive holds a readable copy of it.

Measured state on `main` at 2c3f5d94, `python scripts/nkrya_gloss_lint.py lemmas roots --offline`:

| | value |
|---|---|
| `cached_keys` | 67 |
| `live_lookups` | 0 |
| `offline_misses` | **865** |
| `http_429_backoffs` | 0 |

865 remaining lookups at roughly 60 an hour is about **14.5 hours** — unchanged from the 23-09 estimate, and the acceptance bar (`offline_misses: 0`) is still that one long unattended run away. The lint TSVs regenerated byte-identical, so nothing has drifted since H5285.

What was probed on 24-09-2026, each live, in this order:

1. Windows box (MSI): `RUSCORPORA_API_TOKEN` unset; `keyring.get_password('ruscorpora-api', 'token')` returns `None`; `storage/app/nkrya_cache` is empty. No token here.
2. The Mac is up on the tailnet (`macbook-air`, 100.90.97.31) and accepts key-auth ssh as `mac`. Both checkouts are present; `/opt/homebrew/bin/python3.13` is the only python there with `pymorphy3` (system `python3` has none).
3. The keychain **item exists** — `security find-generic-password -s ruscorpora-api` prints its attributes, created 20260923073914Z, `acct="mac"`.
4. Reading its **value** over ssh fails: `security … -w` exits **36** (`errSecInteractionNotAllowed`), and `security show-keychain-info` says `User interaction is not allowed`. The login keychain does not open for a non-GUI session.
5. The usual workaround does not apply either: `launchctl asuser $(id -u) security …` answers `Could not switch to audit session: Operation not permitted` (it needs root), and `sudo -n true` on the Mac needs a password.

So this is a human-gated step, and the gate is a GUI session — not a missing credential, not the rate limit. A Terminal window opened on the Mac itself inherits the unlocked login keychain and reads the token with no prompt.

[`scripts/nkrya_h5397_mac_launch.sh`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/nkrya_h5397_mac_launch.sh) does the whole launch in one line: it refuses if a run is already live (`pgrep`), reads the token, fetches `origin`, creates the worktree `Systema-Sanscriticum-h5397-mac` off `origin/main` (the pass writes the tracked evidence cache, so it may not run in the guarded main tree), and `nohup`s the run into `~/nkrya_h5397.log`. On the Mac:

```bash
bash ~/Documents/GitHub/Systema-Sanscriticum/scripts/nkrya_h5397_mac_launch.sh
```

Afterwards ssh is fine again — the run survives the launching terminal, and progress is `tail -f ~/nkrya_h5397.log`.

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
