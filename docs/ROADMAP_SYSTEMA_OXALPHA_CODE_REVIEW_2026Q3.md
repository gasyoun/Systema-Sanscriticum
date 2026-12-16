# Systema-Sanscriticum OxAlpha code-review roadmap

_Created: 26-08-2026 · Last updated: 16-12-2026_

> **Truth-pass 16-12-2026.** The retrospective and inactive gate design landed. The P1 fix was merged separately. Evidence: [#2124](https://github.com/gasyoun/Systema-Sanscriticum/pull/2124), [#2123](https://github.com/gasyoun/Systema-Sanscriticum/pull/2123).

Original review plan (H3546): Systema-Sanscriticum 30-day risk-ranked code review and future independent review gate.

## Wave 0

Install canonical GitHub adapter and labels in a setup-only green PR.

## Wave 1

Rank fixed-window PRs, retain at most ten executable-risk slices, run independent Standards and Spec passes, and publish an evidence ledger without merging axes.

## Wave 2

Reproduce candidates and merge only minimal regression-tested P0/P1 repairs.

## Wave 3

Design executable-path OxAlpha status review, extra human approval for sensitive paths, failure policy, rollout, observability, and rollback. Do not activate it.

## Non-goals

No P2/P3 fixes, deployment, generated-data rewrite, workflow activation, or protection mutation.

_Dr. Mārcis Gasūns_
