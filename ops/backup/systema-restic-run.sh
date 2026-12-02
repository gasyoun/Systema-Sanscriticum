#!/usr/bin/env bash
set -uo pipefail

LOG=/var/log/restic-backup.log
export RESTIC_PASSWORD_FILE=/root/.restic-pass
export RESTIC_REPOSITORY=sftp:restic-push@192.168.200.91:/systema
export HOME=/root
RESTIC_ARGS=(-o "sftp.command=ssh restic-push@192.168.200.91 -i /root/.ssh/id_restic_push -o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=3 -s sftp")

DUMP_SCRIPT=/usr/local/sbin/systema-db-dump.sh
SAMUDRA_DB_DIR=/opt/samudra/db
S3_ENV_FILE=/root/.restic-s3.env
S3_ENDPOINT=https://storage.yandexcloud.net
ts() { date -u +%Y-%m-%dT%H:%M:%SZ; }

# 101026 (#3126): single-flight guard. 09-10 21:33 an out-of-band manual restic
# hung for ~9h holding the repo exclusive lock; every timer run kept failing on
# "repo already locked". Flock prevents overlapping runs; the ssh keepalive above
# bounds a hung SFTP leg to <=60s instead of forever.
exec 9>/var/lock/systema-restic-run.lock
if ! flock -n 9; then
    echo "$(ts) run SKIPPED: another restic run holds the flock" >>"$LOG"
    exit 0
fi

# H3177: failure alerts reach Telegram via the shared sink (host + lane + log tail).
ALERT_SCRIPT=/usr/local/sbin/systema-backup/backup_alert.py
alert_fail() { # alert_fail LANE SUBJECT
    local lane="$1" subject="$2"
    if [ -x "$ALERT_SCRIPT" ]; then
        "$ALERT_SCRIPT" ERROR "run_fail:${lane}" \
            "[RUN FAIL] ${subject} on $(hostname) — lane ${lane}" \
            "$(tail -n 8 "$LOG" 2>/dev/null | cut -c1-400)"
    fi
}

overall_rc=0

# 1. dump the Systema (Laravel) DB
# H3038: the hour-gate (00/06/12/18 UTC) made sense under the hourly timer, but
# on 17-10 MG cut the cadence to DAILY 03:30 UTC (issue #3038, H6352-r9) — with
# hours 03-04 after jitter the gate skipped EVERY run and the DB dump went
# stale (found 20-10: laravel.sql frozen since 17-10). Un-gated: ONE DUMP PER
# RUN, so the DB RPO now follows the timer: <=12h since 25-10-2026, when MG
# added a second daily push at 15:30Z (GTD WHL, «add second») instead of
# restoring the hourly cadence. Runs are ~10x cheaper now (~10 MB packs/run)
# than the hourly era, so the inflow concern is moot.
if "$DUMP_SCRIPT" >>"$LOG" 2>&1; then
    dump_status=OK
else
    dump_status=FAIL
    overall_rc=1
    alert_fail systema-dump "DB dump step failed (systema-db-dump.sh)"
fi

# 2. systema lane: restic backup of the DB dump + storage/app + .env + nginx (SFTP leg)
if restic "${RESTIC_ARGS[@]}" --no-lock backup --tag systema \
    /var/backups/systema/db \
    /var/www/html/storage/app \
    /var/www/html/.env \
    /etc/nginx \
    --exclude 'storage/app/Laravel/*' \
    --exclude '*.log' \
    --exclude '*/cache/*' \
    >>"$LOG" 2>&1; then
    systema_status=OK
else
    systema_status=FAIL
    overall_rc=1
    alert_fail systema-sftp "restic backup (systema→sftp) failed"
fi
echo "$(ts) lane=systema dest=sftp dump=${dump_status} backup=${systema_status}" >>"$LOG"

# 3. samudra lane: SamudraManthanam DB is SQLite (file-covered) per S0.6 DEFAULT — no separate dump. (SFTP leg)
if restic "${RESTIC_ARGS[@]}" --no-lock backup --tag samudra \
    "$SAMUDRA_DB_DIR" \
    /opt/samudra/corpus \
    --exclude '*.log' \
    >>"$LOG" 2>&1; then
    samudra_status=OK
else
    samudra_status=FAIL
    overall_rc=1
    alert_fail samudra-sftp "restic backup (samudra→sftp) failed"
fi
echo "$(ts) lane=samudra dest=sftp backup=${samudra_status}" >>"$LOG"

# 3b. size-sanity assertion (H3178 criterion 2.4) — inline in every run:
# the newest snapshot of each tag must carry >= 80% of its predecessor's
# payload, else THIS RUN FAILS (replays the 11 MB-stub-vs-1.4 GB incident).
SANITY_SCRIPT=/usr/local/sbin/systema-backup/size_sanity_check.py
SFTP_OPTS='"-o" "sftp.command=ssh restic-push@192.168.200.91 -i /root/.ssh/id_restic_push -o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=3 -s sftp"'
if [ -x "$SANITY_SCRIPT" ]; then
    for TAG in systema samudra; do
        if RESTIC_CLI_OPTS="$SFTP_OPTS" python3 "$SANITY_SCRIPT" --repo "$RESTIC_REPOSITORY" \
            --password-file "$RESTIC_PASSWORD_FILE" --tag "$TAG" --quiet-pass; then
            echo "$(ts) lane=${TAG} dest=sftp size_sanity=OK" >>"$LOG"
        else
            rc=$?
            echo "$(ts) lane=${TAG} dest=sftp size_sanity=FAIL rc=${rc}" >>"$LOG"
            overall_rc=1
        fi
    done
else
    echo "$(ts) lane=size-sanity dest=sftp status=SKIP reason=no-${SANITY_SCRIPT}" >>"$LOG"
fi

# H8771: stale / missing restic evidence operator hints — point to timer & journal
# Check latest snapshot age per tag; alert if older than guard threshold
RESTIC_CLI_OPTS_SNAP="$SFTP_OPTS"
for TAG in systema samudra; do
    LATEST=$(RESTIC_CLI_OPTS="$RESTIC_CLI_OPTS_SNAP" restic --repo "$RESTIC_REPOSITORY" \
        --password-file "$RESTIC_PASSWORD_FILE" snapshots --tag "$TAG" --json 2>/dev/null \
        | jq -r '.[0].time // empty')
    if [ -n "$LATEST" ]; then
        SNAP_AGE_SECONDS=$(( $(date -u +%s) - $(date -u -d "$LATEST" +%s) ))
        SNAP_AGE_HOURS=$(( SNAP_AGE_SECONDS / 3600 ))
        # Guard threshold: 24h for daily timer, 48h hard max (retained from H3178/H6352)
        if [ "$SNAP_AGE_HOURS" -ge 24 ]; then
            echo "$(ts) lane=${TAG} dest=sftp restic_evidence=STALE age=${SNAP_AGE_HOURS}h" >>"$LOG"
            if [ -x "$ALERT_SCRIPT" ]; then
                "$ALERT_SCRIPT" WARN "restic_evidence:stale:${TAG}" \
                    "[RUN FAIL] restic snapshot for tag ${TAG} is ${SNAP_AGE_HOURS}h old — expected within 24h per daily timer" \
                    "$(tail -n 8 "$LOG" 2>/dev/null | cut -c1-400)"
            fi
        else
            echo "$(ts) lane=${TAG} dest=sftp restic_evidence=FRESH age=${SNAP_AGE_HOURS}h" >>"$LOG"
        fi
    else
        echo "$(ts) lane=${TAG} dest=sftp restic_evidence=MISSING no-snapshots" >>"$LOG"
        if [ -x "$ALERT_SCRIPT" ]; then
            "$ALERT_SCRIPT" ERROR "restic_evidence:missing:${TAG}" \
                "[RUN FAIL] no restic snapshots found for tag ${TAG} — evidence missing" \
                "$(tail -n 8 "$LOG" 2>/dev/null | cut -c1-400)"
        fi
    fi
done

# SFTP aggregate for the run summary (fast local copy must never wait on S3 — H3175 push order rule)
if [ "$systema_status" = OK ] && [ "$samudra_status" = OK ]; then
    sftp_agg=OK
else
    sftp_agg=FAIL
fi

# 4. S3 leg (H3175 wave 1): immutable offsite, ONLY when provisioned.
#    Contract: /root/.restic-s3.env (0600 root:root) defines
#      RESTIC_S3_BUCKET, RESTIC_AWS_ACCESS_KEY_ID, RESTIC_AWS_SECRET_ACCESS_KEY
#    Push order is deliberate: SFTP above already succeeded before any S3 traffic.
s3_status=SKIP
if [ -r "$S3_ENV_FILE" ] && [ -s "$S3_ENV_FILE" ]; then
    # shellcheck disable=SC1090
    if ! . "$S3_ENV_FILE"; then
        s3_status=MISCONFIGURED
        echo "$(ts) lane=s3 dest=s3 status=MISCONFIGURED reason=cannot-source-envfile" >>"$LOG"
        overall_rc=1
    elif [ -z "${RESTIC_S3_BUCKET:-}" ] || [ -z "${RESTIC_AWS_ACCESS_KEY_ID:-}" ] || [ -z "${RESTIC_AWS_SECRET_ACCESS_KEY:-}" ]; then
        s3_status=MISCONFIGURED
        echo "$(ts) lane=s3 dest=s3 status=MISCONFIGURED reason=missing-required-var" >>"$LOG"
        overall_rc=1
    else
        export AWS_ACCESS_KEY_ID="$RESTIC_AWS_ACCESS_KEY_ID"
        export AWS_SECRET_ACCESS_KEY="$RESTIC_AWS_SECRET_ACCESS_KEY"
        S3_REPO="s3:${S3_ENDPOINT}/${RESTIC_S3_BUCKET}/systema"

        if restic -r "$S3_REPO" backup --tag systema \
            /var/backups/systema/db \
            /var/www/html/storage/app \
            /var/www/html/.env \
            /etc/nginx \
            --exclude 'storage/app/Laravel/*' \
            --exclude '*.log' \
            --exclude '*/cache/*' \
            >>"$LOG" 2>&1; then
            s3_systema=OK
        else
            s3_systema=FAIL
            overall_rc=1
        fi
        echo "$(ts) lane=systema dest=s3 backup=${s3_systema}" >>"$LOG"

        if restic -r "$S3_REPO" backup --tag samudra \
            "$SAMUDRA_DB_DIR" \
            /opt/samudra/corpus \
            --exclude '*.log' \
            >>"$LOG" 2>&1; then
            s3_samudra=OK
        else
            s3_samudra=FAIL
            overall_rc=1
        fi
        echo "$(ts) lane=samudra dest=s3 backup=${s3_samudra}" >>"$LOG"

        if [ "$s3_systema" = OK ] && [ "$s3_samudra" = OK ]; then
            s3_status=OK
        else
            s3_status=FAIL
        fi
        unset AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY
    fi
else
    # DEFAULT applied (plan stop condition "credential does not exist yet"):
    # record, skip this leg, continue — an unprovisioned destination is not a
    # failing run. Once the env file appears the next hourly tick pushes for real,
    # and from then on a failing S3 leg DOES fail the whole run (criterion 1.4).
    echo "$(ts) lane=s3 dest=s3 status=SKIP reason=no-${S3_ENV_FILE}" >>"$LOG"
fi

echo "$(ts) run_complete overall_rc=${overall_rc} systema=${systema_status} samudra=${samudra_status} sftp=${sftp_agg} s3=${s3_status}" >>"$LOG"
if [ "$overall_rc" != 0 ]; then
    alert_fail run-summary "restic run FAILED (rc=1) — see tail"
fi
exit "$overall_rc"
