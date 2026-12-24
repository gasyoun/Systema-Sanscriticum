# DECISIONS — FAQ-RAG chunk granularity (H8957 sweep consumption)

_Created: 14-12-2026 · Last updated: 14-12-2026_

_Dr. Mārcis Gasūns_

Ruling elicited interactively on 14-12-2026 by GLM 5.3 Flash (`glm-5.3-flash`). Evidence base: [chunk-sweep report](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/faq_chunk_sweep/H8957_CHUNK_SWEEP_REPORT_14-12-2026.md) · [sweep JSON](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/faq_chunk_sweep/sweep_14-12-2026.json) (payload [PR #4825](https://github.com/gasyoun/Systema-Sanscriticum/pull/4825), prose fixes [#4827](https://github.com/gasyoun/Systema-Sanscriticum/pull/4827)).

## D1 — Prod chunk granularity: keep h3

**Context.** H8957 measured the granularity ladder (h3 / h2-merge / para-400/800/1600) over the committed 100Q fixture with the verbatim parser+retriever: h3 top5 unique-section hit 0.900 at 10 250 prompt bytes @K=6; para-400 0.900 / 7 855; para-800 0.910 / 8 584; MRR h3 0.756, para-400 0.767, para-800 0.771. Category D floor stays unreachable at the R3 bar on every fine-grained variant. GTD row [ZI6](https://github.com/gasyoun/Uprava/blob/main/GTD_NEXT_ACTIONS.md) (MG @DECIDE, XS) carried the consumption decision.

**Options considered.**
- **Keep h3** — zero engineering, deltas are pp-level, nothing live is blocked. **CHOSEN.**
- **para-400** — equal top5 (0.900), MRR +0.011, −23 % bytes @K=6; rejected for now: parser engineering + flag + new eval gate with no felt prompt-cost pain; more same-section duplicates in top-K.
- **para-800** — +1 pp top5/recall@5 (0.910), −16 % bytes; rejected for now: the recall point is not needed today; same engineering cost as para-400.
- **h2-merge** — foreclosed by measurement: trivially saturated at 3 chunks (top-N ≡ 1.0), economic collapse 7.5× bytes @K=6; floors degenerate.

**Ruling (MG, interactive, 14-12-2026):** «Держать h3 сейчас» — keep h3.

**Consequences.** No code, corpus, flag or K change; GTD ZI6 closes as kept-h3; the para variants remain a measured headroom, not debt. Triggers to reopen this fork: the next RAG corpus grill, or curator-prompt cost becoming a live constraint. If ever adopted, the engineering shape is: greedy paragraph packing inside `FaqCorpusParser` behind a flag + a new eval gate on the adopted size (per the [report](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/faq_chunk_sweep/H8957_CHUNK_SWEEP_REPORT_14-12-2026.md) §Knee).
