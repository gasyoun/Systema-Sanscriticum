#!/bin/bash
# systema-hermes-proxy-watch.sh — само-лечение прокси-цепочки Hermes на .92 (25-12-2026).
#
# MANAGED FILE — ставится scripts/server_guards_apply.sh из
# scripts/server_guards/sbin/systema-hermes-proxy-watch.sh. Править копию в
# репозитории, не на сервере: расхождение видит guards:verify.
#
# ЗАЧЕМ. 25-12-2026 NL-выход 103.112.71.201 вернулся ~07:45 UTC, а два юнита
# на .92 — hermes-exit-socks (ssh -D до .91) и hermes-relay (HTTP-CONNECT
# прокси 127.0.0.1:8119) — остались `active` на МЁРТВОМ форвардинге: процесс
# жив, порт слушает, а CONNECT не проходит. Restart=always повода не видел —
# оба юнита в покое. Канал поднял ручной рестарт пары в 07:57:09 UTC (отчёт
# ZR54_NL_EXIT_RETURN_CHAIN_VERIFIED_25-12-2026 §3.1). Ни один сторож на .92
# сам 8119 не пробовал: witness на .91 читает метку .91, а не локальный прокси.
#
# ЧТО ДЕЛАЕТ. Каждый такт (systema-hermes-proxy-watch.timer, 5 мин):
#   • настоящий HTTPS ЧЕРЕЗ прокси: curl -x http://127.0.0.1:8119
#     https://api.telegram.org/ → HTTP 2xx/3xx = GREEN, exit 0;
#   • HTTP 000/ошибка → ОДИН рестарт пары hermes-exit-socks + hermes-relay
#     (не чаще раза в RESTART_COOLDOWN=900 c), затем повторная проба:
#       – излечено   → страница «само-лечение сработало», exit 2;
#       – не помогло → страница (дедуп PAGE_EVERY=3600 c), exit 2;
#       – рестарт был в окне cooldown → без рестарта, страница (дедуп), exit 2.
#   Доставка — канонический «Вестник»: /usr/local/bin/uprava_alert → @samskrte_bot
#   → «Отдел заботы» (H4686/C8; рулинг MG 23-11-2026). Отказ доставки громкий:
#   строка в /home/hermes/brief/pending_pages.txt + exit 1.
#
# ПОЧЕМУ НЕ OnFailure= НА hermes-relay. Правило ZR55: юнитам с Restart=always
# OnFailure не подключать (systemd пейджил бы на каждом crash-restart такте).
# Эта проба — отдельный сторож со своим таймером (H4929: у каждого сторожа своя
# судьба); свой OnFailure-пейджер у неё есть — для класса «юнит не запустился».
#
# Тестовые швы: HPW_PROXY_URL, HPW_PROBE_URL, HPW_PROBE_TIMEOUT, HPW_CURL_BIN,
# HPW_RESTART_BIN, HPW_RESTART_UNITS, HPW_COOLDOWN_SEC, HPW_PAGE_EVERY,
# HPW_SETTLE_SEC, HPW_STATE_DIR, HPW_ALERT_BIN, HPW_NOW, HPW_LOG, BRIEF_DIR,
# LANE_LIB.
#
# Коды возврата: 0 = 8119 жив (GREEN); 2 = инцидент, страница отправлена или
# задедуплена (SuccessExitStatus=2 в юните — OnFailure не дублирует); 1 =
# операционная ошибка (доставка не ушла / нет curl) — её ловит OnFailure.
set -uo pipefail

PROXY_URL="${HPW_PROXY_URL:-http://127.0.0.1:8119}"
PROBE_URL="${HPW_PROBE_URL:-https://api.telegram.org/}"
PROBE_TIMEOUT="${HPW_PROBE_TIMEOUT:-15}"
CURL_BIN="${HPW_CURL_BIN:-curl}"
RESTART_BIN="${HPW_RESTART_BIN:-systemctl}"
RESTART_UNITS="${HPW_RESTART_UNITS:-hermes-exit-socks hermes-relay}"
COOLDOWN="${HPW_COOLDOWN_SEC:-900}"
PAGE_EVERY="${HPW_PAGE_EVERY:-3600}"
SETTLE="${HPW_SETTLE_SEC:-3}"
STATE_DIR="${HPW_STATE_DIR:-/var/lib/systema-guards}"
ALERT_BIN="${HPW_ALERT_BIN:-/usr/local/bin/uprava_alert}"
NAME=hermes_proxy_watch
LOG="${HPW_LOG:-/var/log/systema-hermes-proxy-watch.log}"

LANE_LIB="${LANE_LIB:-/home/hermes/bin/lane_lib.sh}"
if [ -r "$LANE_LIB" ]; then
  # shellcheck source=/dev/null
  . "$LANE_LIB"
else
  BRIEF_DIR="${BRIEF_DIR:-/home/hermes/brief}"; mkdir -p "$BRIEF_DIR" 2>/dev/null || true
  hb_mark() { :; }
fi
BRIEF_DIR="${BRIEF_DIR:-/home/hermes/brief}"

TS() { date -u '+%F %T'; }
log() { printf '%s %s\n' "$(TS)" "$*" >> "$LOG" 2>/dev/null || true; }

mkdir -p "$STATE_DIR" "$BRIEF_DIR" 2>/dev/null || true
PAGEF="$STATE_DIR/${NAME}.last_page"
RESTARTF="$STATE_DIR/${NAME}.last_restart"
BRIEF="$BRIEF_DIR/${NAME}_latest.md"
PENDING="$BRIEF_DIR/pending_pages.txt"
NOW="${HPW_NOW:-$(date -u +%s)}"

if ! command -v "$CURL_BIN" >/dev/null 2>&1; then
  {
    echo ".92 hermes proxy watch $(TS)Z"
    echo "WARN — нет $CURL_BIN (operational): пробу прокси нечем сделать"
  } > "$BRIEF"
  log "WARN operational no curl ($CURL_BIN)"
  hb_mark "$NAME" 1
  exit 1
fi

# probe — настоящий HTTPS ЧЕРЕЗ прокси; печатает HTTP-код, всё кроме 2xx/3xx — '000'.
# Прокси-переменные окружения снимаются, чтобы проба шла ровно через -x $PROXY_URL.
probe() {
  local c
  c=$(env -u all_proxy -u ALL_PROXY -u http_proxy -u HTTP_PROXY \
          -u https_proxy -u HTTPS_PROXY no_proxy= NO_PROXY= \
        "$CURL_BIN" -sS -o /dev/null -w '%{http_code}' --max-time "$PROBE_TIMEOUT" \
        -x "$PROXY_URL" "$PROBE_URL" 2>/dev/null) || c=000
  case "$c" in
    2??|3??) printf '%s' "$c" ;;
    *) printf '000' ;;
  esac
}

# send_page <text> — доставка через канонический «Вестник». 0 только на
# настоящей доставке: uprava_alert по контракту H4686 fail-LOUD (exit≠0).
send_page() {
  local text="$1" out rc
  if [ ! -x "$ALERT_BIN" ]; then
    log "ALARM SKIP: нет $ALERT_BIN (канал «Вестник» не развёрнут на .92)"
    return 78
  fi
  # HOME обязателен: uprava_alert при set -u читает $HOME/.config/uprava/alert.env,
  # а systemd-юнит окружения HOME не несёт (ZR55, 25-12-2026).
  out=$(env HOME="${HOME:-/root}" "$ALERT_BIN" "$text" 2>&1); rc=$?
  log "ALARM rc=$rc $(printf '%s' "$out" | tail -n 1 | cut -c1-160)"
  return "$rc"
}

code=$(probe)

if [ "$code" != 000 ]; then
  # GREEN. Окно дедупа снимается, только когда оно истекло (PAGE_EVERY):
  # так флап канала не рождает страницу на каждый такт.
  if [ -f "$PAGEF" ]; then
    lp=$(cat "$PAGEF" 2>/dev/null | tr -d '[:space:]')
    case "$lp" in ''|*[!0-9]*) lp=0 ;; esac
    if [ "$lp" -eq 0 ] || [ $((NOW - lp)) -ge "$PAGE_EVERY" ]; then
      rm -f "$PAGEF" 2>/dev/null || true
    fi
  fi
  {
    echo ".92 hermes proxy watch $(TS)Z"
    echo "GREEN — $PROXY_URL жив: HTTP $code через прокси ($PROBE_URL)"
  } > "$BRIEF"
  log "OK code=$code"
  hb_mark "$NAME" 0
  exit 0
fi

# ── 8119 не отвечает: один ограниченный рестарт пары ────────────────────────
reason="проба через $PROXY_URL не прошла (HTTP $code, $PROBE_URL)"
last_restart=0
[ -f "$RESTARTF" ] && last_restart=$(cat "$RESTARTF" 2>/dev/null | tr -d '[:space:]')
case "$last_restart" in ''|*[!0-9]*) last_restart=0 ;; esac

restarted=0
restart_rc=""
healed=0
code2=000

if [ "$last_restart" -eq 0 ] || [ $((NOW - last_restart)) -ge "$COOLDOWN" ]; then
  restarted=1
  log "FAIL $reason — restart: $RESTART_UNITS"
  restart_rc=0
  "$RESTART_BIN" restart $RESTART_UNITS >>"$LOG" 2>&1 || restart_rc=$?
  log "RESTART rc=$restart_rc units=$RESTART_UNITS"
  echo "$NOW" > "$RESTARTF.tmp" 2>/dev/null && mv -f "$RESTARTF.tmp" "$RESTARTF" 2>/dev/null || true
  sleep "$SETTLE"
  code2=$(probe)
  if [ "$code2" = 000 ]; then
    sleep "$SETTLE"
    code2=$(probe)
  fi
  [ "$code2" != 000 ] && healed=1
else
  log "FAIL $reason — cooldown: рестарт был $((NOW - last_restart))s назад (< ${COOLDOWN}s)"
fi

if [ "$healed" = 1 ]; then
  brief_line="HEALED — $reason; рестарт $RESTART_UNITS (rc=$restart_rc) → канал снова жив (HTTP $code2)"
  msg="🔧 [.92 hermes proxy] $reason; само-лечение: рестарт $RESTART_UNITS (rc=$restart_rc) → 8119 снова жив (HTTP $code2)."
elif [ "$restarted" = 1 ]; then
  brief_line="FAIL — $reason; рестарт $RESTART_UNITS (rc=$restart_rc) не помог (HTTP $code2)"
  msg="🚨 [.92 hermes proxy] $reason; рестарт $RESTART_UNITS (rc=$restart_rc) не помог (HTTP $code2). Цепочка 8119→8122→.91:1080 → NL жива? journalctl -u hermes-relay -u hermes-exit-socks -n 30"
else
  brief_line="FAIL — $reason; рестарт был $((NOW - last_restart))s назад (< ${COOLDOWN}s cooldown) — не повторяем"
  msg="🚨 [.92 hermes proxy] $reason; рестарт был $((NOW - last_restart))s назад (< ${COOLDOWN}s cooldown), ждём окно. journalctl -u hermes-relay -u hermes-exit-socks -n 30"
fi

last_page=0
[ -f "$PAGEF" ] && last_page=$(cat "$PAGEF" 2>/dev/null | tr -d '[:space:]')
case "$last_page" in ''|*[!0-9]*) last_page=0 ;; esac
dedup=0
if [ "$last_page" -gt 0 ] && [ $((NOW - last_page)) -lt "$PAGE_EVERY" ]; then
  dedup=1
fi

if [ "$dedup" = 1 ]; then
  {
    echo ".92 hermes proxy watch $(TS)Z"
    echo "$brief_line"
    echo "страница задедуплена: предыдущая $((NOW - last_page))s назад (окно ${PAGE_EVERY}s)"
  } > "$BRIEF"
  log "SILENT dedup"
  hb_mark "$NAME" 0
  exit 2
fi

echo "$NOW" > "$PAGEF.tmp" 2>/dev/null || true
if send_page "$msg"; then
  mv -f "$PAGEF.tmp" "$PAGEF" 2>/dev/null || true
  {
    echo ".92 hermes proxy watch $(TS)Z"
    echo "$brief_line"
    echo "СТРАНИЦА ОТПРАВЛЕНА в «Отдел заботы» (uprava_alert)"
  } > "$BRIEF"
  log "PAGED healed=$healed restarted=$restarted"
  hb_mark "$NAME" 0
  exit 2
fi

rm -f "$PAGEF.tmp" 2>/dev/null || true
{
  echo ".92 hermes proxy watch $(TS)Z"
  echo "$brief_line"
  echo "ДОСТАВКА НЕ УДАЛАСЬ: см. $LOG и $PENDING"
} > "$BRIEF"
printf '%s [P1] hermes proxy 8119: %s — доставка «Вестника» отказала\n' "$(TS)" "$reason" >> "$PENDING" 2>/dev/null || true
log "PAGE FAILED"
hb_mark "$NAME" 1
exit 1
