_Created: 05-12-2026 · Last updated: 05-12-2026_

# Post-quantum crypto inventory — Systema Sanscriticum (05-12-2026)

Read-only audit of the repository at `origin/main` HEAD `3b8472e3` (verified in a fresh worktree). Scope: RSA, elliptic curves (Ed25519/ECDSA) and Diffie–Hellman in source, configuration, dependencies, key/certificate files, plus SHA-1, MD5 and AES-128. No production hosts were probed; no secret values were printed.

Legend: **ML-KEM** = post-quantum key establishment, **ML-DSA** = post-quantum signatures. Symmetric hashes and AES have no Shor-style PQ replacement; AES-256 keeps ~128-bit margin against Grover.

## 1. RSA / ECC / DH — one row per occurrence, long-lived secrets first

| # | File:line | Mechanism | Data protected | PQ alternative | Recommendation |
|---|---|---|---|---|---|
| 1 | [`config/services.php:197`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/config/services.php#L197), [`.env.example:364`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/.env.example#L364); `vendor/danog/madelineproto/src/Settings/Connection.php:36-59`, `src/SecretChats/SecretChatController.php:236-237,271-272`, `src/MTProto/AuthKey.php:55-59`, `src/DataCenterConnection.php:184-206`; `composer.json:22` → `danog/madelineproto 8.7.0` | Telegram **MTProto**: RSA server authorization + **Diffie–Hellman** → 2048-bit `auth_key`, PFS temporary keys, IGE/AES-256 inside | Telegram support/userbot sessions, student PII, attachments; session lives for years in `storage/app/telegram-support/.../session.madeline` | **ML-KEM** for `auth_key`/session-key agreement + **ML-DSA** instead of RSA server authentication | **Дождаться поддержки в библиотеке** — MTProto and MadelineProto have no ML-KEM/ML-DSA. Compensate now: rotate sessions, retire perpetual userbot sessions. 🔴 Highest HNDL priority |
| 2 | [`docs/deploy.md:51`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/deploy.md#L51), [`CHANGELOG.md:2532`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/CHANGELOG.md#L2532) | `/root/.ssh/id_ed25519_github_systema`, **Ed25519 (ECC)**, no passphrase, no expiry, read-only deploy key | Source-code supply chain (`git pull` on prod) | **ML-DSA** (or hybrid SSH signature) | **Дождаться поддержки в библиотеке** (OpenSSH). Now: short-lived SSH certs, rotate the keypair |
| 3 | [`ops/backup/RUN_LOG_H3174_WAVE0_19-08-2026.md:56`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/ops/backup/RUN_LOG_H3174_WAVE0_19-08-2026.md#L56) | **Ed25519** keypair for SFTP backups on `.92` | DB backups containing PII and payment data | **ML-DSA** | **Дождаться поддержки в библиотеке** (SSH/SFTP). Now: rotation, finite key lifetime |
| 4 | [`ops/backup/RUN_LOG_H4988_OTHER_PUSHER_LOCK_RACE_16-09-2026.md:18`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/ops/backup/RUN_LOG_H4988_OTHER_PUSHER_LOCK_RACE_16-09-2026.md#L18) | MG's own `id_ed25519` (**ECC**), root SSH on `.91` | Root access to the production host | **ML-DSA** | **Дождаться поддержки в библиотеке**. Now: short-lived certs / hardware token |
| 5 | [`config/money_sli.php:20-23`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/config/money_sli.php#L20-L23), [`app/Console/Commands/MoneySliSyntheticPay.php:207`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Console/Commands/MoneySliSyntheticPay.php#L207) | `MONEY_SLI_WEBHOOK_PRIVATE_KEY` (PEM, `openssl genrsa`), **RSA**, RS256 | Authenticity of the daily synthetic-payment SLI probe; generated once per env, long-lived | **ML-DSA** | **Дождаться поддержки в библиотеке**: `firebase/php-jwt v7.1.0` supports EdDSA but not ML-DSA (EdDSA is ECC, not PQ) |
| 6 | [`app/Http/Controllers/WebhookController.php:21,24,34-36,39,262,272,279`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Http/Controllers/WebhookController.php#L21), [`.env.example:477`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/.env.example#L477), [`docs/webhook-security.md:25`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/webhook-security.md#L25) | Hard-coded **RSA JWK** of Tochka bank, `JWK::parseKey(...,'RS256')` + `JWT::decode` | Payment-webhook authenticity → payment status and paid course access | **ML-DSA** | **Дождаться поддержки в библиотеке**: the bank must publish an ML-DSA JWK and php-jwt must verify it. Public key, not a secret; rotation is provider-side |
| 7 | [`config/services.php:56-61`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/config/services.php#L56), `WebhookController.php:41-46,272-281` | **RSA JWK** SLI fallback, same RS256 | Test webhook authenticity inside the verification path | **ML-DSA** | **Дождаться поддержки в библиотеке** |
| 8 | `composer.json:25`, `composer.lock:5066-5068`, `vendor/firebase/php-jwt/src/JWT.php:59-68,277-301,336-364` | `firebase/php-jwt v7.1.0`: RS256/PS256/ES256/**EdDSA (Ed25519)** | JWT signing/verification primitives | **ML-DSA** | **Дождаться поддержки в библиотеке** (no ML-DSA JWS yet) |
| 9 | `composer.lock:3370`, `vendor/phpseclib/phpseclib` (`3.0.58`) | **RSA**, AES, SSH2, SFTP, X.509; PS256 support and MadelineProto dependency | Fallback PS256 signatures, SSH transport | **ML-DSA** | **Дождаться поддержки в библиотеке** |
| 10 | `tests/Feature/Webhooks/TochkaWebhookTest.php:38,69,85`; `TochkaWebhookSliFallbackTest.php:5,37,40,74,77,108`; `TochkaWebhookBreakerTest.php:35,65`; `tests/Feature/Fiscal/DigitalKassaReceiptTest.php:40,71`; `tests/Feature/Console/MoneySliSyntheticPayCommandTest.php:7,34,64`; `tests/Feature/BookClub/BookClubWebhookTest.php:34,65`; `tests/Feature/TelegramWebhookCertificateTest.php:34` | Throwaway **RSA** keypairs and a fake certificate fixture; no production data | Nothing in production | **ML-DSA** | **Дождаться поддержки в библиотеке** (test migration follows rows 5–8) |

Config finding: `.env.example:477` declares `TOCHKA_WEBHOOK_PUBLIC_KEY=`, but `config/services.php` has no `services.tochka.webhook_public_key` key. Production therefore always uses the constant at `WebhookController.php:24`; tests inject `config()` directly. Fix the config when migrating to ML-DSA — editing `.env` alone will not help.

Documentation-only mentions (not separate crypto uses): `app/Http/Controllers/README.md:30`, `routes/README.md:70`, `config/README.md:34`, `AUDIT_PLAN.md:85,270`, `AUDIT_REPORT.md:162`, `docs/AUDIT_EXTERNAL_PERIMETER_14-09-2026.md:38`. Regex false positives (`conversation`, `TeacherSalary`) were discarded. `git ls-files` found **no tracked key/certificate files** in the main tree; the only PEM set is a dev-only fixture in a separate worktree (`vendor/amphp/http-server/tools/tls/`).

## 2. SHA-1 and MD5 — deprecated, must be removed

50 occurrences in 31 files under `app/` and `config/`, plus scripts/docs. No PQ replacement applies (symmetric hashes); move to SHA-256/512.

### SHA-1

| File:line | Context | Recommendation |
|---|---|---|
| `app/Support/Totp.php:8,35,110` | HMAC-SHA1 TOTP (RFC 6238), `algorithm=SHA1` | **Дождаться поддержки в библиотеке/протоколе** — changing the algorithm breaks issued tokens; use SHA-256 for new enrollments |
| `app/Services/Webinar/BigBlueButtonService.php:18` | `checksum = sha1(callName + query + sharedSecret)`, skeleton driver | **Дождаться поддержки в библиотеке** — BBB spec dictates SHA-1; not deployed |
| `app/Support/LoginThrottle.php:16,17,91,96`; `app/Services/Access/StudentUnblockService.php:55,56,78` | `sha1(email/ip)` throttle keys — hashed PII in Redis/logs | **Заменить сейчас** on SHA-256, migrate live keys |
| `app/Console/Commands/ImportIpBookExpenses.php:26,186`; `ImportIpStatementExpenses.php:34,173`; `database/migrations/2026_09_05_200000_create_ip_expenses_table.php:62` | `import_hash` for financial-import idempotency | **Заменить сейчас**, with backfill of existing rows |
| `app/Services/Ledger/LedgerService.php:219,254` | `rerecord:<id>:<sha1>` reversal key | **Заменить сейчас**, with key migration |
| `app/Support/MoneySli/MoneySliAlerter.php:82`; `app/Support/SearchIndexBuilder.php:86`; `app/Services/Banners/LessonBannerService.php:108`; `app/Services/HindiTranscriptDrillExtractor.php:297,318`; `app/Services/OpenLessonCards/OpenLessonCardBuilder.php:147,200`; `app/Console/Commands/RepliesReviewCommand.php:99,138,141,290` | Alert fingerprints, index filenames, dedupe/randomization | **Заменить сейчас** on SHA-256 (preserve prefix/length where needed) |

### MD5

| File:line | Context | Recommendation |
|---|---|---|
| `app/Services/Access/AccessAttemptLogger.php:101` | alert dedupe by email+IP | **Заменить сейчас** |
| `scripts/check_faq_corpus_drift.py:64,66,69,70` | PHP parity with `md5($part)`, explicit `noqa: S324` | **Заменить сейчас** together with `FaqCorpusParser.php:158` |
| `app/Http/Controllers/Api/PublicScheduleController.php:36`; `Api/VkBotController.php:52`; `app/Console/Commands/KanvaIngestTimingsCommand.php:63`; `PostMonthlySchedule.php:123`; `StoriesFromHarvestCommand.php:23,68`; `app/Services/Anons/VideoAnons/VideoAnonsStoriesService.php:109,134` | cache keys, `source_key` | **Заменить сейчас**, version the keys |
| `app/Services/Support/Faq/FaqCorpusParser.php:47,158`; `app/Services/Telegram/MadelineSessionContext.php:73,79`; `app/Services/SanskritGlossary.php:99`; `app/Services/Nlp/CascadeLemmatizer.php:101`; `app/Services/HindiTranscriptDrills.php:193`; `HindiAttachmentDrills.php:72`; `HindiDictionaryDrills.php:173`; `app/Support/TranscriptParser.php:66`; `app/Models/DictionaryWord.php:65`; `app/Services/CourseMaterialsArchiver.php:34`; `app/Services/Seo/CourseContentAudit.php:59` | cache, slugs, content dedupe | **Заменить сейчас** |
| `scripts/h5443_ledger_mariadb_proof.sh:57,60`; `docs/SEO_*`, `docs/EVIDENCE_*`, `docs/POLICY_PRIVACY_DBIP_ATTRIBUTION_PATCH_2026-10.md:30-37` | schema/document checksum pins | **Заменить сейчас**, recalculate pins |

## 3. AES-128 → AES-256

No AES-128 found in the repository. [`config/app.php:138`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/config/app.php#L138) already uses `AES-256-CBC`; the local `APP_KEY` is `base64:` + 43 chars = 32 bytes. Out-of-repo check remains: `scripts/n8n_zoom_per_account_probe.js:13,19,28` decrypts n8n Zoom credentials with `N8N_ENCRYPTION_KEY` — confirm it is 32 bytes (CryptoJS with 16 bytes yields AES-128).

## 4. Outside the repository

| Surface | Evidence in repo | Action |
|---|---|---|
| **CDN / origin TLS** | `.github/workflows/uptime-samskrte.yml:152-167`; `docs/AUDIT_EXTERNAL_PERIMETER_14-09-2026.md:50,78`; `docs/AUDIT_152FZ_*_suveren-*.json:14-15,219-220` (Let's Encrypt); `docs/INSTITUTE_MONETIZATION_PLAN_2026H2.md:140` (certbot --nginx); `docs/OPS_SUPPORT_JIVO_PARITY_LIVE_SNAPSHOT_12-10-2026.md:13` (edge IP `.92`, not CF-proxied); `config/egress.php:12` | ECDHE → hybrid **X25519+ML-KEM-768** in TLS 1.3 when CDN/nginx/OpenSSL supports it; certificate signatures RSA/ECDSA → **ML-DSA** when the CA supports it. **Дождаться поддержки в библиотеке/CDN** |
| **KMS / key store** | No dedicated KMS in repo: prod `.env` (`APP_KEY`, `TOCHKA_API_TOKEN`, `TELEGRAM_*`), encrypted Eloquent casts (`docs/webhook-security.md:43`), n8n credential vault + host env (`docs/ARCHITECTURE_SYSTEMA_N8N_SERVER_OPS.md:39,92`), `/root/.ssh/*`, `.madeline` sessions | **ML-KEM** for key wrapping and **ML-DSA** for KMS API auth — after provider support. Now: inventory and shorten lifetimes of `APP_KEY` and `.madeline` |
| **Auth / signature providers** | Tochka RSA RS256 JWK, PayPal `cert_url` (`app/Services/Payments/HttpPaypalWebhookSignatureVerifier.php:43`), Google/Yandex Socialite OAuth (`docs/GOOGLE_CALENDAR_VERIFICATION_PACK_H4434.md:13,18-25`), Zoom S2S OAuth + HMAC (`config/services.php:639-640`, `ZoomWebhookController.php:29,91`), Telegram MTProto, GitHub deploy-key registration, VK/MAX symmetric secrets | **ML-DSA** for provider signature verification — **дождаться поддержки в библиотеке и у провайдера**; Telegram only after a PQ MTProto transport exists |
| **Dev artifact outside main tree** | `GitHub-worktrees/Systema-Sanscriticum/marketing-accents-1011/vendor/amphp/http-server/tools/tls/{localhost.pem,localhost.key.pem,localhost.cert.pem}` | Local dev TLS only; remove with the worktree, not part of the PQ inventory |

## 5. P0 closure — 06-12-2026

Done in this pass (ephemeral cache/lock/throttle/fingerprint keys only):

- MD5 → `hash('sha256', …)`: 15 call sites in 14 files — `KanvaIngestTimingsCommand`, `PostMonthlySchedule`, `PublicScheduleController`, `VkBotController` (600 s dedupe), `AccessAttemptLogger` (TTL alert dedupe), `CourseMaterialsArchiver`, `HindiAttachmentDrills`, `HindiDictionaryDrills`, `HindiTranscriptDrills`, `CascadeLemmatizer`, `SanskritGlossary`, `CourseContentAudit`, `MadelineSessionContext` (lock names), `TranscriptParser`.
- SHA-1 → `hash('sha256', …)`: 11 call sites in 7 files — `RepliesReviewCommand`, `StudentUnblockService`, `LessonBannerService`, `HindiTranscriptDrillExtractor`, `ZoomService`, `LoginThrottle`, `MoneySliAlerter`.
- Config: `config/services.php` now declares `services.tochka.webhook_public_key`, so `TOCHKA_WEBHOOK_PUBLIC_KEY` from `.env.example` is actually consumed (empty value preserves the hardcoded JWK fallback); regression test added in `TochkaWebhookTest`.

Deliberately NOT changed here (separate lanes, persisted or external contracts): financial `import_hash` and `LedgerService` `rerecord:` keys (need backfill), persisted `source_key`/slugs/dev IDs, generated index/card filenames, `FaqCorpusParser` PHP↔Python MD5 parity, `LessonAiService` fingerprint (paid regeneration), TOTP HMAC-SHA1, BBB checksum, and MD5 pins in docs.

**Follow-up (07-12-2026):** new legacy calls are now blocked fail-closed by the CI/local gate described in [docs/LEGACY_HASH_GATE.md](LEGACY_HASH_GATE.md); 14 surviving calls (11 files) are pinned there with reasons and expected counts. Lane B (finance) shipped the same day: `ip_expenses.import_hash` backfilled to `sha256:<hex>` under dual-read, ledger `rerecord:` keys migrated by versioned writes (immutable rows are not rewritten), new-format writes behind `PQC_FINANCIAL_SHA256_ENABLED` (default OFF). This inventory stays a point-in-time audit; the gate doc is the current policy for `app/` and `config/`.

## 6. Validation note

Checks run: precise `git grep` over app/config/routes/database/deploy/ops/scripts/tools/.github/lockfiles; `git ls-files` for `*.pem|key|crt|pfx|jks|pub` (none tracked); `composer.lock` JSON parse for versions; inspection of `vendor/firebase/php-jwt/src` and `vendor/danog/madelineproto/src`; env variable **names** only, no values; SHA-1/MD5 count (50/31). Line numbers re-verified at `origin/main` `3b8472e3`.

Not checked: live hosts `.91`/`.92`, CDN, KMS and providers (no prod probes); git history for deleted keys; n8n encrypted blobs; no tests executed. Confidence: high for repository code/config, medium for vendor MTProto mechanisms (source inspection only).

_Гасунс_
