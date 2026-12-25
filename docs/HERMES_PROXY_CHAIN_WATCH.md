# Само-лечение прокси-цепочки Hermes на .92 (25-12-2026)

_Created: 25-12-2026 · Last updated: 25-12-2026_

_Основание: [ZR54_NL_EXIT_RETURN_CHAIN_VERIFIED_25-12-2026](https://github.com/gasyoun/Uprava/blob/main/reports/ZR54_NL_EXIT_RETURN_CHAIN_VERIFIED_25-12-2026.md) §3.1 — урок «the `.92` units did not rise automatically»._

## Зачем

25-12-2026 NL-выход `103.112.71.201` вернулся ~07:45 UTC. На `.91` цепочка поднялась сама. На `.92` — нет: `hermes-exit-socks` (`ssh -D` до `.91`) и `hermes-relay` (HTTP-CONNECT прокси `127.0.0.1:8119`) остались `active` и отдавали мёртвый путь. Оба юнита `enabled` и `Restart=always`, но systemd повода не видел: процесс жив, порт слушает, а CONNECT не проходит. Канал поднял ручной рестарт пары в 07:57:09 UTC.

Ни один сторож `.92` локальный прокси не пробовал: `systema-socks91-watch` читает метку `.91` (`socks91_hub.last`), а не `8119`.

## Что настроено

Сторож `systema-hermes-proxy-watch` со своим systemd-таймером (H4929-дисциплина: у каждого сторожа своя судьба). Каждый такт (5 мин):

| Шаг | Что делает |
|---|---|
| проба | настоящий HTTPS через прокси: `curl -x http://127.0.0.1:8119 https://api.telegram.org/` → HTTP 2xx/3xx = GREEN, exit 0 |
| HTTP 000 | ОДИН рестарт пары `hermes-exit-socks hermes-relay` (cooldown 900 c — не чаще раза в 15 мин), повторная проба через 3 c, второй шанс ещё через 3 c |
| излечено | бриф `HEALED` + страница «само-лечение сработало» в «Отдел заботы» через `uprava_alert` → exit 2 |
| не помогло | бриф `FAIL` + страница «рестарт не помог» (дедуп 3600 c) → exit 2 |
| рестарт был в окне cooldown | без рестарта, бриф `FAIL`, страница (дедуп 3600 c) → exit 2 |
| доставка не ушла | `pending_pages.txt` + exit 1 → `OnFailure=systema-onfail-page@%N.service` |

Коды возврата: `0` GREEN · `2` инцидент, страница отправлена/задедуплена (`SuccessExitStatus=2` в юните — OnFailure не дублирует) · `1` операционный отказ (нет curl, отказ доставки) — уходит в OnFailure-пейджер.

Почему не `OnFailure=` на `hermes-relay`: правило ZR55 — юнитам с `Restart=always` OnFailure не подключать (пейдж на каждом crash-restart такте). Здесь отдельный oneshot-сторож, и OnFailure у него только на класс «юнит не запустился».

Имя лейна в `lane_lib` — `hermes_proxy_watch`: метка `heartbeats/hermes_proxy_watch.stamp`, probe-файл H8855, бриф `brief/hermes_proxy_watch_latest.md`. Состояние — `/var/lib/systema-guards/hermes_proxy_watch.{last_restart,last_page}`, лог — `/var/log/systema-hermes-proxy-watch.log`.

## Файлы (всё управляемое)

| Файл в репозитории | Куда ставится |
|---|---|
| [`scripts/server_guards/sbin/systema-hermes-proxy-watch.sh`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/sbin/systema-hermes-proxy-watch.sh) | `/usr/local/sbin/systema-hermes-proxy-watch.sh` (.92) |
| [`scripts/server_guards/systemd/systema-hermes-proxy-watch.service`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/systemd/systema-hermes-proxy-watch.service) | `/etc/systemd/system/` (.92) |
| [`scripts/server_guards/systemd/systema-hermes-proxy-watch.timer`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/systemd/systema-hermes-proxy-watch.timer) | `/etc/systemd/system/` (.92) |
| [`scripts/server_guards/sbin/test_systema_hermes_proxy_watch.sh`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/scripts/server_guards/sbin/test_systema_hermes_proxy_watch.sh) | герметичный selftest, проводён в CI (`schedule-guard-test.yml`) |

Все три боевых файла — в `scripts/server_guards/manifest.psv`; `scripts/server_guards_apply.sh` включает таймер (`systemctl enable --now`) тем же прогоном.

## Развёртывание

1. merge в `main` (или применить файлы тем же содержимым).
2. На `.92` от root: `bash scripts/server_guards_apply.sh` — ставит три файла, `daemon-reload`, `enable --now systema-hermes-proxy-watch.timer`.
3. `php artisan guards:verify` — без «managed-file» расхождений.

## Приёмка (живая, 25-12-2026)

| Контроль | Действие | Результат |
|---|---|---|
| Норма | `systemctl start systema-hermes-proxy-watch.service` на живом канале (17:15:34 UTC) | `OK code=302`, бриф `GREEN — http://127.0.0.1:8119 жив: HTTP 302`, `ExecMainStatus=0` |
| Отрицательный | `systemctl stop hermes-exit-socks` → проба через 8119 `HTTP 000` (17:15:57 UTC) → `systemctl start systema-hermes-proxy-watch.service` | `FAIL … restart: hermes-exit-socks hermes-relay` → `RESTART rc=0` → повторная проба `HTTP 302` → бриф `HEALED`; `ExecMainStatus=2`, `Result=success` (SuccessExitStatus=2 — OnFailure не сработал); страница `DELIVERED message_id=53658` в «Отдел заботы» (chat -1002079934542), receipt в `/root/.local/state/uprava/uprava_alert.jsonl`; оба юнита снова `active/running` (17:16:03 UTC) |
| Таймер | `systemctl enable --now systema-hermes-proxy-watch.timer` | enabled; `NEXT 17:20:42 UTC` (такт 5 мин); первый штатный тик — `OK code=302` |
| Штатный тик (факт) | `systema-hermes-proxy-watch.timer`, 17:21:08 UTC (`RandomizedDelaySec=20` сдвинул с 17:20:42) | `OK code=302`, бриф `GREEN`, `ExecMainStatus=0`; следующий тик — 17:26:09 UTC |
| Selftest | `bash scripts/server_guards/sbin/test_systema_hermes_proxy_watch.sh` (локально и на .92) | 35/35 PASS: GREEN без действий; мёртв→лечит (ровно один рестарт пары, HEALED); не помог→страница; cooldown 900 — рестарта нет; дедуп 3600 — страницы нет; окно истекло — страница снова; GREEN после окна снимает дедуп; отказ доставки → exit 1 + `pending_pages.txt`; юнит без HOME доставляет; нет curl → exit 1 |

## Что не тронуто

- `hermes-exit-socks.service`, `hermes-relay.service` (их юнит-файлы и `Restart=always`) — не менялись; сторож только зовёт `systemctl restart` пары.
- `hermes.service`, `openclaw.service`, `hermes-opencode.service` — не перезапускаются.
- Witness `systema-socks91-watch` и его пейджер — не менялись.
- Канал «Вестник» (`uprava_alert`) — использован как есть.

## Откат

1. `systemctl disable --now systema-hermes-proxy-watch.timer` (.92) — сторож замолкает, юниты живут как раньше.
2. `git revert` коммита; `bash scripts/server_guards_apply.sh` (снимет файлы из манифеста) + `rm -f /usr/local/sbin/systema-hermes-proxy-watch.sh /etc/systemd/system/systema-hermes-proxy-watch.{service,timer}` при необходимости.
3. Состояние: `/var/lib/systema-guards/hermes_proxy_watch.*`, `/home/hermes/brief/hermes_proxy_watch_latest.md`, `/var/log/systema-hermes-proxy-watch.log` — удаляются без последствий.

## Остатки

- Строка `hermes_proxy_watch` в `Uprava/hermes/lanes/lanes.tsv` (читатель брифа/пульса суточным форменом, как у `socks91_watch`) — отдельная GTD-строка; штамп и probe-файл H8855 уже пишутся.
- 25-12 в «Отдел заботы» ушло контрольное сообщение `53658` («само-лечение сработало») — это управляемая проверка.

_к.ф.н. М.Ю. Гасунс_
