#!/usr/bin/env bash
# test_socks_liveness_selfrepair.sh — саморемонт-дисциплина socks-liveness (15-12-2026).
#
# Прогоняет НАСТОЯЩИЙ socks-liveness-check.sh в песочнице: фейковые curl/ssh
# через PATH, systemctl-стаб по шву SOCKS_LIVENESS_SYSTEMCTL, LOG/STATE в
# temp-каталоге по швам SOCKS_LIVENESS_LOG/_STATE. Ни одного выхода в сеть,
# ни одного касания systemctl/ssh/.91.
#
# Проверяет (каждый кейс — и позитив, и негатив):
#   1. здоровый канал + обязательная цель → OK, рестарта НЕТ;
#   2. класс инцидентов 14-12/15-12: канал жив, обязательная цель
#      (api.telegram.org-класс) мертва, обе пробы → ровно ОДИН restart
#      socks-nl.service + строка SELF-REPAIR в логе, после излечения —
#      HEALED + бриф «auto-restarted»;
#   3. негативный контроль NO_HEAL=1 → рестарта НЕТ, бриф «CHANNEL DEAD»;
#   4. рестарт не вылечил → бриф «CHANNEL DEAD» (page-логика не тронута);
#   5. класс различим в логе: обязательная цель vs мёртвый канал.
set -uo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
SCRIPT="$HERE/socks-liveness-check.sh"

FAIL=0
expect() { # <label> <expected-substring> <actual>
  local label="$1" want="$2" got="$3"
  if [[ "$got" == *"$want"* ]]; then
    printf 'ok   %s\n' "$label"
  else
    printf 'FAIL %s\n  want: %s\n  got:  %s\n' "$label" "$want" "$got"
    FAIL=1
  fi
}
expect_absent() { # <label> <forbidden-substring> <actual>
  local label="$1" forbid="$2" got="$3"
  if [[ "$got" != *"$forbid"* ]]; then
    printf 'ok   %s\n' "$label"
  else
    printf 'FAIL %s (нашло запрещённое: %s)\n' "$label" "$forbid"
    FAIL=1
  fi
}

SANDBOX=$(mktemp -d)
trap 'rm -rf "$SANDBOX"' EXIT

# ── фейковый curl: последний аргумент — URL; код цели читается из
# $FAKE_CURL_STATE (строки channel=NNN / required=NNN; нет строки = 000) ────
cat > "$SANDBOX/curl" <<'EOF'
#!/bin/bash
url="$*"
key=channel
case "$url" in *required-tg.example*) key=required ;; esac
code=$(grep -E "^${key}=" "$FAKE_CURL_STATE" 2>/dev/null | tail -1 | cut -d= -f2)
[ -n "$code" ] || code=000
printf '%s' "$code"
EOF

# ── фейковый ssh: alarm-канал, stdin → файл, всегда 0 ───────────────────────
cat > "$SANDBOX/ssh" <<'EOF'
#!/bin/bash
if [ -n "${FAKE_SSH_OUT:-}" ]; then cat >> "$FAKE_SSH_OUT"; fi
exit 0
EOF

# ── systemctl-стаб: пишет вызовы в $SYSTEMCTL_LOG; если задан
# $SYSTEMCTL_HEAL_FILE — «излечивает» обязательную цель после рестарта ──────
cat > "$SANDBOX/systemctl-stub" <<'EOF'
#!/bin/bash
printf '%s\n' "$*" >> "$SYSTEMCTL_LOG"
if [ -n "${SYSTEMCTL_HEAL_FILE:-}" ] && [ -f "$SYSTEMCTL_HEAL_FILE" ]; then
  sed -i 's/^required=000$/required=200/' "$SYSTEMCTL_HEAL_FILE"
fi
exit 0
EOF
chmod +x "$SANDBOX/curl" "$SANDBOX/ssh" "$SANDBOX/systemctl-stub"

run_case() { # <name> <curl-state> [extra env assignments...]
  local name="$1" state="$2"; shift 2
  : > "$SANDBOX/$name.systemctl.log"
  printf '%s\n' "$state" > "$SANDBOX/$name.curl.state"
  env -i \
    PATH="$SANDBOX:/usr/bin:/bin" \
    HOME="$SANDBOX" \
    FAKE_CURL_STATE="$SANDBOX/$name.curl.state" \
    FAKE_SSH_OUT="$SANDBOX/$name.alarm.txt" \
    SYSTEMCTL_LOG="$SANDBOX/$name.systemctl.log" \
    SYSTEMCTL_HEAL_FILE="$SANDBOX/$name.curl.state" \
    SOCKS_LIVENESS_LOG="$SANDBOX/$name.liveness.log" \
    SOCKS_LIVENESS_STATE="$SANDBOX/$name.state" \
    SOCKS_LIVENESS_SYSTEMCTL="$SANDBOX/systemctl-stub" \
    SOCKS_LIVENESS_TARGETS="https://channel-a.example https://channel-b.example" \
    SOCKS_LIVENESS_REQUIRED_TARGET="https://required-tg.example" \
    SOCKS_LIVENESS_NO_PUSH=1 \
    "$@" \
    bash "$SCRIPT" >/dev/null 2>&1
  echo $? > "$SANDBOX/$name.rc"
}

# ── 1. Здоровый канал + обязательная цель: OK, рестарта нет ─────────────────
run_case healthy "channel=200
required=200"
expect "healthy: exit 0" "0" "$(cat "$SANDBOX/healthy.rc")"
expect "healthy: лог OK" "OK socks=127.0.0.1:1080 code=200" "$(cat "$SANDBOX/healthy.liveness.log")"
expect_absent "healthy: рестарта нет" "restart" "$(cat "$SANDBOX/healthy.systemctl.log")"
expect_absent "healthy: alarm нет" "CHANNEL DEAD" "$(cat "$SANDBOX/healthy.alarm.txt" 2>/dev/null || echo '')"

# ── 2. Класс 14-12/15-12: канал жив, обязательная цель мертва →
#    саморемонт: 1 restart + SELF-REPAIR строка + HEALED + бриф ─────────────
run_case wedged "channel=200
required=000"
expect "wedged: exit 0 (излечен)" "0" "$(cat "$SANDBOX/wedged.rc")"
expect "wedged: FAIL строка" "FAIL socks=127.0.0.1:1080 (both targets 000 after 2 rounds)" "$(cat "$SANDBOX/wedged.liveness.log")"
expect "wedged: класс в логе" "FAIL required-target=https://required-tg.example 000 while channel targets alive" "$(cat "$SANDBOX/wedged.liveness.log")"
expect "wedged: SELF-REPAIR строка" "SELF-REPAIR restarting socks-nl.service" "$(cat "$SANDBOX/wedged.liveness.log")"
expect "wedged: ровно один restart socks-nl.service" "restart socks-nl.service" "$(cat "$SANDBOX/wedged.systemctl.log")"
expect "wedged: один рестарт, не два" "1" "$(grep -c 'restart socks-nl.service' "$SANDBOX/wedged.systemctl.log")"
expect "wedged: HEALED" "HEALED by one restart code=200" "$(cat "$SANDBOX/wedged.liveness.log")"
expect "wedged: бриф auto-restarted" "auto-restarted" "$(cat "$SANDBOX/wedged.alarm.txt")"

# ── 3. Негативный контроль NO_HEAL=1: рестарта нет, крик CHANNEL DEAD ───────
run_case noheal "channel=200
required=000" SOCKS_LIVENESS_NO_HEAL=1
expect "noheal: exit 1" "1" "$(cat "$SANDBOX/noheal.rc")"
expect_absent "noheal: рестарта нет" "restart" "$(cat "$SANDBOX/noheal.systemctl.log")"
expect "noheal: HEAL SKIPPED" "HEAL SKIPPED (negative control)" "$(cat "$SANDBOX/noheal.liveness.log")"
expect "noheal: бриф CHANNEL DEAD" "CHANNEL DEAD" "$(cat "$SANDBOX/noheal.alarm.txt")"

# ── 4. Рестарт не вылечил (обе пробы по-прежнему мертвы):
#    page-логика CHANNEL DEAD не тронута ────────────────────────────────────
run_case unhealed "channel=000
required=000" SYSTEMCTL_HEAL_FILE=
expect "unhealed: exit 1" "1" "$(cat "$SANDBOX/unhealed.rc")"
expect "unhealed: рестарт был" "restart socks-nl.service" "$(cat "$SANDBOX/unhealed.systemctl.log")"
expect_absent "unhealed: HEALED нет" "HEALED" "$(cat "$SANDBOX/unhealed.liveness.log")"
expect "unhealed: бриф CHANNEL DEAD" "CHANNEL DEAD" "$(cat "$SANDBOX/unhealed.alarm.txt")"
expect "unhealed: класс channel (не required)" "FAIL socks=127.0.0.1:1080 (both targets 000 after 2 rounds)" "$(cat "$SANDBOX/unhealed.liveness.log")"
expect_absent "unhealed: required-класс не приписан" "FAIL required-target=" "$(cat "$SANDBOX/unhealed.liveness.log")"

# ── 5. REQUIRED_TARGET пуст → прежняя ANY-семантика (обратная совместимость) ─
run_case legacy "channel=200" SOCKS_LIVENESS_REQUIRED_TARGET=
expect "legacy: exit 0" "0" "$(cat "$SANDBOX/legacy.rc")"
expect "legacy: лог OK" "OK socks=127.0.0.1:1080 code=200" "$(cat "$SANDBOX/legacy.liveness.log")"

if [ "$FAIL" -ne 0 ]; then
  printf '\n✖ selftest FAILED — саморемонт-дисциплина не доказана\n'
  exit 1
fi
printf '\n✔ selftest passed — саморемонт срабатывает на 2 подряд неудачных пробах и молчит на здоровье\n'
exit 0
