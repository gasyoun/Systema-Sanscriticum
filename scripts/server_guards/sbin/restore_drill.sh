#!/bin/bash
# restore_drill.sh — MONTHLY restore drill (root, 1st of month 03:14 UTC; the cron line is
# managed in scripts/server_guards/cron/root.crontab). MG ruling 05-09-2026: "Verifier +
# monthly restore drill" — the strongest backup guarantee is an actual restore.
#
# H6307 (10-10-2026) — password-file contract repair. The live backup lane authenticates with
# RESTIC_PASSWORD_FILE, but this drill only understood the legacy literal RESTIC_PASSWORD and
# printed SKIPPED-NO-ACCESS on every monthly run (live: 2026-10-01 03:14Z report, drill_latest.md;
# census H6286 09-10-2026, channel 5 = AMBER). Credentials are now resolved in this order:
#   1. RESTIC_PASSWORD_FILE (env / creds env-file / backup run-script) — the working contract.
#      The file must exist, be readable and non-empty; group/other-readable perms => loud WARN.
#   2. RESTIC_PASSWORD (legacy literal) — still honoured for backward compatibility.
# Secret values are never echoed, logged or passed in argv: restic reads them from env/file.
#
# H9152 (27-12-2026) — recovery rehearsal. The drill now measures the restore phase
# (restore_seconds in the report) and cross-checks the restored bytes against the
# repository itself. After an exit-0 restore it lists the snapshot's files
# (restic ls <snap> <mask-dir> --recursive — restic >= 0.19 has no ls --include flag)
# filtered by the SAME mask the restore used, and requires every expected path to
# exist on disk with the expected count. Every restored .gz is additionally compared,
# byte-for-byte, against `restic dump <snap> <path>` read back from the repository:
# a missing gzip, a corrupt gzip, a restic error, or a byte substitution behind an
# exit 0 all FAIL the drill. All comparison state lives only in the scratch dir and
# dies with it (trap-guaranteed cleanup).
#
# v2 scope (files + manifest + digests, no DB load): restore the newest systema
# snapshot's include-mask files into a scratch dir, compare manifest, file count and
# per-file digests against the repository, verify intact gzip streams.
# A full scratch-DB restore (06-08-2026 precedent) is the v3 step — NOT this change.
# Report-only: never touches live data. The scratch dir is its own mktemp and is removed by a
# trap on EVERY exit path; sibling restic_drill.* dirs of other runs are never touched.
#
# Portable knobs (defaults are the prod paths; test_restore_drill.sh drives them):
#   RESTIC_DRILL_PYTHON   Python 3.11+ for Restic JSON timestamps (default python3)
#   RESTIC_DRILL_ENV       creds env file       (default /root/.restic-systema.env)
#   RESTIC_RUN_SCRIPT      backup lane script   (default /usr/local/sbin/systema-restic-run.sh)
#   RESTIC_DRILL_LANE_LIB  hermes lane library  (default /home/hermes/bin/lane_lib.sh)
#   RESTIC_DRILL_TMP_BASE  scratch parent dir   (default /var/tmp)
#   RESTIC_DRILL_INCLUDE   restic --include mask (default /var/backups/*.gz)
set -u

LANE_LIB="${RESTIC_DRILL_LANE_LIB:-/home/hermes/bin/lane_lib.sh}"
DRILL_ENV="${RESTIC_DRILL_ENV:-/root/.restic-systema.env}"
RUN="${RESTIC_RUN_SCRIPT:-/usr/local/sbin/systema-restic-run.sh}"
TMP_BASE="${RESTIC_DRILL_TMP_BASE:-/var/tmp}"
INCLUDE="${RESTIC_DRILL_INCLUDE:-/var/backups/*.gz}"

# ── lane library: the real one on the box, minimal loud fallbacks elsewhere ────
# (missing lane_lib must degrade to a report file, never kill the drill).
if [ -r "$LANE_LIB" ]; then
  . "$LANE_LIB"
else
  BRIEF_DIR="${BRIEF_DIR:-/var/tmp/systema-drill-brief}"
  mkdir -p "$BRIEF_DIR" 2>/dev/null || true
  page_or_queue() { echo "PAGE $1: $2" >> "$BRIEF_DIR/pages.fallback.log"; }
  hb_mark() { :; }
fi
OUT="$BRIEF_DIR/drill_latest.md"
result=1
SECONDS=0
SCRATCH="$(mktemp -d "$TMP_BASE/restic_drill.XXXXXX")" || {
  page_or_queue "P1" "Restore drill: cannot create scratch directory"
  hb_mark "restore_drill" 1
  exit 1
}
cleanup() { rm -rf "$SCRATCH"; }
trap cleanup EXIT
trap 'exit 1' INT TERM

# ionice is Linux-only; degrade silently on hosts without it.
NICE=(nice -n 19)
command -v ionice >/dev/null 2>&1 && NICE+=(ionice -c3)

PF_ERR=""   # why a configured RESTIC_PASSWORD_FILE is unusable (missing|unreadable|empty)
PW_WARN=""  # loose perms finding, reported but not fatal (drill is read-only)

# Validate the password-file contract. Sets PW_PATH on success, PF_ERR on failure.
resolve_password_file() {
  PW_PATH=""
  [ -n "${RESTIC_PASSWORD_FILE:-}" ] || return 1
  if [ ! -f "$RESTIC_PASSWORD_FILE" ]; then PF_ERR="missing"; return 1; fi
  if [ ! -r "$RESTIC_PASSWORD_FILE" ]; then PF_ERR="unreadable"; return 1; fi
  if [ ! -s "$RESTIC_PASSWORD_FILE" ]; then PF_ERR="empty"; return 1; fi
  local perms grp oth
  perms="$(ls -ld "$RESTIC_PASSWORD_FILE" 2>/dev/null | cut -c1-10)"
  grp="${perms:5:1}"; oth="${perms:8:1}"
  if [ "$grp" = "r" ] || [ "$oth" = "r" ]; then
    PW_WARN="WARN — RESTIC_PASSWORD_FILE доступен группе/прочим (mode ${perms}); ужать до 0600"
  fi
  PW_PATH="$RESTIC_PASSWORD_FILE"
  return 0
}

# Directory prefix of an include mask, up to the first glob metacharacter.
#   /var/backups/*.gz        -> /var/backups
#   **/var/backups/*.gz      -> /            (whole-tree listing; filtered later)
#   /var/backups/dump.sql.gz -> /var/backups (literal mask, no glob metachars)
# Used for `restic ls <snap> <dir> --recursive`: restic >= 0.19 removed ls --include,
# so the mask itself is applied afterwards by case-glob filtering.
mask_dir() {
  local m="$1" i=0
  while [ "$i" -lt "${#m}" ]; do
    case "${m:i:1}" in '*'|'?'|'[') break ;; esac
    i=$((i + 1))
  done
  m="${m:0:i}"
  case "$m" in */*) m="${m%/*}" ;; *) m="/" ;; esac
  [ -z "$m" ] && m="/"
  printf '%s\n' "$m"
}

# ── source creds exactly the way the real backup lane does — never re-type secrets ──
if [ -r "$DRILL_ENV" ]; then set -a; . "$DRILL_ENV"; set +a; fi
REPO="${RESTIC_REPOSITORY:-}"
if [ -z "$REPO" ] && [ -f "$RUN" ]; then
  REPO="$(grep -oE 'RESTIC_REPOSITORY=[^ ]+' "$RUN" | head -1 | cut -d= -f2- | tr -d '"')"
fi
# FILE contract from the run-script as a fallback (path value — parsed, never eval'd).
if [ -z "${RESTIC_PASSWORD_FILE:-}" ] && [ -f "$RUN" ]; then
  RESTIC_PASSWORD_FILE="$(grep -oE 'RESTIC_PASSWORD_FILE=[^ ]+' "$RUN" | head -1 | cut -d= -f2- | tr -d '"')"
fi
resolve_password_file || true
if [ -n "$PW_PATH" ]; then
  export RESTIC_PASSWORD_FILE
  unset RESTIC_PASSWORD
fi

# Only read a literal assignment. Never execute fragments of the backup script.
if [ -z "$PF_ERR" ] && [ -z "$PW_PATH" ] && [ -z "${RESTIC_PASSWORD:-}" ] && [ -f "$RUN" ]; then
  literal=$(sed -nE 's/^[[:space:]]*export[[:space:]]+RESTIC_PASSWORD=([^[:space:]]+)[[:space:]]*$/\1/p' "$RUN" | head -1)
  case "$literal" in
    \"*\") literal=${literal:1:-1} ;;
    \'*\') literal=${literal:1:-1} ;;
  esac
  export RESTIC_PASSWORD="$literal"
  unset literal
fi

{
  echo "Восстановительный прогон — $(date -u '+%F %T')Z"
  if [ -n "$PF_ERR" ]; then
    # A configured-but-broken password file means the backup lane itself is likely dead.
    echo "FAIL — RESTIC_PASSWORD_FILE задан (${PF_ERR}), пароль недоступен — гарантия восстановления мертва; сверить руками"
    page_or_queue "P1" "Restore drill: RESTIC_PASSWORD_FILE broken (${PF_ERR}) — бэкапы могут быть ненастоящими"
  elif [ -z "$REPO" ] || { [ -z "$PW_PATH" ] && [ -z "${RESTIC_PASSWORD:-}" ]; }; then
    page_or_queue "P1" "Restore drill: no repository or credentials"
    echo "SKIPPED-NO-ACCESS — не нашёл REPO/PASSWORD в ${DRILL_ENV} или ${RUN}; сверить руками"
  else
    [ -n "$PW_WARN" ] && echo "$PW_WARN"
    [ -n "$PW_PATH" ] && echo "GREEN — пароль взят из RESTIC_PASSWORD_FILE (значение не печатается)"
    snap=""
    if snapshots=$(nice -n 19 restic -r "$REPO" snapshots --latest 1 --json 2>/dev/null); then
      # --latest 1 may still return one record per group. Compare UTC
      # instants, not JSON order, and restore the exact full snapshot ID.
      if selected=$("${RESTIC_DRILL_PYTHON:-python3}" -c '
import datetime as dt, json, re, sys
def stamp(row):
    t = dt.datetime.fromisoformat(row["time"].replace("Z", "+00:00"))
    if t.utcoffset() is None or not re.fullmatch("[0-9a-f]{64}", row["id"]):
        raise ValueError()
    return t
rows = json.load(sys.stdin)
latest = max(rows, key=stamp)
age = (dt.datetime.now(dt.timezone.utc) - stamp(latest)).total_seconds()
if age < 0:
    sys.exit(1)
print(latest["id"], int(age))
' <<< "$snapshots" 2>/dev/null); then
        read -r snap age <<< "$selected"
        echo "snapshot_age_seconds=$age"
      fi
    fi
    if [ -n "$snap" ]; then
      echo "GREEN — свежайший снапшот ${snap} отвечает; восстанавливаю файлы в scratch"
      # H9152: the restore phase is timed separately from the whole drill — a real
      # (натурное) wall-clock measurement, reported as restore_seconds.
      t0=$(date +%s)
      # restore: scratch-only target, --verify on, mask from INCLUDE. Exit status is taken
      # from restic itself. Keep remote paths and credentials out of the report.
      if "${NICE[@]}" restic -r "$REPO" restore "$snap" --target "$SCRATCH" --include "$INCLUDE" --verify >/dev/null 2>&1; then
        restore_seconds=$(( $(date +%s) - t0 ))
        echo "restore_seconds=$restore_seconds"
        # H9152 manifest comparison: the snapshot's own listing, filtered by the same
        # mask the restore used. Line-based parse — identical to restic ls's own output
        # format (paths with embedded newlines cannot round-trip through restic ls).
        expected=0
        missing=0
        MANIFEST="$SCRATCH/.manifest"
        if ! "${NICE[@]}" restic -r "$REPO" ls "$snap" "$(mask_dir "$INCLUDE")" --recursive > "$MANIFEST" 2>/dev/null; then
          echo "FAIL — restic ls не вернул манифест снапшота; сверить руками"
          page_or_queue "P1" "Restore drill: restic ls manifest failed on snapshot $snap"
        else
          while IFS= read -r mpath; do
            case "$mpath" in "snapshot "*) continue ;; esac   # ls header line
            # shellcheck disable=SC2254  # unquoted $INCLUDE: glob-matching against the SAME mask restore used IS the intent
            case "$mpath" in
              $INCLUDE) ;;
              *) continue ;;
            esac
            expected=$((expected + 1))
            if [ ! -f "$SCRATCH$mpath" ]; then
              missing=$((missing + 1))
              echo "FAIL — пропал файл из снапшота: $(basename "$mpath") (restore отдал код 0, файла на диске нет)"
            fi
          done < "$MANIFEST"
          if [ "$missing" -gt 0 ]; then
            page_or_queue "P1" "Restore drill: $missing snapshot file(s) missing on disk after exit-0 restore (snapshot $snap)"
          elif [ "$expected" -eq 0 ]; then
            echo "FAIL — нет gzip-файлов по include-маске"
            page_or_queue "P1" "Restore drill: no gzip files in snapshot $snap"
          elif find "$SCRATCH" -type f -name '*.gz' -print0 > "$SCRATCH/.samples" && [ -s "$SCRATCH/.samples" ]; then
            n=0
            while IFS= read -r -d '' sample; do
              # Read the complete stream once, including its CRC. A valid
              # gzip container can still contain zero bytes of backup data.
              if ! bytes=$(set -o pipefail; gzip -dc -- "$sample" 2>/dev/null | wc -c) || [ "$bytes" -eq 0 ]; then
                echo "FAIL — пустой или повреждённый gzip: $(basename "$sample")"
                page_or_queue "P1" "Restore drill: empty or corrupt gzip in snapshot $snap"
                n=0
                break
              fi
              # H9152 anti-substitution: an exit 0 from restore proves nothing about
              # the bytes on disk — compare against the repository's own copy.
              abs_path="${sample#"$SCRATCH"}"
              disk_sha=$(sha256sum -- "$sample" 2>/dev/null | cut -d' ' -f1)
              if ! repo_sha=$(set -o pipefail; "${NICE[@]}" restic -r "$REPO" dump "$snap" "$abs_path" 2>/dev/null | sha256sum | cut -d' ' -f1); then
                echo "FAIL — restic dump не прочитал файл из снапшота: $(basename "$sample")"
                page_or_queue "P1" "Restore drill: restic dump failed on snapshot $snap"
                n=0
                break
              fi
              if [ "$disk_sha" != "$repo_sha" ]; then
                echo "FAIL — подмена байтов: $(basename "$sample") disk_sha256=$disk_sha repo_sha256=$repo_sha (restore отдал код 0)"
                page_or_queue "P1" "Restore drill: restored bytes differ from repository (exit-0 substitution, snapshot $snap)"
                n=0
                break
              fi
              n=$((n + 1))
              echo "GREEN — целостность сэмпла OK: $(basename "$sample") sha256=$disk_sha repo_sha256=$repo_sha digest=match"
            done < "$SCRATCH/.samples"
            if [ "$n" -gt 0 ]; then
              restored_gzip=$(tr -cd '\0' < "$SCRATCH/.samples" | wc -c | tr -d ' ')
              if [ "$restored_gzip" -ne "$expected" ]; then
                echo "FAIL — расхождение числа файлов: манифест $expected, на диске $restored_gzip"
                page_or_queue "P1" "Restore drill: file count mismatch manifest=$expected disk=$restored_gzip (snapshot $snap)"
              else
                echo "GREEN — файлов восстановлено: $n (маска $INCLUDE)"
                echo "manifest_paths=$expected restored_gzip=$restored_gzip"
                result=0
              fi
            fi
          else
            echo "FAIL — нет gzip-файлов по include-маске"
            page_or_queue "P1" "Restore drill: no gzip files in snapshot $snap"
          fi
        fi
      else
        echo "FAIL — restic restore завершился ошибкой (снапшот ${snap}); сверить руками"
        page_or_queue "P1" "Restore drill: restore failed on snapshot ${snap} — восстановимость под вопросом"
      fi
    else
      echo "FAIL — restic не ответил списком снапшотов (репо/сеть/пароль?)"
      page_or_queue "P1" "Restore drill: restic не ответил — бэкапы могут быть ненастоящими"
    fi
  fi
  echo "drill_seconds=$SECONDS result=$result"
} > "$OUT" || result=1

chown hermes:hermes "$OUT" 2>/dev/null || true
hb_mark "restore_drill" "$result"
# SCRATCH removal is trap-guaranteed (success, failure, signal) and confined to this run.
exit "$result"
