#!/usr/bin/env bash
# Variant (a): systema + samudra backups write directly to Google Drive.
# SFTP staging on .91 removed 2026-11-22.
set -uo pipefail

LOG=/var/log/restic-backup.log
export RESTIC_PASSWORD_FILE=/root/.restic-pass
export RESTIC_REPOSITORY=rclone:osho:Backups/restic-servers
export HOME=/root

DUMP_SCRIPT=/usr/local/sbin/systema-db-dump.sh
SAMUDRA_DB_DIR=/opt/samudra/db
S3_ENV_FILE=/root/.restic-s3.env
S3_ENDPOINT=https://storage.yandexcloud.net
ts() { date -u +"%Y-%m-%dT%H:%M:%SZ"; }

# Single-flight guard (kept from SFTP era — prevents overlapping runs).
exec 9>/var/lock/systema-restic-run.lock
if ! flock -n 9; then
    echo "$(ts) run SKIPPED: another restic run holds the flock" >>"$LOG"
    exit 0
fi

ALERT_SCRIPT=/usr/local/sbin/systema-backup/backup_alert.py
alert_fail() {
    local lane="$1" subject="$2"
    if [ -x "$ALERT_SCRIPT" ]; then
        "$ALERT_SCRIPT" ERROR "run_fail:${lane}" \
            "[RUN FAIL] ${subject} on $(hostname) — lane ${lane}" \
            "$(tail -n 8 "$LOG" 2>/dev/null | cut -c1-400)"
    fi
}

overall_rc=0

# 1. DB dump
if "$DUMP_SCRIPT" >>"$LOG" 2>&1; then
    dump_status=OK
else
    dump_status=FAIL
    overall_rc=1
    alert_fail systema-dump "DB dump step failed (systema-db-dump.sh)"
fi

# 2. systema lane -> Google Drive
if restic --no-lock backup --tag systema \
    /var/backups/systema/db \
    /var/www/html/storage/app \
    /var/www/html/.env \
    /etc/nginx \
    --exclude 'storage/app/Laravel/*' \
    --exclude 'storage/app/backup-temp/*' \
    --exclude '*.log' \
    --exclude '*/cache/*' \
    >>"$LOG" 2>&1; then
    systema_status=OK
else
    systema_status=FAIL
    overall_rc=1
    alert_fail systema-gdrive "restic backup (systema->gdrive) failed"
fi
echo "$(ts) lane=systema dest=gdrive dump=${dump_status} backup=${systema_status}" >>"$LOG"

# 3. samudra lane -> Google Drive
if restic --no-lock backup --tag samudra \
    "$SAMUDRA_DB_DIR" \
    /opt/samudra/corpus \
    --exclude '*.log' \
    >>"$LOG" 2>&1; then
    samudra_status=OK
else
    samudra_status=FAIL
    overall_rc=1
    alert_fail samudra-gdrive "restic backup (samudra->gdrive) failed"
fi
echo "$(ts) lane=samudra dest=gdrive backup=${samudra_status}" >>"$LOG"

# 4. size-sanity assertion (no custom transport options needed for rclone)
SANITY_SCRIPT=/usr/local/sbin/systema-backup/size_sanity_check.py
if [ -x "$SANITY_SCRIPT" ]; then
    for TAG in systema samudra; do
        if python3 "$SANITY_SCRIPT" --repo "$RESTIC_REPOSITORY" \
            --password-file "$RESTIC_PASSWORD_FILE" --tag "$TAG" --quiet-pass; then
            echo "$(ts) lane=${TAG} dest=gdrive size_sanity=OK" >>"$LOG"
        else
            rc=$?
            echo "$(ts) lane=${TAG} dest=gdrive size_sanity=FAIL rc=${rc}" >>"$LOG"
            overall_rc=1
        fi
    done
else
    echo "$(ts) lane=size-sanity dest=gdrive status=SKIP reason=no-${SANITY_SCRIPT}" >>"$LOG"
fi

# 5. S3 leg (unchanged — only when provisioned)
s3_status=SKIP
if [ -r "$S3_ENV_FILE" ] && [ -s "$S3_ENV_FILE" ]; then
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
    --exclude 'storage/app/backup-temp/*' \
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
    echo "$(ts) lane=s3 dest=s3 status=SKIP reason=no-${S3_ENV_FILE}" >>"$LOG"
fi

echo "$(ts) run_complete overall_rc=${overall_rc} systema=${systema_status} samudra=${samudra_status} gdrive=${systema_status} s3=${s3_status}" >>"$LOG"
if [ "$overall_rc" != 0 ]; then
    alert_fail run-summary "restic run FAILED (rc=1) — see tail"
fi
exit "$overall_rc"
