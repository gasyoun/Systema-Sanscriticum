#!/bin/bash
# systema-yandex-backup-alert.sh — OnFailure-пейджер бэкапа hermes → Yandex Disk на .92
# (ZZK, 25-12-2026).
#
# MANAGED FILE — ставится scripts/server_guards_apply.sh из
# scripts/server_guards/sbin/systema-yandex-backup-alert.sh. Править копию в
# репозитории, не на сервере: расхождение видит guards:verify.
#
# ЗАЧЕМ. hermes-temporal-yandex-backup.service (timer каждые 10 мин) держит
# OnSuccess=hermes-temporal-shadow-observer.service, но OnFailure у него пуст:
# падение бэкапа (non-zero exit, TimeoutStartSec=132) не пейджит никого —
# лейн молчит (GTD ZZK, проба .92 25-12 17:05 UTC). Прямо OnFailure=
# systema-onfail-page@ нельзя: таймер 10-минутный, авария пейджила бы 6 раз в
# час. Поэтому drop-in
#   hermes-temporal-yandex-backup.service.d/onfailure.conf
# зовёт ЭТОТ юнит, а дедуп (PAGE_EVERY=3600 c) живёт здесь.
#
# ЧТО ДЕЛАЕТ.
#   • state /var/lib/systema-guards/yandex_backup_alert.last: если страница
#     уходила меньше PAGE_EVERY=3600 c назад — тихий выход 0 (дедуп);
#   • иначе — канонический «Вестник»: /usr/local/bin/uprava_alert (H4686/C8,
#     @samskrte_bot → «Отдел заботы»), при успехе — обновить state, exit 0;
#   • доставка не ушла (нет uprava_alert / его exit≠0) — ГРОМКО: строка в
#     /home/hermes/brief/pending_pages.txt + exit 1 (юнит failed в journald).
#
# Тестовые швы: YBA_STATE_DIR, YBA_ALERT_BIN, YBA_PAGE_EVERY, YBA_NOW, YBA_LOG,
# YBA_PENDING, YBA_UNIT.
#
# Коды возврата: 0 = страница отправлена или задедуплена; 1 = доставка не ушла
# (операционная ошибка — громкий след в pending_pages.txt).
set -uo pipefail

STATE_DIR="${YBA_STATE_DIR:-/var/lib/systema-guards}"
PAGE_EVERY="${YBA_PAGE_EVERY:-3600}"
ALERT_BIN="${YBA_ALERT_BIN:-/usr/local/bin/uprava_alert}"
PENDING="${YBA_PENDING:-/home/hermes/brief/pending_pages.txt}"
LOG="${YBA_LOG:-/var/log/systema-yandex-backup-alert.log}"
UNIT="${YBA_UNIT:-hermes-temporal-yandex-backup.service}"
NOW="${YBA_NOW:-$(date -u +%s)}"

mkdir -p "$STATE_DIR" 2>/dev/null || true
STATE="$STATE_DIR/yandex_backup_alert.last"

TS() { date -u '+%F %T'; }
log() { printf '%s %s\n' "$(TS)" "$*" >> "$LOG" 2>/dev/null || true; }

last=$(cat "$STATE" 2>/dev/null | tr -dc '0-9')
[ -n "$last" ] || last=0
age=$(( NOW - last ))
if [ "$last" -gt 0 ] && [ "$age" -ge 0 ] && [ "$age" -lt "$PAGE_EVERY" ]; then
  log "DEDUP: $UNIT failed again, ${age}s since last page (<${PAGE_EVERY}s) — молчим"
  exit 0
fi

message="systemd: ${UNIT} FAILED on samskrtam150 (.92) — журнал: journalctl -u ${UNIT} -n 30; артефакты: /var/lib/hermes-temporal-backup. ZZK 25-12-2026"

if [ ! -x "$ALERT_BIN" ]; then
  log "ALARM SKIP: нет $ALERT_BIN — доставка невозможна"
  printf '%s PAGE send failed: %s\n' "$(TS)" "$message" >> "$PENDING" 2>/dev/null || true
  exit 1
fi

# HOME обязателен: uprava_alert при set -u читает $HOME/.config/uprava/alert.env,
# а systemd-окружение HOME не несёт (ZR55, 25-12-2026).
out=$(env HOME="${HOME:-/root}" "$ALERT_BIN" "$message" 2>&1); rc=$?
if [ "$rc" -eq 0 ]; then
  printf '%s\n' "$NOW" > "$STATE" 2>/dev/null || true
  log "PAGE sent rc=0 ($UNIT)"
  exit 0
fi

log "PAGE FAILED rc=$rc $(printf '%s' "$out" | tail -n 1 | cut -c1-160)"
printf '%s PAGE send failed: %s\n' "$(TS)" "$message" >> "$PENDING" 2>/dev/null || true
exit 1
