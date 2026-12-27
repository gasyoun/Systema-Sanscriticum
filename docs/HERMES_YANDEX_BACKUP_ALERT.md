# OnFailure-пейджер бэкапа Hermes → Yandex Disk на .92 (25-12-2026)

_Created: 25-12-2026 · Last updated: 25-12-2026_

_Основание: GTD-строка `ZZK` — проба .92 25-12-2026 17:05 UTC: у `hermes-temporal-yandex-backup.service` пуст `OnFailure`._

## Зачем

`hermes-temporal-yandex-backup.service` (таймер каждые 10 мин, `Type=oneshot`, `TimeoutStartSec=132`, `ExecStart=/usr/local/libexec/hermes-temporal-yandex-backup.py`) уже несёт `OnSuccess=hermes-temporal-shadow-observer.service`, но `OnFailure` у него был пуст: упавший бэкап (non-zero exit, таймаут) не пейджил никого — лейн молчал. У `.92`-семейства Oneshot-сторожей за это отвечает `OnFailure=`-пейджер (ZR55, `systema-onfail-page@.service`), но звать его прямо отсюда нельзя: таймер 10-минутный, и авария пейджила бы 6 раз в час.

## Что настроено

| Куда | Что |
|---|---|
| `/etc/systemd/system/hermes-temporal-yandex-backup.service.d/onfailure.conf` | drop-in: `[Unit] OnFailure=systema-yandex-backup-alert.service` |
| `/etc/systemd/system/systema-yandex-backup-alert.service` | oneshot-юнит (`Environment=HOME=/root`, `TimeoutStartSec=90`) |
| `/usr/local/sbin/systema-yandex-backup-alert.sh` | скрипт-пейджер: дедуп 3600 c по `/var/lib/systema-guards/yandex_backup_alert.last` → `uprava_alert` (канонический «Вестник») |

Поведение скрипта:

| Ситуация | Что делает | Код |
|---|---|---|
| первое падение (state пуст/старше 3600 c) | страница в «Отдел заботы» через `/usr/local/bin/uprava_alert`, state := now | 0 |
| повторное падение внутри 3600 c | тишина (дедуп), строка `DEDUP` в логе | 0 |
| доставка не ушла (uprava_alert exit≠0) | строка `PAGE send failed: …` в `/home/hermes/brief/pending_pages.txt`, state НЕ сдвинут → следующий тик пробует снова | 1 |
| нет `uprava_alert` | то же + exit 1 | 1 |
| битый state (не число) | не «дедуп навсегда»: страница уходит | 0 |

Юнит без `OnFailure=` (иначе цепочка вернулась бы к `systema-onfail-page@` и задублировала крик): операционный отказ пейджера виден громко в journald + `pending_pages.txt`.

Лог: `/var/log/systema-yandex-backup-alert.log`. State: `/var/lib/systema-guards/yandex_backup_alert.last`. Тестовые швы: `YBA_STATE_DIR`, `YBA_ALERT_BIN`, `YBA_PAGE_EVERY`, `YBA_NOW`, `YBA_LOG`, `YBA_PENDING`, `YBA_UNIT`.

## Файлы (всё управляемое)

| Файл в репозитории | Куда ставится |
|---|---|
| [`scripts/server_guards/sbin/systema-yandex-backup-alert.sh`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/sbin/systema-yandex-backup-alert.sh) | `/usr/local/sbin/systema-yandex-backup-alert.sh` (.92) |
| [`scripts/server_guards/systemd/systema-yandex-backup-alert.service`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/systemd/systema-yandex-backup-alert.service) | `/etc/systemd/system/` (.92) |
| [`scripts/server_guards/systemd/hermes-temporal-yandex-backup.service.d/onfailure.conf`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/systemd/hermes-temporal-yandex-backup.service.d/onfailure.conf) | `/etc/systemd/system/hermes-temporal-yandex-backup.service.d/onfailure.conf` (.92) |
| [`scripts/server_guards/sbin/test_systema_yandex_backup_alert.sh`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/sbin/test_systema_yandex_backup_alert.sh) | герметичный selftest, проводён в CI (`schedule-guard-test.yml`) |

Все три файла — под `scripts/server_guards/manifest.psv`; `scripts/server_guards_apply.sh` ставит их и делает `systemctl daemon-reload` (юнит не таймер: `enable` не нужен — его дёргает `OnFailure=` systemd). `guards:verify` ловит расхождение.

## Приёмка (что доказать на .92)

1. `bash scripts/server_guards_apply.sh --dry-run` → три файла `chg`, затем apply → `ok`, 0 расхождений.
2. `systemctl cat hermes-temporal-yandex-backup.service` показывает drop-in `OnFailure=systema-yandex-backup-alert.service`.
3. Отрицательный живой прогон: `systemctl start systema-yandex-backup-alert.service` вручную → страница в «Отдел заботы» (receipt в `/root/.local/state/uprava/uprava_alert.jsonl`), state-файл с epoch; повторный запуск в окне → тихий 0, страницы нет; `cat /var/lib/systema-guards/yandex_backup_alert.last`.
4. Реальный `hermes-temporal-yandex-backup.service` остаётся зелёным (`Result=success`), страниц нет.

## Откат

Убрать три строки из `manifest.psv` + `git revert`; на .92: `rm /etc/systemd/system/hermes-temporal-yandex-backup.service.d/onfailure.conf /etc/systemd/system/systema-yandex-backup-alert.service /usr/local/sbin/systema-yandex-backup-alert.sh; systemctl daemon-reload`.
