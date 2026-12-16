# LEGACY_HASH_GATE.meta.md — metadoc about `LEGACY_HASH_GATE`

_Created: 07-12-2026 · Last updated: 07-12-2026_

Companion metadoc for [LEGACY_HASH_GATE.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/LEGACY_HASH_GATE.md).

## Subject

- **Document:** [LEGACY_HASH_GATE.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/LEGACY_HASH_GATE.md)
- **Purpose:** current policy for the fail-closed CI/local gate that refuses new MD5/SHA-1 hash calls in `app/` and `config/`; explains the token-based detector, the reason-and-count allow-list, exit codes, enforcement surfaces, and maintenance when an exception is migrated away.
- **Audience:** engineers adding cache keys, dedupe markers or fingerprints in this repo; reviewers of PQC follow-up lanes; anyone debugging a red `Legacy hash call gate` CI step.
- **Format / contract:** normative where it differs from the point-in-time [PQC inventory](PQC_CRYPTO_INVENTORY_2026-12-05.md) §5; the gate implementation is `scripts/check_legacy_hash_calls.php`, the data is `scripts/legacy_hash_allowlist.json`, and the executable proof is `--selftest` plus `tests/Unit/Security/LegacyHashGateTest.php`.

## Provenance

- **Authored:** 07-12-2026 after PR #4666 P0 cleanup, in a fresh worktree off `origin/main` `b80a9181`; swept with `document_check.py`.
- **Trust:** high — refusal demonstrated on a live temporary `app/` file (exit 1) and on the clean tree (exit 0), with six CLI selftest controls and seven PHPUnit tests.
- **Retire when:** all persisted legacy hashes are migrated/versioned and the allow-list is empty; then delete the gate and fold its one-line rule into CLAUDE.md.

_Гасунс_
