#!/bin/bash
# test_systema_yandex_backup_alert.sh — герметичный selftest OnFailure-пейджера
# бэкапа hermes → Yandex Disk (.92, ZZK, 25-12-2026).
#
# Запуск: bash scripts/server_guards/sbin/test_systema_yandex_backup_alert.sh
# Где угодно, где есть bash. Сеть, systemd, /var/lib/systema-guards и настоящий
# канал «Вестник» НЕ трогаются: uprava_alert — фейк в temp-каталоге, все пути
# туда же.
#
# Что доказывается:
#   1. первое падение бэкапа      → страница ушла, exit 0, state записан;
#   2. второе в окне 3600 c        → тишина (дедуп), exit 0, страниц 0;
#   3. окно истекло               → страница снова, exit 0;
#   4. доставка не ушла           → exit 1, строка в pending_pages.txt, state НЕ сдвинут;
#   5. повтор после отказа         → страницы нет? нет: страница СНОВА (state не сдвинут);
#   6. нет uprava_alert            → exit 1, строка в pending_pages.txt;
#   7. битый state (не число)      → не «дедуп навсегда»: страница уходит;
#   8. юнит без HOME               → uprava_alert всё равно получил HOME (ZR55-класс);
#   9. статические контракты       → drop-in зовёт наш юнит, юнит зовёт наш скрипт,
#                                     строки есть в manifest.psv.
set -uo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
SCRIPT="$HERE/systema-yandex-backup-alert.sh"
GUARDS_DIR=$(cd "$HERE/.." && pwd)
[ -f "$SCRIPT" ] || { echo "нет $SCRIPT" >&2; exit 1; }

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
STATE="$TMP/state"
ALERT_LOG="$TMP/alert.log"
PENDING="$TMP/pending_pages.txt"
LOG="$TMP/alert_log.txt"
mkdir -p "$STATE"
: > "$ALERT_LOG"

FAILED=0
pass() { printf '  ok       %s\n' "$*"; }
fail() { FAILED=$((FAILED+1)); printf '  FAIL     %s\n' "$*"; }
check() { # <label> <want> <got>
  if [ "$3" = "$2" ]; then pass "$1"; else fail "$1: ожидалось $2, получено $3"; fi
}

# Фейковый канал: одна строка на вызов; код возврата — FAKE_ALERT_RC.
cat > "$TMP/fake_alert" <<'EOF'
#!/bin/bash
printf '%s\n' "$*" >> "${FAKE_ALERT_LOG:?}"
exit "${FAKE_ALERT_RC:-0}"
EOF
chmod +x "$TMP/fake_alert"

# Фейк, который валится, если HOME не задан (systemd oneshot HOME не несёт).
cat > "$TMP/fake_alert_home_check" <<'EOF'
#!/bin/bash
if [ -z "${HOME:-}" ]; then
  printf 'HOME-UNSET\n' >> "${FAKE_ALERT_LOG:?}"
  exit 1
fi
printf 'HOME=%s\n' "$HOME" >> "${FAKE_ALERT_LOG:?}"
exit 0
EOF
chmod +x "$TMP/fake_alert_home_check"

NOW=1800000000
reset_state() {
  rm -f "$STATE/yandex_backup_alert.last"
  : > "$ALERT_LOG"
  : > "$PENDING"
  : > "$LOG"
  : > "$TMP/pages"
}
pages() { wc -l < "$ALERT_LOG" | tr -d ' '; }

run_alert() { # <now> [alert-bin]
  local bin="${2:-$TMP/fake_alert}"
  YBA_STATE_DIR="$STATE" YBA_ALERT_BIN="$bin" YBA_PENDING="$PENDING" \
  YBA_LOG="$LOG" YBA_NOW="$1" FAKE_ALERT_LOG="$ALERT_LOG" \
  FAKE_ALERT_RC="${FAKE_ALERT_RC:-0}" \
    bash "$SCRIPT" >/dev/null 2>&1
  echo $?
}

# 1. Первое падение → страница ушла, exit 0, state записан.
reset_state
rc=$(run_alert "$NOW")
check "первое падение → exit 0" 0 "$rc"
check "первое падение → 1 страница" 1 "$(pages)"
grep -q "hermes-temporal-yandex-backup.service" "$ALERT_LOG" && pass "в тексте назван упавший юнит" || fail "текст страницы без имени юнита"
[ "$(cat "$STATE/yandex_backup_alert.last" 2>/dev/null)" = "$NOW" ] && pass "state записан NOW" || fail "state не записан"

# 2. Второе в окне 3600 → тишина, exit 0.
rc=$(run_alert $((NOW + 600)))
check "второе в окне → exit 0" 0 "$rc"
check "второе в окне → страниц по-прежнему 1" 1 "$(pages)"
grep -q "DEDUP" "$LOG" && pass "дедуп назван в логе" || fail "дедупа нет в логе"

# 3. Окно истекло → страница снова.
rc=$(run_alert $((NOW + 3600)))
check "окно истекло → exit 0" 0 "$rc"
check "окно истекло → 2 страницы" 2 "$(pages)"

# 4. Доставка не ушла → exit 1, строка в pending_pages.txt, state не сдвинут.
reset_state
FAKE_ALERT_RC=1
rc=$(run_alert "$NOW")
FAKE_ALERT_RC=0
check "отказ доставки → exit 1" 1 "$rc"
grep -q "PAGE send failed: systemd: hermes-temporal-yandex-backup.service" "$PENDING" && pass "строка в pending_pages.txt" || fail "pending_pages.txt без строки"
[ -f "$STATE/yandex_backup_alert.last" ] && fail "state сдвинулся при отказе доставки" || pass "state не сдвинут при отказе"

# 5. Повтор сразу после отказа → страница СНОВА (state не сдвинут = нет ложного дедупа).
rc=$(run_alert $((NOW + 10)))
check "повтор после отказа → exit 0" 0 "$rc"
check "повтор после отказа → 2 вызова канала" 2 "$(pages)"

# 6. Нет uprava_alert → exit 1, строка в pending_pages.txt.
reset_state
rc=$(run_alert "$NOW" "$TMP/нет-такого-uprava_alert")
check "нет uprava_alert → exit 1" 1 "$rc"
grep -q "PAGE send failed" "$PENDING" && pass "нет канала → строка в pending_pages.txt" || fail "нет канала → pending_pages.txt пуст"

# 7. Битый state → не «дедуп навсегда»: страница уходит.
reset_state
printf 'not-a-number\n' > "$STATE/yandex_backup_alert.last"
rc=$(run_alert "$NOW")
check "битый state → exit 0" 0 "$rc"
check "битый state → 1 страница" 1 "$(pages)"

# 8. Юнит без HOME (systemd oneshot) — uprava_alert всё равно получил HOME.
reset_state
rc=$(YBA_STATE_DIR="$STATE" YBA_ALERT_BIN="$TMP/fake_alert_home_check" \
  YBA_PENDING="$PENDING" YBA_LOG="$LOG" YBA_NOW="$NOW" \
  FAKE_ALERT_LOG="$ALERT_LOG" env -u HOME bash "$SCRIPT" >/dev/null 2>&1; echo $?)
check "HOME-less юнит → exit 0" 0 "$rc"
grep -q '^HOME=' "$ALERT_LOG" && pass "канал получил HOME из fallback" || fail "канал остался без HOME"

# 9. Статические контракты.
DROPIN="$GUARDS_DIR/systemd/hermes-temporal-yandex-backup.service.d/onfailure.conf"
UNIT="$GUARDS_DIR/systemd/systema-yandex-backup-alert.service"
[ -f "$DROPIN" ] && pass "drop-in в репо" || fail "нет drop-in $DROPIN"
grep -q '^OnFailure=systema-yandex-backup-alert.service' "$DROPIN" 2>/dev/null && pass "drop-in зовёт наш юнит" || fail "drop-in не зовёт systema-yandex-backup-alert.service"
[ -f "$UNIT" ] && pass "юнит в репо" || fail "нет юнита $UNIT"
grep -q '^ExecStart=/usr/local/sbin/systema-yandex-backup-alert.sh' "$UNIT" 2>/dev/null && pass "юнит зовёт наш скрипт" || fail "ExecStart не на наш скрипт"
grep -q '^Environment=HOME=/root' "$UNIT" 2>/dev/null && pass "юнит несёт HOME=/root" || fail "в юните нет HOME"
MP="$GUARDS_DIR/manifest.psv"
grep -q '^sbin/systema-yandex-backup-alert.sh|/usr/local/sbin/systema-yandex-backup-alert.sh|755|' "$MP" && pass "manifest: скрипт" || fail "manifest без скрипта"
grep -q '^systemd/systema-yandex-backup-alert.service|/etc/systemd/system/systema-yandex-backup-alert.service|644|' "$MP" && pass "manifest: юнит" || fail "manifest без юнита"
grep -q '^systemd/hermes-temporal-yandex-backup.service.d/onfailure.conf|/etc/systemd/system/hermes-temporal-yandex-backup.service.d/onfailure.conf|644|' "$MP" && pass "manifest: drop-in" || fail "manifest без drop-in"
bash -n "$SCRIPT" && pass "bash -n скрипта" || fail "bash -n скрипта"

printf '\n'
if [ "$FAILED" = 0 ]; then echo "SELFTEST PASS"; exit 0; fi
echo "SELFTEST FAIL ($FAILED)"; exit 1
