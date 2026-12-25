#!/bin/bash
# test_systema_hermes_proxy_watch.sh — герметичный selftest само-лечения
# прокси-цепочки Hermes (.92, 25-12-2026).
#
# Запуск: bash scripts/server_guards/sbin/test_systema_hermes_proxy_watch.sh
# Где угодно, где есть bash. Сеть, systemctl, /var/lib/systema-guards и
# настоящий канал «Вестник» НЕ трогаются: curl, systemctl и uprava_alert —
# фейки в temp-каталоге, все пути — туда же.
#
# Что доказывается:
#   1. 8119 отвечает 302            → exit 0, GREEN в бриф, ни рестарта, ни страницы;
#   2. 8119 мёртв, рестарт лечит    → exit 2, ровно один рестарт пары
#                                     hermes-exit-socks hermes-relay, страница
#                                     «само-лечение», бриф HEALED;
#   3. рестарт не помог             → exit 2, страница «не помог», бриф FAIL;
#   4. второй такт в окне            → рестарта НЕТ (cooldown 900), страницы НЕТ (дедуп 3600);
#   5. cooldown истёк, дедуп нет    → рестарт снова, страница снова;
#   6. GREEN после окна снимает дедуп → следующий разрыв пейджит снова;
#   7. канал доставки отказал       → exit 1, строка в pending_pages.txt (fail-LOUD);
#   8. юнит без HOME                → страница всё равно доставлена (ZR55-класс);
#   9. нет curl                     → exit 1 (operational, ловит OnFailure).
set -uo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
SCRIPT="$HERE/systema-hermes-proxy-watch.sh"
[ -f "$SCRIPT" ] || { echo "нет $SCRIPT" >&2; exit 1; }

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
STATE="$TMP/state"
BRIEF="$TMP/brief"
ALERT_LOG="$TMP/alert.log"
RESTART_LOG="$TMP/restart.log"
CODE="$TMP/code"
mkdir -p "$STATE" "$BRIEF"
: > "$ALERT_LOG"
: > "$RESTART_LOG"

FAILED=0
pass() { printf '  ok       %s\n' "$*"; }
fail() { FAILED=$((FAILED+1)); printf '  FAIL     %s\n' "$*"; }
check() { # <label> <want> <got>
  if [ "$3" = "$2" ]; then pass "$1"; else fail "$1: ожидалось $2, получено $3"; fi
}

# Фейковый curl: печатает код из файла $FAKE_CODE_FILE (нет файла → 000).
cat > "$TMP/fake_curl" <<'EOF'
#!/bin/bash
cat "${FAKE_CODE_FILE:?}" 2>/dev/null || printf '000'
EOF
chmod +x "$TMP/fake_curl"

# Фейковый systemctl: пишет argv в лог; при наличии $FAKE_HEAL_FLAG «лечит» —
# пишет 302 в $FAKE_CODE_FILE. Код возврата — FAKE_RESTART_RC.
cat > "$TMP/fake_systemctl" <<'EOF'
#!/bin/bash
printf '%s\n' "$*" >> "${FAKE_RESTART_LOG:?}"
if [ -n "${FAKE_HEAL_FLAG:-}" ] && [ -f "$FAKE_HEAL_FLAG" ]; then
  printf '302' > "${FAKE_CODE_FILE:?}"
fi
exit "${FAKE_RESTART_RC:-0}"
EOF
chmod +x "$TMP/fake_systemctl"

# Фейковый канал: одна строка на вызов; код возврата — FAKE_ALERT_RC.
cat > "$TMP/fake_alert" <<'EOF'
#!/bin/bash
printf '%s\n' "$*" >> "${FAKE_ALERT_LOG:?}"
exit "${FAKE_ALERT_RC:-0}"
EOF
chmod +x "$TMP/fake_alert"

run_watch() { # <now_epoch>
  HPW_STATE_DIR="$STATE" BRIEF_DIR="$BRIEF" \
  HPW_ALERT_BIN="$TMP/fake_alert" HPW_CURL_BIN="$TMP/fake_curl" \
  HPW_RESTART_BIN="$TMP/fake_systemctl" HPW_SETTLE_SEC=0 HPW_NOW="$1" \
  HPW_LOG="$TMP/watch.log" LANE_LIB="$TMP/нет-такого-lane-lib.sh" \
  FAKE_CODE_FILE="$CODE" FAKE_ALERT_LOG="$ALERT_LOG" \
  FAKE_RESTART_LOG="$RESTART_LOG" FAKE_ALERT_RC="${FAKE_ALERT_RC:-0}" \
  FAKE_RESTART_RC="${FAKE_RESTART_RC:-0}" FAKE_HEAL_FLAG="${FAKE_HEAL_FLAG:-}" \
  bash "$SCRIPT" >/dev/null 2>&1
  echo $?
}

alerts() { wc -l < "$ALERT_LOG" | tr -d ' '; }
restarts() { wc -l < "$RESTART_LOG" | tr -d ' '; }
reset_state() { rm -f "$STATE/hermes_proxy_watch.last_page" "$STATE/hermes_proxy_watch.last_restart"; }

NOW=$(date -u +%s)

# 1. Здоровый прокси — GREEN, никаких действий.
printf '302' > "$CODE"
rc=$(run_watch "$NOW")
check "8119 жив → exit 0" 0 "$rc"
grep -q GREEN "$BRIEF/hermes_proxy_watch_latest.md" && pass "GREEN записан в бриф" || fail "GREEN не попал в бриф"
check "healthy: рестартов нет" 0 "$(restarts)"
check "healthy: страниц нет" 0 "$(alerts)"

# 2. 8119 мёртв, рестарт пары лечит — exit 2, один рестарт, страница «само-лечение».
printf '000' > "$CODE"
touch "$TMP/heal"
rc=$(FAKE_HEAL_FLAG="$TMP/heal" run_watch $((NOW + 10)))
check "мёртв + рестарт лечит → exit 2" 2 "$rc"
check "рестарт вызван ровно один раз" 1 "$(restarts)"
check "рестарт — пара hermes-exit-socks hermes-relay" "restart hermes-exit-socks hermes-relay" "$(tail -n 1 "$RESTART_LOG")"
check "страница отправлена ровно одна" 1 "$(alerts)"
grep -q "само-лечение" "$ALERT_LOG" && pass "текст страницы называет само-лечение" || fail "страница без слова «само-лечение»"
grep -q HEALED "$BRIEF/hermes_proxy_watch_latest.md" && pass "бриф: HEALED" || fail "бриф без HEALED"

# 3. Мёртв, рестарт НЕ помог — exit 2, страница «не помог».
reset_state
rm -f "$TMP/heal"
printf '000' > "$CODE"
rc=$(run_watch $((NOW + 20)))
check "мёртв + рестарт не помог → exit 2" 2 "$rc"
check "рестарт вызван ещё раз (всего 2)" 2 "$(restarts)"
check "страница «не помог» отправлена" 2 "$(alerts)"
grep -q "не помог" "$ALERT_LOG" && pass "текст страницы называет «не помог»" || fail "страница не говорит «не помог»"

# 4. Второй такт в окне — ни рестарта (cooldown 900), ни страницы (дедуп 3600).
rc=$(run_watch $((NOW + 80)))
check "в окне → exit 2" 2 "$rc"
check "cooldown: рестарта нет" 2 "$(restarts)"
check "дедуп: второй страницы нет" 2 "$(alerts)"
grep -q "задедуплена" "$BRIEF/hermes_proxy_watch_latest.md" && pass "дедуп отражён в брифе" || fail "дедуп не отражён в брифе"

# 5. Cooldown истёк, окно дедупа ещё нет → рестарт снова, страница всё ещё задедуплена.
rc=$(run_watch $((NOW + 1000)))
check "cooldown истёк → exit 2" 2 "$rc"
check "cooldown истёк: рестарт снова (всего 3)" 3 "$(restarts)"
check "дедуп 3600 ещё держит: страниц 2" 2 "$(alerts)"

# 6. Окно дедупа истекло → страница снова.
rc=$(run_watch $((NOW + 3700)))
check "окно истекло → exit 2" 2 "$rc"
check "окно истекло: рестарт 4" 4 "$(restarts)"
check "окно истекло: страница 3" 3 "$(alerts)"

# 7. GREEN после окна снимает дедуп: следующий разрыв пейджит снова.
printf '302' > "$CODE"
rc=$(run_watch $((NOW + 7400)))
check "GREEN → exit 0" 0 "$rc"
[ -f "$STATE/hermes_proxy_watch.last_page" ] && fail "GREEN после окна не снял файл дедупа" || pass "GREEN после окна снял файл дедупа"
printf '000' > "$CODE"
touch "$TMP/heal"
rc=$(FAKE_HEAL_FLAG="$TMP/heal" run_watch $((NOW + 7500)))
check "новый разрыв после GREEN → exit 2" 2 "$rc"
check "новый разрыв пейджит снова (страниц 4)" 4 "$(alerts)"

# 8. Канал доставки отказал — громко: exit 1 + pending_pages.txt.
reset_state
printf '000' > "$CODE"
rm -f "$TMP/heal"
rc=$(FAKE_ALERT_RC=1 run_watch $((NOW + 20000)))
check "отказ канала доставки → exit 1" 1 "$rc"
grep -q "ДОСТАВКА НЕ УДАЛАСЬ" "$BRIEF/hermes_proxy_watch_latest.md" && pass "отказ доставки отражён в брифе" || fail "отказ доставки не отражён в брифе"
grep -q "hermes proxy 8119" "$BRIEF/pending_pages.txt" 2>/dev/null && pass "строка в pending_pages.txt" || fail "pending_pages.txt без строки"

# 9. Юнит без HOME (systemd oneshot) — пейдж всё равно доставлен (ZR55-класс).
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
reset_state
printf '000' > "$CODE"
rc=$(HPW_STATE_DIR="$STATE" BRIEF_DIR="$BRIEF" \
  HPW_ALERT_BIN="$TMP/fake_alert_home_check" HPW_CURL_BIN="$TMP/fake_curl" \
  HPW_RESTART_BIN="$TMP/fake_systemctl" HPW_SETTLE_SEC=0 HPW_NOW=$((NOW + 30000)) \
  HPW_LOG="$TMP/watch.log" LANE_LIB="$TMP/нет-такого-lane-lib.sh" \
  FAKE_CODE_FILE="$CODE" FAKE_ALERT_LOG="$ALERT_LOG" \
  FAKE_RESTART_LOG="$RESTART_LOG" FAKE_HEAL_FLAG="" \
  env -u HOME bash "$SCRIPT" >/dev/null 2>&1; echo $?)
check "HOME-less юнит → exit 2 (страница ушла)" 2 "$rc"
grep -q '^HOME=' "$ALERT_LOG" && pass "пейдж получил HOME из fallback" || fail "пейдж остался без HOME"

# 10. Нет curl — операционная ошибка (exit 1), а не тихий GREEN.
rc=$(HPW_STATE_DIR="$STATE" BRIEF_DIR="$BRIEF" HPW_ALERT_BIN="$TMP/fake_alert" \
  HPW_CURL_BIN="$TMP/нет-такого-curl" HPW_RESTART_BIN="$TMP/fake_systemctl" \
  HPW_SETTLE_SEC=0 HPW_NOW=$((NOW + 40000)) HPW_LOG="$TMP/watch.log" \
  LANE_LIB="$TMP/нет-такого-lane-lib.sh" FAKE_CODE_FILE="$CODE" \
  FAKE_ALERT_LOG="$ALERT_LOG" FAKE_RESTART_LOG="$RESTART_LOG" \
  bash "$SCRIPT" >/dev/null 2>&1; echo $?)
check "нет curl → exit 1" 1 "$rc"
grep -q "WARN" "$BRIEF/hermes_proxy_watch_latest.md" && pass "operational-отказ назван в брифе" || fail "operational-отказ не назван"

printf '\n'
if [ "$FAILED" = 0 ]; then echo "SELFTEST PASS"; exit 0; fi
echo "SELFTEST FAIL ($FAILED)"; exit 1
