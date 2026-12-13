# PLAN — Mini-app for Telegram, VK, MAX (samskrte)

_Created: 2026-12-13 · Status: **active** (D1–D6 confirmed via «исполняй»; W1–W2 shipped, W0/W3/W4 pending) · Owner: MG · Repo: gasyoun/Systema-Sanscriticum_

Owner-facing brief: [`artifacts/brief.md`](artifacts/brief.md) (RU). This file is the delivery map.

## Goal

Ship one student-facing mini-app that opens inside **Telegram**, **VK** and **MAX** and serves the
existing samskrte.ru **site** (catalog) and **student cabinet** (Today, course, lesson, homework,
schedule, SRS), with passwordless entry for students already linked to a messenger.

## Done means

1. A button in each bot opens the cabinet inside the messenger.
2. A student with `users.telegram_id` / `vk_id` / `max_user_id` gets in **without a password**.
3. An unlinked visitor sees email+password login; the link is stored afterwards — no second prompt.
4. Cabinet screens work inside: Today, course, lesson video, homework, schedule, SRS deck.
5. Catalog is public; “Buy” opens Tochka checkout in the **system browser**.
6. The website and the normal browser cabinet behave exactly as before; one flag disables everything.

## Reuse baseline (verified in the repo, 2026-12-13)

| Fact | Where |
|---|---|
| Platform ids already stored | `users.telegram_id` (bigint unique), `users.vk_id`, `users.max_user_id`; `social_accounts` |
| One-time link login exists | `MagicLinkToken`, `TelegramLoginService`, `TgLoginLinkController` |
| Cabinet + lesson + homework + schedule + SRS | `/dvaram*` routes, `StudentController`, Blade views |
| Hybrid cabinet (job-nav shell) | `features.cabinet_hybrid` + `resources/views/student/hybrid/*` (flag OFF, R20) |
| Catalog + checkout | `ShopController`, `/checkout/{tariff}`, Tochka webhook |
| Bots | `STUDENT_TELEGRAM_BOT_TOKEN`, VK webhook, MAX bot in `MarketingSetting` |
| API (optional, not on the path) | `/api/v1` Sanctum: auth, courses, lessons |
| CSP (report-only) | `AddCspReportOnly` — `frame-ancestors 'self' https://samskrtam.ru` |
| PWA manifest | `public/manifest.webmanifest` (already exists) |

## Non-goals

Store apps (Capacitor wave), in-messenger payments, push (bots cover it), teacher/admin surfaces,
SPA rewrite, English UI, new domain or server.

## Decisions to confirm

| # | Fork | Recommendation |
|---|---|---|
| D1 | MVP scope | **Catalog + cabinet** (both halves of the ask); cabinet-only as fallback |
| D2 | Entry | **Passwordless for linked users**, email+password for the rest, link stored after login |
| D3 | Payments | **Web checkout in the system browser** (Tochka), never inside the messenger |
| D4 | Platform order | **Telegram → VK → MAX** (MAX needs partner verification + moderation) |
| D5 | Shell | **Inject mini chrome into `layouts/student`** under a session guard (not new screens) |
| D6 | Identity write | Bind only an **empty** platform id; never overwrite; conflict → 403 + log |

## Waves

### W0 — Prerequisites (human, no code)

- VK: create a **mini-app** type application, set `https://samskrte.ru/app`, take app id + secure key.
- MAX: confirm partner profile (RF ИП), attach the URL to the existing bot, choose button type.
- Telegram: set the student bot's menu button to `https://samskrte.ru/app`.
- Legal: privacy-policy paragraph for the three messengers; MAX rules read-through.

**Exit:** ids/keys in hand; URLs fixed. **Blocks:** W4 only.

### W1 — Platform auth bridge (agent, PR)

- `app/MiniApp/*` (Platform enum, LaunchData, three verifiers, IdentityBinder, LaunchRecorder, MiniTokenIssuer).
- `POST /app/session` + `GET /app` loader; `ResolveMiniPlatform` middleware; `features.mini_app`.
- Two additive migrations (`mini_app_launches`, `mini_app_tokens`).
- Tests with **real vectors**: VK's documentation example, a generated Telegram vector, a generated MAX vector;
  freshness, replay, wrong hash, conflict, flag-off.

**Exit:** a signed launch logs in the right user; invalid/expired/replayed payload gets 401; flag off → 404.

### W2 — Mini shell (agent, PR)

- `resources/views/miniapp/partials/chrome.blade.php` + tabs; guarded include in `layouts/student`.
- `boot.js` / `bridge.js` + three adapters (ready, theme, back, openLink, close).
- `/app` public entry (catalog) + login screen inside the shell; `/app/more`.
- Safe-area, `100dvh`, external links through `openLink`.

**Exit:** on a phone inside Telegram the cabinet looks like an app; browser cabinet unchanged (test).

### W3 — Site & bot entry points + analytics (agent, PR)

- Header links “Open in Telegram / VK / MAX” (with utm), bot menu buttons, direct-link docs.
- Metrika goals `miniapp_login`, `miniapp_catalog_buy`, `miniapp_lesson_open`.
- `mini_app_launches` weekly SQL report (no PII).

**Exit:** a post with a direct link brings a new visitor into the catalog and the goal fires.

### W4 — Per-platform pilot (human + agent)

- Turn on TG → VK → MAX one by one on prod; 1–2 real students per platform.
- Fix platform-specific fallout (cookies, iframe, video, back button).

**Exit:** checklist in `artifacts/deploy.md` §5 green on all three.

### W5 — Release & polish (agent, PR)

- `docs/ROADMAP_MINI_APP_TG_VK_MAX_2026_2027.md` truth-passed; README “Next” row; CHANGELOG.
- Flag matrix documented; rollback proven once on staging.

**Exit:** docs match reality; rollback drill recorded.

## Acceptance gates (mechanical)

```bash
C:\php83\php.exe artisan test --filter=MiniApp
C:\php83\php.exe artisan pint --dirty
php scripts/generate_env_inventory.php --check
npm run build
```

Plus: `git diff` touches no pricing/access code; `features.mini_app` OFF keeps `/app` at 404.

## Tracking

- One handoff per wave (W1, W2, W3, W5), minted when the plan is approved.
- ROADMAP row in `docs/ROADMAP_2026_2027.md` + README “Next” entry at W1 start.
- Human steps (W0, W4) mirrored to Uprava `GTD_NEXT_ACTIONS.md` as `@DO`.

## Open questions

1. Scope: catalog + cabinet, or cabinet only? (D1)
2. Entry: passwordless-for-linked acceptable? (D2)
3. Platform order: TG → VK → MAX, or MAX earlier? (D4)
