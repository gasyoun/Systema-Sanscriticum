# CLAUDE.md

_Created: 07-05-2026 · Last updated: 08-12-2026_

**Systema-Sanscriticum** is the Laravel LMS for [samskrte.ru](https://samskrte.ru).
Open the matching section only — don't read end-to-end.

## Stack

Laravel 13/PHP 8.3 · Vite 8+Tailwind 4 · Filament v3 · Horizon/Redis · MySQL prod, SQLite tests.

## Watcher & worktrees (always-on)

An external watcher **reverts uncommitted working-tree changes** (HEAD survives).
Use `/watcher-safe-commit`: author outside the tree, land+commit in **one** shell invocation, verify vs HEAD.
New worktree: [worktree_bootstrap.ps1](scripts/worktree_bootstrap.ps1) (robocopy `vendor/`; never junction/symlink `vendor/`).
Never `git worktree remove`/`branch -D` without `git status --short` first.
Wrong-case `git add` is a no-op on Windows — take case from `git ls-files`.

## Money contour (always-on)

Revenue/access diffs (Tochka/PayPal webhooks, tariffs, `Payment::grantAccess()`, refunds) go through [`/money-pr-land`](https://github.com/gasyoun/claude-config/blob/main/commands/money-pr-land.md): worktree off `origin/main`, flag **default OFF**, money/access tests mandatory (`money-contour: no-auto-merge` is a reminder, not a merge ban).

- **`tariff.is_active` gates BUYING, not access.** `/checkout/{tariff}` binds `Tariff`, not `Course.is_visible` — a hidden course can still sell via direct curator link (`CatalogFamilyAudit::CLASS_CURATOR_GATED_SALE`). Never deactivate/hide/retire/delete on that inference.
- **No manual group assignment:** `Payment::processSuccessfulPayment()` → `Payment::grantAccess()`. Thresholds live in `config/{receivables,profit_funds,conversion,investment}.php` — never hardcode.
- **Recording course with 0 lessons:** fix with `catalog:mirror-recording-lessons` (dry-run first, writes only to `lessons`), never by granting cross-course access or touching tariffs/visibility.
- **Never grant homework review via `course_teacher`** (feeds `TeacherSalaryService`). Use `group_reviewer` (`users.id`). Settlement arithmetic only in `MutualSettlementService`, deducted before payout.

## Deploy / soft-alert (always-on)

Only `deploy.sh` — never `git pull` on prod (`docs/deploy.md`, `docs/server-resource-guards.md`, `docs/SERVER_SOFT_ALERT_PLAYBOOK.md`).
Soft TG «Кабинет: soft-сбой» + `auto_deploy.disabled`/tracked dirty ≠ cabinet down. **Never** edit tracked `app/`/`config/` on the VPS. Safe auto: `php artisan ops:soft-remediate` (origin-equal dirty only).

## Domain hazards & pointers

- **Teacher surfaces:** `RoleGate::seesTeacherSurfaces()`; `MODE_TEACHER` impersonation is `super_admin` only (`STAFF_IMPERSONATION`). Card holder sees own salary; school payroll stays `accounting()`.
- **CRM homework-pause:** append one dated line with «не давить» to `users.note` (never invent a `HomeworkSubmission` status). Rule: `docs/CRM_HOMEWORK_PAUSE_NOTE_2026.md`.
- **Staff instructions:** live inside the Filament page under the same `RoleGate` (never in public issues/repo/README).
- **Editorial style (RU):** [EDITORIAL_STYLE_GUIDE_2026.md](https://github.com/gasyoun/Uprava/blob/main/docs/SAMSKRTE_SAMSKRTAM_EDITORIAL_STYLE_GUIDE_2026.md); proof figures from `config/trust.php`; legal copy wins.
- **2FA:** `RequireTwoFactor` gates both panel stacks + non-panel data-mutation routes; **new mutation route outside panels ⇒ gate it**.
- **CourseCadence:** never sum streams (`total()`/`hours()` take longest; `progressLabel()` is `null` with >1 stream).
- **Reading packs:** frozen under `resources/data/` — never hand-edit; re-vendor via `scripts/vendor_cohort_start_chteniya_packs.py` / `scripts/vendor_nala_subhashita_packs.py`.
- **Queues:** nothing heavy on the request path. `ShouldQueue`-Mailable's **constructor runs IN the request** — only `handle()`/`attachments()` defer.
- **External integrations:**
  - Crypto/PQC: [docs/PQC_CRYPTO_INVENTORY_2026-12-05.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/PQC_CRYPTO_INVENTORY_2026-12-05.md) — update in same PR if adding asymmetric primitive, key file, or crypto dependency.
  - New Telegram send points must claim via [TelegramSendGuard](app/Support/TelegramSendGuard.php) before the API call.
  - n8n ZOOM 1.4: download only via fresh signed URL (≤24h); cleanup deletes only `…/executions/{{ .id }}*`.
- **Env inventory:** new `env()` key ⇒ run `php scripts/generate_env_inventory.php` in the same pass.
- **Time in tests:** pin via `Carbon::setTestNow` (avoid absolute-date fixtures vs `now()`).
- **Memory & hazards:** `.claude/projects/Systema-Sanscriticum/memory/`; org hazards in [Uprava DANGER_FACTS.md](https://github.com/gasyoun/Uprava/blob/main/DANGER_FACTS.md) and `AGENTS.md`.

_Dr. Mārcis Gasūns_
