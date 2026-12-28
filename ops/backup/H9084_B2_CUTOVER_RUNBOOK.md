# H9084 Runbook — B2 Object Lock cutover for the estate restic lanes

_Created: 25-12-2026 · Last updated: 28-12-2026_

_Dr. Mārcis Gasūns_

## State after pass 9 (28-12-2026) — read this first, it supersedes the gdrive line below

- **`.92` legacy lane is GREEN again, on a new remote.** 26-12 13:03Z `systema-restic-run.sh` was
  repointed to `rclone:osho:Backups/restic-servers` (out-of-band, author unconfirmed, no Uprava record).
  Since then every `restic-backup.timer` tick succeeds (28-12 03:37Z: `overall_rc=0 … gdrive=OK`).
  `osho` is a mutable Google Drive with a full-scope token — it is a second copy, **not** the immutable
  receiver this runbook cuts over to. B2 is still gated on ZS3: `/root/.restic-b2.env` is still the
  empty template, `b2-cutover.sh check` still refuses.
- **B2 kit fixed before its first real use** ([run log](RUN_LOG_H9084_PASS9_OSHO_DRIFT_28-12-2026.md)):
  the `samudra-b2` plan now includes `/opt/samudra/db` (5.5 GB — it was missing; `/opt/samudra/corpus`
  is 4 KB), the `systema-b2` plan excludes `storage/app/backup-temp` (6.2 GB). Canon and the `.92` stage
  copy are identical (sha256 `d087b75fc9bc4ea1`). A throwaway backrest 1.14.1 load accepted the config
  and scheduled both plans at 15:30:00Z — the «NOT yet confirmed» note in the template is retired.
- **Retirement gate changed.** Do NOT retire `restic-backup.timer` right after B2 turns green. Two more
  conditions: (1) the admin-host half exists — retention 45d + weekly + monthly, check and forget have
  **no artifact today** (the `.92` half is `policyKeepAll` by design; `backrest-config-b2-adminhost-template.json`
  is referenced by `b2-cutover.sh` but not in canon; waits on ZS0 forks 1 and 4); (2) MG rules whether
  the `osho` lane stays as a second copy (ZS0 fork 3). Retiring the timer before (1) leaves B2 with no
  forget and no check anywhere.
- Optional, MG's call: `rclone:gdrive:Backups/restic-estate` is readable with `--no-lock` (160 snapshots,
  25-11 → 08-12), so history can be `restic copy`-ed into B2 after ZS3. Not in the kit.

## State after pass 2 (25-12-2026, OxAlpha executor)

- .92: restic 0.20.0 ✓; backrest daemon running; `/usr/local/sbin/b2-cutover.sh` installed (pass-1 staging promoted); `/root/.restic-b2.env` exists with **empty** `RESTIC_B2_BUCKET` / `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY`.
- .92: `b2-quota-deadman.timer` enabled (daily 06:05Z) — probe SKIPs (`REFUSE: RESTIC_B2_BUCKET is empty`) until the MG act fills the env; deadman→TG path proven live (one INFO receipt delivered 2026-12-25T12:35:40Z).
- .92: `backrest.service.d/h9084-b2-env.conf` carries `EnvironmentFile=/root/.restic-b2.env` — the daemon picks the creds up on first restart after the MG act.
- .92 gdrive lane: DEAD since 08-12 (403 storageQuotaExceeded retry loops, run FAIL twice daily, `restic-backup.timer` still active). `rclone cleanup gdrive:` executed 25-12-2026 — trash was 0 B, freed nothing; freeing real space = delete snapshots = MG ruling (GTD ZS0 fork 3).
- .91: `systema-size-sanity.timer` masked+inactive ✓ (hourly false alarms stopped); `canary.dests` carries a commented B2 line; `weekly_canary.sh` now sources optional `/etc/systema-backup/canary.env` (absent → no-op). Current dest `sftp-hub` checks the stale local staging repo (SFTP push removed 22-11-2026) — retire/re-target together with the old timers after B2 is green.

## THE blocker (human-only)

GTD **ZS3 (MG @DO)**: create the B2 bucket with Object Lock **enabled at creation** (default retention GOVERNANCE 30d → COMPLIANCE 30d after soak), two app keys — **server key read+write WITHOUT deleteFiles** (goes into `/root/.restic-b2.env` on .92), **admin key full** (admin host ONLY, never .92) — and fill the 3 empty values (+ recommended `RESTIC_B2_SOFT_BYTES` quota ceiling) into `/root/.restic-b2.env` (0600). No off-site snapshot writes until then; secrets never in chat.

## Post-MG-act sequence (pass 3 — one sitting, ~45 min)

```bash
ssh root@193.232.229.92
/usr/local/sbin/b2-cutover.sh check          # env + restic + repo reachability; must print CHECK OK
/usr/local/sbin/b2-cutover.sh init           # restic init on s3 B2 repos (systema, samudra), idempotent
/usr/local/sbin/b2-cutover.sh apply          # merge backrest plans, restart daemon, verify active
# wait for the 03:30Z or 15:30Z cron in the backrest plans (or trigger one plan from the backrest UI)
/usr/local/sbin/b2-cutover.sh restore-proof  # restores /etc/nginx/nginx.conf from newest systema snapshot, sha256 vs live
/usr/local/sbin/b2-quota-deadman.sh          # first real quota probe (needs RESTIC_B2_SOFT_BYTES set)
```

Then on .91: MG places the server key + fills `/etc/systema-backup/canary.env` (AWS_* vars) → uncomment the `b2|…` line in `/etc/systema-backup/canary.dests` → `systemctl start systema-canary.service` once for a green receipt.

Retirement (only after B2 green **and** both conditions in the pass-9 block above): `systemctl disable --now restic-backup.timer` on .92; on .91 re-target or decommission the weekly canary with a record (GTD ZS0 forks 1–4 still open: retention location, backrest 1.15.1, gdrive fate, retention policy).

## Evidence checklist (verifier opens first)

1. `restic snapshots --json` (latest, both lanes) against `s3:…/<bucket>/systema|samudra` — run on the admin host or with server key on .92.
2. `restore-proof` PASS line in `/var/log/restic-backup.log`-adjacent output / run log.
3. .91: `systemctl list-timers | grep size-sanity` → empty; `canary.log` shows a `b2` label OK row.
4. `journalctl -u b2-quota-deadman.service` shows a real `b2_quota status=OK` line (post-env-fill).
