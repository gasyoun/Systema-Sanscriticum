# PQC_CRYPTO_INVENTORY_2026-12-05.meta.md — metadoc about `PQC_CRYPTO_INVENTORY_2026-12-05`

_Created: 05-12-2026 · Last updated: 05-12-2026_

Companion metadoc for [PQC_CRYPTO_INVENTORY_2026-12-05.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PQC_CRYPTO_INVENTORY_2026-12-05.md).

## Subject

- **Document:** [PQC_CRYPTO_INVENTORY_2026-12-05.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PQC_CRYPTO_INVENTORY_2026-12-05.md)
- **Purpose:** point-in-time, read-only inventory of RSA, elliptic-curve and Diffie–Hellman usage (source, config, dependencies, keys/certs), plus SHA-1, MD5 and AES-128; one row per occurrence with protected data, ML-KEM/ML-DSA alternative and a replace-now / wait-for-library recommendation. Long-lived secrets are listed first (harvest-now-decrypt-later priority).
- **Audience:** MG deciding crypto-migration order; engineers touching webhook signatures, Telegram sessions, SSH deploy keys or cache/dedupe hashes.
- **Format / contract:** claims are file:line evidence at `origin/main` `3b8472e3`, re-verified in a fresh worktree. No prod probes, no secret values, no code changes. Out-of-repo surfaces (CDN TLS, KMS, auth providers) are documented from repo evidence only.

## Provenance

- **Authored:** 05-12-2026, read-only audit, then promoted to a durable doc and swept with `document_check.py` / `hub_append_check.py`.
- **Trust:** high for repository code/config and lockfiles; medium for vendor MTProto mechanisms (source inspection of `danog/madelineproto 8.7.0` only).
- **Retire when:** the RSA/Ed25519/DH rows have either migrated to ML-KEM/ML-DSA or been explicitly accepted with a dated ruling; then fold the residual into `CLAUDE.md` and archive this pair.

_Гасунс_
