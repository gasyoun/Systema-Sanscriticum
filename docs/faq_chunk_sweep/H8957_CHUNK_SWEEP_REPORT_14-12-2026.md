# H8957 — FAQ-RAG chunk-size sweep: granularity ladder vs 100Q eval

_Created: 14-12-2026 · Last updated: 14-12-2026_

_Dr. Mārcis Gasūns_

**Model:** GLM 5.3 Flash (`glm-5.3-flash`) · handoff [H8957-GLM_Systema-Sanscriticum_faq-chunk-sweep_14.12.26.md](https://github.com/gasyoun/Uprava/blob/main/handoffs/H8957-GLM_Systema-Sanscriticum_faq-chunk-sweep_14.12.26.md) · elapsed: claim 07:15Z → report 07:33Z (~18 min) + landing

**Goal-exempt measurement-only eval probe** (serving RAG corpus grill decisions 17-10-2026): no prod flip, no corpus change, no flag touched. Raw numbers: [sweep_14-12-2026.json](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/faq_chunk_sweep/sweep_14-12-2026.json).

## Method

- Ranking reuses [`Bm25FaqRetriever::retrieveChunks()`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Support/Faq/Bm25FaqRetriever.php) **verbatim** (heading_weight=5, k1=1.5, b=0.75), parsing via [`FaqCorpusParser`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Support/Faq/FaqCorpusParser.php) **verbatim** with the `?path` override; variants are temp faq.md files under `storage/framework/faq-sweep/`, deleted after the run.
- Variants: `h3` (prod corpus as-is), `h2-merge` (### lines dropped → one chunk per ##), `para-400/800/1600` (blank-line paragraphs greedily packed to N chars; ##/### headings re-emitted per packet so every packet keeps the section's real chunk_id → same-section duplicates in top-K are measured, not hidden).
- Grading: `expected_chunk_ids` with section-prefix match (both directions) — required for h2-merge whose chunk ids are h2-level; refusal cards (empty expected + `must_refuse`) are excluded from all denominators, mirroring [FaqRagEvalTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/tests/Feature/Support/FaqRagEvalTest.php).
- D/F score floors: [`FaqRagScoreFloor`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Console/Commands/FaqRagScoreFloor.php) threshold algorithm verbatim (ruling R3: top-1 precision ≥ 95 % at coverage ≥ 30 %).
- Knee rule: lowest prompt bytes @K=6 among **non-saturated** variants with top5 within 2 pp of the best; variants with `chunks < depth` are saturated (top-N trivially 1.0) and excluded from knee candidacy.

**Seed truth (measured):** fixture 130 items = **100 graded + 30 refusal cards** (the handoff's "127 + 3" split predates the 0YS refusal expansion — [FaqRagEvalTest](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/tests/Feature/Support/FaqRagEvalTest.php) requires ≥30 cards). Corpus 87 259 bytes → parser yields **82 chunks** (81 ### + 1 h2-direct-body; the handoff's "84 chunk ids" is a stale count).

## Results (depth=20, K=20/K=6, graded n=100)

| variant | chunks | top1 | top3 | top5 | recall@5 | MRR | bytes@K=20 | bytes@K=6 |
|---|---|---|---|---|---|---|---|---|
| h3 (baseline) | 82 | 0.640 | 0.840 | 0.900 | 0.900 | 0.756 | 29 215 | 10 250 |
| h2-merge ⚠ saturated | 3 | (1.000)* | (1.000)* | (1.000)* | (1.000)* | (1.000)* | 76 990 | 76 990 |
| para-400 | 101 | 0.660 | 0.840 | 0.900 | 0.900 | 0.767 | 22 558 | **7 855** |
| para-800 | 94 | **0.670** | 0.840 | **0.910** | **0.910** | **0.771** | 24 281 | 8 584 |
| para-1600 | 84 | 0.640 | 0.840 | 0.890 | 0.890 | 0.756 | 28 386 | 9 982 |

\* trivially saturated: with 3 chunks a top-20 retrieval returns the whole corpus; all 29 unique expected ids live under the 3 h2 divisions (27 политика-и-поддержка / 2 новичкам / 0 лестница-курсов), so the section-prefix match is always true. Ranking is not measured at this granularity — excluded from knee.

## Negative-class verdicts (measured, not assumed)

1. **h2-merge did NOT collapse on hit-rate under the prefix-grading contract — it collapsed on bytes.** Predicted "3 giant chunks" realized exactly (82→3 chunks); hit metrics saturate trivially instead, and the practical verdict is economic: 76 990 bytes @K=6 = **7.5× the h3 baseline**. A single ~29 KB division is not a promptable chunk. The handoff's grading design (section-prefix match) was necessary and worked — it just measures section-level recall, not chunk-level precision, at that granularity.
2. **para same-section duplicates did not waste hit-slots at K ≤ 20** — para-400 holds 101 chunks (19 packets beyond the 82 sections) yet top1/top3/top5 ≥ h3. The duplicate cost shows only in bytes@K=20 relative to chunk size, and there para variants still win (packets are smaller): para-400 22 558 vs h3 29 215.

## Category D/F score floors (precision ≥ 95 %, coverage ≥ 30 %)

- **Category D (payment): unreachable on every fine-grained variant** — best precision 0.875 at coverage 0.471; the score bands of correct and incorrect top-1 intersect. This independently reproduces the known H3766 B5 finding and does not change with granularity (identical precision/coverage for h3/para-1600; D thresholds differ by ≤ 0.06).
- **Category F (materials): reachable** at threshold ≈ 15.8–16.1 (h3 15.8, para-400 16.1, para-800 16.0) with coverage 41.2 % — granularity moves the threshold by ≈ 0.3.
- h2-merge floors (D 2.7 / F 3.5 at coverage 1.000) are degenerate for the same saturation reason and must not be used as live thresholds.

## Knee

**para-400** — rule: lowest bytes@K=6 among non-saturated variants within 2 pp of the best top5. It keeps h3-level quality (top5 0.900 = h3, MRR +0.011) at **−23 % prompt bytes @K=6** (7 855 vs 10 250). **para-800** is the +1 pp top5/recall@5 option (0.910) at +9 % bytes (8 584) — the right pick if the corpus grill optimizes recall over bytes. para-1600 ≈ h3 (no benefit), h3 remains a valid coarse anchor.

## Repro

```bash
php artisan faq:chunk-sweep --out=docs/faq_chunk_sweep/sweep_14-12-2026.json
php artisan test --filter=FaqChunkSweepTest
```

Numbers are deterministic (BM25, no network, no dense leg); a rerun reproduces the table byte-for-byte given the same fixture/corpus on origin/main.

## Delivery

- **Changed:** new [`app/Console/Commands/FaqChunkSweep.php`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Console/Commands/FaqChunkSweep.php) (`faq:chunk-sweep`), new [`tests/Feature/Support/FaqChunkSweepTest.php`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/tests/Feature/Support/FaqChunkSweepTest.php) (144 assertions), `docs/faq_chunk_sweep/` (JSON + this report).
- **Unchanged:** `FaqCorpusParser`, `Bm25FaqRetriever`, `resources/knowledge/faq.md`, the fixture, all prod flags/config, `FaqRagScoreFloor`/`KnowledgeEvalCommand` (reused read-only).
- **Checks:** `php artisan test --filter=FaqChunkSweepTest` → PASS (144 assertions); neighbors `FaqRagEvalTest|ShadowScoreFloorTest|SupportFaqScoreDomainTest` → 9 passed, 1 pre-existing live-gate skip; sweep JSON committed.
- **Risks:** none to prod — measurement-only command, not wired into any lane; D-floor "unreachable" must not be read as a new threshold recommendation (it confirms the existing one).
- **Inspect:** the results table above; then `docs/faq_chunk_sweep/sweep_14-12-2026.json` → `.knee`, `.variants[].metrics`.
