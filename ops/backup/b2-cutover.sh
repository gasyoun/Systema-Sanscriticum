#!/usr/bin/env bash
# H9084 — B2 Object Lock cutover for the estate restic lanes (systema + samudra).
# DRY-RUN by default; fail-closed: refuses on missing/placeholder creds, an old restic,
# an unreadable repo or a wrong retention mode. Secrets are never printed.
#
#   b2-cutover.sh check          validate env + restic + repo reachability; changes NOTHING (default)
#   b2-cutover.sh init           restic init on the B2 repos, ONLY where no config exists
#   b2-cutover.sh apply          merge the backrest plans into /root/.config/backrest/config.json, restart daemon
#   b2-cutover.sh restore-proof  restore ONE non-secret file from the newest systema snapshot, sha256 vs live
#   b2-cutover.sh quota-probe    one JSON-ish line b2_quota ...; exit 0 OK, 1 OVER, 2 SKIP/REFUSE
#
# Env template: ops/backup/restic-b2.env.example -> /root/.restic-b2.env (0600).
# The SERVER key is append-only (no deleteFiles): forget/prune/check are NOT run here —
# they run on the admin host with the admin key (backrest-config-b2-adminhost-template.json).
# Tested in H9084 pass 1: the REFUSE paths only (check without env -> exit 2; quota-probe
# without ceiling -> exit 2). init/apply/restore-proof execute for the first time at the
# MG act (B2 bucket + keys) — read their output before trusting the lane.
set -uo pipefail

ENV_FILE=${B2_ENV_FILE:-/root/.restic-b2.env}
MODE=${1:-check}
MIN_RESTIC=0.20.0
LANES="systema samudra"
PASS_FILE=${RESTIC_PASSWORD_FILE:-/root/.restic-pass}
BACKREST_CFG=/root/.config/backrest/config.json
TPL=${B2_BACKREST_TEMPLATE:-/root/h9084-stage/backrest-config-b2-vps92-template.json}

log() { printf '%s %s\n' "$(date -u +%FT%TZ)" "$*"; }
die() { log "REFUSE: $*"; exit 2; }

[ "$(id -u)" = 0 ] || die "run as root"
[ -r "$ENV_FILE" ] || die "no $ENV_FILE — fill it from ops/backup/restic-b2.env.example first (MG act: B2 bucket + keys)"
# shellcheck disable=SC1090
set -a; . "$ENV_FILE"; set +a

for v in RESTIC_B2_ENDPOINT RESTIC_B2_BUCKET AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; do
    eval "val=\${$v:-}"
    [ -n "$val" ] || die "$v is empty in $ENV_FILE"
    case "$val" in *__*|*'<'*|*'CHANGE'*|*'fill'*) die "$v is still a placeholder";; esac
done
case "$RESTIC_B2_ENDPOINT" in https://s3.*.backblazeb2.com|https://s3.backblazeb2.com) ;; *) die "RESTIC_B2_ENDPOINT is not a Backblaze B2 S3 endpoint";; esac

ver_at_least() {
    local have; have=$(restic version 2>/dev/null | awk '{print $2}')
    [ -n "$have" ] || die "restic is not runnable"
    [ "$(printf '%s\n%s\n' "$1" "$have" | sort -V | head -1)" = "$1" ] || die "restic $have is older than required $1"
}
repo_for() { printf 's3:%s/%s/%s' "$RESTIC_B2_ENDPOINT" "$RESTIC_B2_BUCKET" "$1"; }
rrestic()  { RESTIC_PASSWORD_FILE="$PASS_FILE" restic -r "$REPO" "$@"; }
redact()   { grep -viE 'key|secret|authorization' <<<"$1" | tail -1; }

case "$MODE" in
check)
    ver_at_least "$MIN_RESTIC"
    [ -r "$PASS_FILE" ] || die "no repo password file $PASS_FILE"
    for lane in $LANES; do
        REPO=$(repo_for "$lane")
        if out=$(rrestic cat config 2>&1); then
            log "repo $lane: PRESENT"
        elif grep -qiE 'does not exist|unable to open config|not found|NoSuchBucket' <<<"$out"; then
            log "repo $lane: ABSENT (next: b2-cutover.sh init)"
        else
            die "repo $lane unreadable: $(redact "$out")"
        fi
    done
    log "CHECK OK — nothing changed. Next: init | apply | restore-proof"
    ;;

init)
    ver_at_least "$MIN_RESTIC"
    [ -r "$PASS_FILE" ] || die "no repo password file $PASS_FILE"
    case "${RESTIC_B2_RETENTION_MODE:-}" in
        GOVERNANCE|COMPLIANCE) ;;
        *) die "RESTIC_B2_RETENTION_MODE must be GOVERNANCE (bring-up) or COMPLIANCE";;
    esac
    for lane in $LANES; do
        REPO=$(repo_for "$lane")
        if rrestic cat config >/dev/null 2>&1; then log "repo $lane already has a config — not touching"; continue; fi
        log "restic init $lane (bucket default retention: $RESTIC_B2_RETENTION_MODE)"
        out=$(rrestic init 2>&1) || die "init failed for $lane: $(redact "$out")"
        log "repo $lane initialised"
    done
    ;;

apply)
    ver_at_least "$MIN_RESTIC"
    [ -r "$TPL" ] || die "no backrest template at $TPL"
    for lane in $LANES; do
        REPO=$(repo_for "$lane")
        guid=$(rrestic cat config --json 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)["id"])' 2>/dev/null) \
            || die "repo $lane has no config — run: b2-cutover.sh init"
        eval "export B2T_GUID_$(printf '%s' "$lane" | tr '[:lower:]' '[:upper:]')=$guid"
    done
    export B2T_ENDPOINT="$RESTIC_B2_ENDPOINT" B2T_BUCKET="$RESTIC_B2_BUCKET" B2T_REGION="${RESTIC_B2_REGION:-}"
    [ -e "$BACKREST_CFG" ] && cp -a "$BACKREST_CFG" "$BACKREST_CFG.bak-h9084-$(date -u +%Y%m%dT%H%M%SZ)"
    B2T_TPL="$TPL" B2T_CFG="$BACKREST_CFG" python3 - <<'PY' || die "config merge failed — backrest config untouched"
import json, os
tpl = json.load(open(os.environ["B2T_TPL"]))
raw = json.dumps(tpl)
for k, v in os.environ.items():
    if k.startswith("B2T_"):
        raw = raw.replace("__%s__" % k[4:], v)
if "__" in raw:
    raise SystemExit("unresolved placeholder left in template")
new = json.loads(raw)
cfg_path = os.environ["B2T_CFG"]
if os.path.exists(cfg_path):
    cur = json.load(open(cfg_path))
else:
    cur = {"modno": 0, "version": 6, "instance": "vps-samskrte92", "auth": {"users": []}}
new_ids = {r["id"] for r in new["repos"]}
cur["repos"] = [r for r in cur.get("repos", []) if r["id"] not in new_ids and r["id"] != "systema-sftp"] + new["repos"]
cur["plans"] = [p for p in cur.get("plans", []) if p["repo"] not in new_ids and p["repo"] != "systema-sftp"] + new["plans"]
cur["modno"] = int(cur.get("modno", 0)) + 1
tmp = cfg_path + ".h9084.tmp"
with open(tmp, "w") as fh:
    json.dump(cur, fh, indent=1)
os.replace(tmp, cfg_path)
os.chmod(cfg_path, 0o600)
print("backrest config written: repos=%s plans=%s" % (sorted(new_ids), [p["id"] for p in new["plans"]]))
PY
    systemctl restart backrest.service || die "backrest did not restart — restore $BACKREST_CFG.bak-h9084-*"
    sleep 5
    [ "$(systemctl is-active backrest.service)" = active ] || die "backrest is not active after restart"
    log "APPLY OK — watch: journalctl -u backrest.service -f ; then: b2-cutover.sh restore-proof"
    ;;

restore-proof)
    ver_at_least "$MIN_RESTIC"
    target=${RESTORE_PROOF_FILE:-/etc/nginx/nginx.conf}
    [ -f "$target" ] || die "no such file on this host: $target"
    REPO=$(repo_for systema)
    snap=$(rrestic snapshots --latest 1 --json 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)[0]["id"])' 2>/dev/null) \
        || die "no snapshot readable in the systema repo"
    scratch=$(mktemp -d /tmp/b2-restore-proof.XXXXXX); trap 'rm -rf "$scratch"' EXIT
    rrestic restore "$snap" --target "$scratch" --include "$target" >/dev/null 2>&1 || die "restore of $target from $snap failed"
    a=$(sha256sum "$scratch$target" 2>/dev/null | cut -d' ' -f1); b=$(sha256sum "$target" | cut -d' ' -f1)
    [ -n "$a" ] || die "restored file missing"
    if [ "$a" = "$b" ]; then
        log "RESTORE-PROOF PASS file=$target sha256=$a snapshot=$snap"; exit 0
    fi
    die "sha256 mismatch (restored=$a live=$b) — the live file may have changed since the snapshot; retry on an untouched file"
    ;;

quota-probe)
    ver_at_least "$MIN_RESTIC"
    [ -r "$PASS_FILE" ] || die "no repo password file $PASS_FILE"
    if [ -z "${RESTIC_B2_SOFT_BYTES:-}" ]; then
        printf 'b2_quota status=SKIP reason=RESTIC_B2_SOFT_BYTES-unset\n'; exit 2
    fi
    total=0
    for lane in $LANES; do
        REPO=$(repo_for "$lane")
        bytes=$(rrestic stats --mode raw-data --json 2>/dev/null | python3 -c 'import json,sys; print(int(json.load(sys.stdin)["total_size"]))' 2>/dev/null) \
            || die "cannot read raw-data size of the $lane repo (no snapshot yet?)"
        total=$((total + bytes))
    done
    if [ "$total" -lt "$RESTIC_B2_SOFT_BYTES" ]; then st=OK; rc=0; else st=OVER; rc=1; fi
    printf 'b2_quota status=%s used_bytes=%s soft_bytes=%s repos=%s\n' "$st" "$total" "$RESTIC_B2_SOFT_BYTES" "$(printf '%s' "$LANES" | tr ' ' ',')"
    exit "$rc"
    ;;

*) die "unknown mode '$MODE' (check|init|apply|restore-proof|quota-probe)";;
esac
