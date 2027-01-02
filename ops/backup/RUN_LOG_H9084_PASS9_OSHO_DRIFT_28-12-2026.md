# RUN LOG — H9084 pass 9: osho drift recorded, B2 kit coverage holes closed (28-12-2026)

_Created: 28-12-2026 · Last updated: 28-12-2026_

Executor: OxAlpha lane (GLM-5.4, `zai-coding-plan/glm-5.4`), unattended, ~45 min budget. Probes ran
28-12-2026 12:07–12:24 UTC on `.92` (193.232.229.92) and `.91` (193.232.229.91). The handoff DoD
(immutable B2 receiver) is **still gated on the MG act** — GTD ZS3 (B2 bucket + keys). This pass is
the first one after an out-of-band change on `.92` that no pass had seen, and it closes the
B2-independent defects that change exposed.

## 1. What changed on the box between pass 8 (25-12) and this pass

- `/usr/local/sbin/systema-restic-run.sh` on `.92` was edited **26-12-2026 13:03:38Z** (mtime;
  sha256 `5ff1493393733f78…`): `RESTIC_REPOSITORY` now points at `rclone:osho:Backups/restic-servers`.
  `osho` is a second Google Drive remote on the box (`rclone about osho:` → Total 5 TiB, Used 6.2 GiB);
  the old `gdrive:` remote is still over quota (Total 15 GiB, Used 1.671 TiB, Free off).
- Since then `restic-backup.service` is green on every tick (26-12 15:30Z, 27-12 03:35Z, 27-12 15:34Z,
  28-12 03:37Z). Log line 28-12 03:37:22Z: `run_complete overall_rc=0 systema=OK samudra=OK gdrive=OK s3=SKIP`,
  size-sanity OK for both lanes. Repo at 12:11Z: 11 snapshots — 4 tagged `systema`
  (26-12 13:05:05Z → 28-12 03:36:43Z), 4 tagged `samudra` (26-12 13:13:45Z → 28-12 03:37:00Z), 3 not inspected.
- **Author not confirmed.** Uprava `origin/main` has zero hits for `rclone:osho` / `restic-servers`
  in `handoffs/`, `reports/`, `docs/`, `GTD_NEXT_ACTIONS.md` (searched 12:14Z). The same day `.91`
  `/etc/systema-backup/alert.env` was edited (26-12 05:49Z, backup suffix `bak-20261226-ivan-chat`).
  Consistent with an MG by-hand act; recorded here as **deployed state, not as an endorsement**.
- What this does **not** change: `osho` is a mutable remote behind a full-scope OAuth token, so the
  H9084 outcome (immutable B2 Object Lock receiver, append-only server key) still needs ZS3.
  `/root/.restic-b2.env` is still byte-identical to the template (sha256 `47e948d96a33c98c…`, mtime 17-12);
  `b2-cutover.sh check` → `REFUSE: RESTIC_B2_BUCKET is empty` (12:23:22Z); backrest config is still
  `repos: [systema-sftp]`, `plans: []` (modno 2).

## 2. Two coverage holes in the B2 kit, closed before the first real `apply`

The kit's backrest template had never been diffed against the data the deployed wrapper actually
protects. Measured on `.92`:

| path | size on disk | deployed wrapper | B2 template before | B2 template after |
|---|---|---|---|---|
| `/opt/samudra/db` | 5.5 GB (`corpus.db` 648,077,312 B + `backups/`) | backed up | **absent** | in `samudra-b2` |
| `/opt/samudra/corpus` | 4 KB | backed up | present | present |
| `/var/www/html/storage/app/backup-temp` | 6.2 GB (1 file) | excluded | **included** (canon); already excluded in the `.92` stage copy since 25-12 | excluded (2 patterns) |

Without the first fix, the planned sequence — `apply`, then retire `restic-backup.timer` — would have
left the Samudra database with **no off-site copy** (`/opt/samudra/corpus` alone is 4 KB). Without the
second, every B2 run would push up to 6.2 GB of rotating app-backup temp data.

**Load proof, not a schema guess.** The template carried the note «NOT yet confirmed — backrest must
accept them on first load». At 12:22:37Z a throwaway backrest 1.14.1 (`-config-file`/`-data-dir` under
`/tmp/h9084-dryrun`, `-bind-address 127.0.0.1:19898`, no B2 creds, placeholder endpoint) loaded the
merged config, scheduled `backup for plan "samudra-b2"` and `"systema-b2"` at `2026-12-28T15:30:00Z`,
started its web server, and shut down cleanly at the 20 s timeout. The live daemon stayed `active`.
The dry-run dir was removed. One warning to carry forward: `restic version 0.20.0 is newer than required
version 0.19.1, it may not be supported by backrest` (GTD ZS0 fork 2 — backrest upgrade).

## 3. Canon drifted from the box in three places — synced

| canon file on `main` before | box | now |
|---|---|---|
| `ops/backup/systema-restic-run.sh` — SFTP-era text (`sftp:restic-push@192.168.200.91:/systema`) + H8771 hints | Variant (a) → `rclone:osho` | byte-identical to the deployed wrapper (sha256 `5ff1493393733f78…`) |
| `ops/backup/backrest.service` — `BACKREST_RESTIC_COMMAND=/usr/bin/restic` | `/usr/local/bin/restic` + `EnvironmentFile=-/root/.restic-b2.env` | synced, header kept |
| `scripts/server_guards_n8n/manifest.psv` rows 112–113 + two `systema-size-sanity.*` templates | units masked since 17-12 | rows and templates removed |

Third row in detail: the pass-1 commit removed those rows, but PR #6301 was cut from another branch and
they never reached `main`. Effect on `.91`: the hourly `n8n-guards-verify.timer` warned twice per run
(`/etc/systemd/system/systema-size-sanity.{timer,service} — файла нет`, 48 lines/day on 26–27-12), and the
next `server_guards_apply.sh --profile n8n` run would have re-installed the unit files over the
`/dev/null` mask symlinks (`install` replaces the destination), un-masking the retired units.

## 4. Deployed in this pass (with backups)

- `.92` `/root/h9084-stage/backrest-config-b2-vps92-template.json` := new canon (sha256 `d087b75fc9bc4ea1`,
  mode 0600); previous copy kept as `.bak-20261228T122322Z-pre-pass9`. `b2-cutover.sh check` still
  refuses without creds — the fail-closed path is intact.
- `.91` `/opt/systema-guards/scripts/server_guards_n8n/manifest.psv` — 2 rows removed, 2 templates
  deleted; backup in `/root/h9084-pass9-manifest-backup-20261228T122325Z/`. One verifier run (the same
  command the timer runs, `--publish`): **0** size-sanity lines, summary `⚠ .91: 1 warning, 85 ok`.
  The one remaining warning is unrelated and untouched: `/opt/n8n/n8n_config_canary.py — содержимое
  разошлось с репозиторием`. Masked units intact (`-> /dev/null`).
- Side effect, stated: the `rclone about` probes refreshed an OAuth token, so
  `/root/.config/rclone/rclone.conf` has mtime 28-12 12:12Z. No secret was read into chat or a commit.

## 5. TG wart from pass 8 — root cause, no fix claimed

25-12 03:40:03Z–04:03Z: every Telegram send from `.92` failed (`Network request for 'sendMessage' failed!`,
`getUpdates: URLError(OSError(101, 'Network is unreachable'))`) while the tunnel to the NL host was down
(`ssh: connect to host <NL tunnel host> port 22: Connection timed out`, 03:40:36Z). Delivery was back at
15:52Z. So the three lost `run_fail` alerts were an egress outage, not an alert-sink bug — but the sink
is fire-once, so an alert raised during a tunnel outage is gone. Hardening is a separate unit (GTD row).

## 6. Not done here — and why

- B2 `init` / `apply` / `restore-proof`, `.91` canary B2 activation: ZS3 (MG act).
- Retirement of `restic-backup.timer` and `rclone cleanup gdrive:`: inside ZS0 fork 3. The timer now
  feeds a **live** second copy, so retiring it is a keep-or-retire call, not a cleanup step.
- **Retention 45d + weekly + monthly, check and forget have no artifact.** The `.92` half is
  `policyKeepAll` by design (an append-only key cannot forget or check); the admin-host half
  (`backrest-config-b2-adminhost-template.json`, referenced by `b2-cutover.sh`) does not exist in canon.
  It depends on ZS0 forks 1 (retention location) and 4 (policy counts). Until it exists, the legacy
  timer must not be retired.
- Live wrapper untouched: its log and alert labels still say `dest=gdrive` for the `osho` repo, and it
  runs no `forget`, so the osho repo grows by 2 snapshots per lane per day with no bound.
- Old history: `rclone:gdrive:Backups/restic-estate` is readable with `--no-lock` (160 snapshots;
  14 tagged `systema` and 14 tagged `samudra`, 25-11 → 08-12). A `restic copy` into B2 is possible after
  ZS3; the kit has no such step.

## 7. Checks

| check | result |
|---|---|
| `sha256sum /usr/local/sbin/systema-restic-run.sh` vs `git show main:ops/backup/systema-restic-run.sh` | PASS — identical (`5ff1493393733f78…`) |
| throwaway `backrest -config-file …` with the fixed template | PASS — both plans scheduled 15:30:00Z, clean shutdown |
| `/usr/local/sbin/b2-cutover.sh check` without creds | PASS — `REFUSE: RESTIC_B2_BUCKET is empty` |
| `.91` `n8n-guards-verify.service` one run | PASS — 0 size-sanity lines (`1 warning, 85 ok`) |
| `systemctl is-enabled systema-size-sanity.timer` on `.91` | PASS — `masked` / `inactive` |
| `journalctl -u b2-quota-deadman.service` 26–28-12 | PASS — daily run, SKIP pre-creds |
| `journalctl -u restic-backup.service` since 26-12 13:14Z | PASS — 4 ticks, 0 failures |

## 8. Delivery (five fields)

- **Changed:** canon — B2 backrest template (samudra `db` path, backup-temp excludes), wrapper + unit
  sync, size-sanity manifest/templates removal, runbook state block, this log. Box — `.92` stage template,
  `.91` live manifest + templates (backups listed in §4).
- **Unchanged:** B2 env file (still a template), backrest live config, deadman wiring, `.91` canary,
  the deployed wrapper itself, Laravel code.
- **Checks:** §7.
- **Risks:** the `osho` retarget is unconfirmed by its author; the cutover kit's admin-host half is
  missing; the live wrapper has no retention and mislabels the remote.
- **Inspect:** `git diff main -- ops/backup/backrest-config-b2-vps92-template.json`, then §2's table
  against `du -sh /opt/samudra/db /opt/samudra/corpus` on `.92`.

_Dr. Mārcis Gasūns_
