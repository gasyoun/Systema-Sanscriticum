# RUNBOOK — ротация долгоживущих секретов (.madeline · ed25519 deploy/SFTP/root · SLI RSA)

_Created: 07-12-2026 · Last updated: 07-12-2026_ · [метадок](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_SECRETS_ROTATION_07-12-2026.meta.md)

**Аудитория:** MG, Иван (root-доступ), ops-агенты. **Класс:** ops/security, **без изменения кода**
(`app/`, `config/`, `routes/` не трогаются — только файлы ключей, `.env`, строки БД, UI Telegram/Точки
и systemd-drop-in'ы; если процедуре понадобился код — это отдельный PR, стоп).

**Заказ:** пункт C внешнего security-прохода 07-12-2026 («подготовить runbook/GTD по ротации
долгоживущих секретов»). Ниже — инвентарь, снятый живыми пробами `.92`/`.91`/GitHub 07-12-2026,
процедуры на каждый секрет, матрица приёмки, откат, каденция и находки этой ревизии.

## 0. Инварианты (читать до любых действий)

1. **Секрет не печатается.** В чат, PR, тикет, лог идёт только: имя файла, отпечаток
   (`ssh-keygen -lf <pub>`), режим (`stat -c %a`), дата. Приватный ключ, `.madeline/safe.php`,
   `.restic-pass`, значения `.env` — никогда.
2. **Ротация = две стороны + проверка + отзыв старого.** Сначала новое добавляется рядом со
   старым (overlap-окно), проверяется живьём, и только потом старое снимается. Ротация «в один
   шаг» = окно отказа, которого не требует ни один из этих секретов.
3. **Секрет не копируется на рабочую машину** (ни приватный ключ сервера, ни сессия): генерация
   идёт там, где секрет будет жить; на humans уезжает только публичная часть или строка, которую
   человек сам вставляет в UI.
4. **Не в деплой-окно.** Ротация ключей CI/деплоя — не в момент, когда идёт выкладка
   (`deploy.sh`/auto-deploy). Сессия `.madeline` — не в момент, когда держатель замка жив
   (`Cache::lock('madeline-session')`, TTL 900 с); насильно замок не сбивать
   ([RUNBOOK_USERBOT_SESSION_RECOVERY](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_USERBOT_SESSION_RECOVERY.md)).
5. **Человеческие шаги не делегируются:** код из Telegram/2FA, GitHub UI (Deploy keys /
   Environments), кабинет Точки. Агент готовит, проверяет, снимает старое и пишет evidence.
6. **Каждый шаг оставляет evidence:** отпечатки до/после, транскрипт отказа старого ключа,
   URL прогона workflow, строка лога. Без evidence ротация считается незавершённой.

## 1. Инвентарь на 07-12-2026 (живые пробы)

### 1.1. Что ротируется этим ранбуком

| # | Секрет | Где лежит | Кто держит приватную часть | Кто потребляет | Последнее изменение | Состояние |
|---|---|---|---|---|---|---|
| S1 | MTProto-сессия `support`/`telegram-business` | `.92: /var/www/html/storage/app/telegram-support/session.madeline/` (4.0 MiB, `www-data`, mtime **07-12 07:20**) | сервер `.92` (`www-data`) | `telegram-support:sync`, `telegram-business`, `harvester` (та же сессия) | пишется каждую минуту | **живая** |
| S2 | MTProto-сессия `marcisgasuns` | `.92: …/telegram-support/marcisgasuns/session.madeline/` (8.4 MiB, **root:root, каталог 755, `safe.php` 644**, mtime 07-12) | сервер `.92` (`root`-воркер) | строка `telegram_support_accounts` **disabled** | 07-12 | живая, но вне штатного контура |
| S3 | MTProto-сессия `rusamskrtam` | `.92: …/telegram-support/rusamskrtam/session.madeline/` (1.9 MiB, `www-data`, mtime **09-10**) | сервер `.92` | строка **disabled** (легаси-персона) | 09-10-2026 | замороженная |
| S4 | CI deploy key `systema-ci-deploy` `SHA256:r3HJzMtDWM0Eow/qopN/MKOkQmBVebIlEelWcSNoeSI` | публичная — `.92:/home/deploy/.ssh/authorized_keys`; приватная — GitHub Environment `production` secret `DEPLOY_SSH_KEY` | GitHub (Environment secret) | `.github/workflows/deploy.yml` → `deploy` → `sudo deploy.sh` | 31-07-2026 14:47 | **живая** (последний успешный прогон 24-09) |
| S5 | prod→GitHub pull key `id_ed25519_github_systema` `SHA256:DjTIRsObKqzTYWsINuRUATTAFdkj+TZbkJi9ZqadiZk` | `.92:/root/.ssh/id_ed25519_github_systema` (600) | сервер `.92` (`root`) | `/root/.ssh/config` `Host github.com` → `git pull` в `/var/www/html` | 31-08-2026 | **живая** (read-only deploy key #161824208) |
| S6 | SFTP push key `id_restic_push` = `restic-push-92-to-91` `SHA256:0c29zQXtbskGlHQAcSoKpqF80D4B0SevUbp+RmIjxFg` | `.92:/root/.ssh/id_restic_push` (600); единственный ключ в `.91:/home/restic-push/.ssh/authorized_keys` (`restrict,command="internal-sftp"`) | `.92` | **живого потребителя нет** (см. F3): бэкап ушёл на `rclone:gdrive`, SFTP-репо на `.91` снят | 19-08-2026 | **живой креденшл без работы** |
| S7 | inter-host root key `root@samskrtam50` `SHA256:sueKUKZnpF6L8CvTIvFfLBVJXGM78avBidvPZ/6p69I` | `.91:/root/.ssh/id_ed25519` (600); авторизован в `.92:/root/.ssh/authorized_keys` | сервер `.91` (`root`) | аварийные/операционные заходы `.91` → `.92` | 23-08-2026 | живая |
| S8 | личный root key MG `gasyoun@gmail.com` `SHA256:dZglj/iqQZUR43lxHWqIVFBMqe5Nzw0xxFMlsVqkzMI` | машина MG; авторизован на `.91` и `.92` | **человек** | все ручные ops-сессии | — | живая |
| S9 | SLI RSA-пара (`MONEY_SLI_WEBHOOK_PRIVATE_KEY` + `TOCHKA_SLI_WEBHOOK_PUBLIC_KEY`) | `.92:/var/www/html/.env` — **ключей нет вообще** (`grep` = 0/0) | — | `money:sli-synthetic-pay` (cron есть) и fallback-ветка `WebhookController` | — | **не заведена**; флаги отсутствуют ⇒ default `false` |

### 1.2. Тот же кабинет, но вне области этого ранбука

Обнаружены живые долгоживущие ключи, у которых есть потребитель: `id_ed25519_hermesexit`
(`hermes-exit*.service`, `msi-restic-watchdog.sh`), `id_ed25519_n8n_tunnel` (`n8n-api-tunnel.service`),
`id_nl` (`tg-tunnel.service`, `tg-reverse.service`), `id_ed25519_github_spokencorpus`
(`Host github-spokencorpus`), `id_deadman91_push` (ссылок не найдено — кандидат в орфаны),
`id_restic_n8n` (`.91` → `.92 backup92`). Их ротация — тем же шаблоном §2, но отдельным проходом:
у каждого свой потребитель и своё окно.
## Процедуры

Сами процедуры (§2) живут отдельным файлом, чтобы ранбук не упирался в лимит размера файла
(token-size-gate, 20 000 Б): [RUNBOOK_SECRETS_ROTATION_PROCEDURES_07-12-2026](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_SECRETS_ROTATION_PROCEDURES_07-12-2026.md) —
§2.1–§2.4 (ed25519), §2.5 (сессия `.madeline`), §2.6 (SLI RSA). Нумерация разделов сквозная:
§3 (приёмка) и §4 (откат) — ниже в этом файле.

## 3. Матрица приёмки («ротация сделана» = все строки зелёные)

| Секрет | Доказательство | Команда/источник |
|---|---|---|
| S4 deploy key | новый ключ аутентифицирует `deploy`; workflow зелёный; старый отбит | `ssh -i new deploy@… 'id -un'`; URL прогона; `Permission denied` старым |
| S5 pull key | `git ls-remote` новым ключом; `fetch` на проде без 401; отпечаток = GitHub UI | `GIT_SSH_COMMAND=… git ls-remote`; `git -C /var/www/html fetch` |
| S6 SFTP | ключа нет в `authorized_keys` (A) или `sftp put` OK + `rm` denied (B) | `ssh-keygen -lf` на `.91`; канарейка append-only |
| S7/S8 root | `.92` пускает новым ключом, старый отбит; неизвестный RSA-ключ имеет владельца | `ssh -i new root@192.168.200.92 hostname` |
| S1–S3 сессия | `support:sync` зелёный; harvest ok; в Telegram старая сессия исчезла из Devices; права 750/640 | лог + `stat -c %a` |
| S9 SLI | `--dry` и боевой прогон зелёные; heartbeat Better Stack не молчит | лог пробы + heartbeat |

## 4. Откат

- **S4/S5/S7/S8:** старый материал не удаляется до приёмки (`.old`/строка в `authorized_keys`/
  старый deploy key на GitHub) — откат = вернуть файл/строку/секрет на место.
- **S6:** при варианте A откат = вернуть строку в `authorized_keys` на `.91` (публичный ключ
  сохранён в `/root/.ssh/id_restic_push.pub` до удаления).
- **S1–S3:** `*.rotated-<дата>` — это и есть откат на данные; но **после отзыва в Telegram старый
  `AUTH_KEY` мёртв**, поэтому «откат» = повторный релогин, а не возврат каталога. Не удалять
  `.rotated` до успешного релогина.
- **S9:** оба значения в `.env` — вернуть прежние; если проба начала падать после ротации,
  сначала выключить флаги (`false` + `config:cache`), потом разбираться.

## 5. Каденция и триггеры

| Секрет | Плановая | Событийная |
|---|---|---|
| S4 CI deploy key | раз в 12 мес (или при смене состава GitHub-админов) | утечка Environment secret; уход человека |
| S5 pull key | не требуется (не истекает) | компрометация `.92`, потеря ключа |
| S6 SFTP | не требуется, если отозван | появление нового писателя — заводить сразу целевым ключом |
| S7 root / S8 личный | раз в 12 мес (S8 — политика человека) | утечка, смена персонала, чужая строка в `authorized_keys` |
| S1–S3 сессия | раз в 6–12 мес (гигиена: старые Devices) или при смене устройства | `AUTH_RESTART`-петля, подозрение на угон аккаунта, утечка `safe.php` |
| S9 SLI | раз в 12 мес | подозрение на утечку `.env` |

Внеплановый общий триггер: **любая находка «чужой ключ/сессия»** в perimeter-аудите — сначала
отзыв (не ротация своей стороны), потом проверка журналов.

## 6. Находки этой ревизии (07-12-2026)

| # | Находка | Риск | Что делать (без кода) |
|---|---|---|---|
| F1 | `safe.php` сессий — 644, каталоги 755, включая root-овую `marcisgasuns` | 🟠 любой локальный аккаунт (`deploy`, `ivan`) читает MTProto-сессию = полный доступ к аккаунту | `chmod 750` каталоги, `640` файлы; отдельная строка GTD |
| F2 | Артефакт `session.madeline:` (0 байт, root, 10-10) | 🟡 мусор рядом с секретом, путает `pgrep`/обходы | удалить файл |
| F3 | Репо-копия `ops/backup/systema-restic-run.sh` целится в SFTP `.91`, живой скрипт — в `gdrive`; `/srv/restic/systema` на `.91` отсутствует | 🟠 оператор по репо-копии «ротирует» мёртвую ногу / ищет несуществующий репозиторий | зафиксировать дрейф (этот ранбук §2.3) + GTD на синхронизацию дока |
| F4 | `id_restic_push` авторизован на `.91`, но потребителя нет | 🟠 стоячий креденшл | отозвать (Вариант A §2.3) |
| F5 | SLI-ключей нет, cron-строки стоят | 🟡 «вооружено» выглядит как «зелено», а проба — no-op | provisioning вместе с флипом флагов (§2.6) |
| F6 | В `.91:/root/.ssh/authorized_keys` — RSA-4096 без комментария; история `removed_zkey_14-09.txt` / `authorized_keys.bak-*` | 🟠 неизвестный root-доступ | подтвердить владельца или снять; строка GTD |
| F7 | Журнал `.92` за 14 дней: `Accepted publickey for root` с `46.8.140.22` (71 203), `127.0.0.1` (2 943), `192.168.200.91` (2 074), `147.189.174.159` (950), `78.30.219.250` (91); `deadman-witness` с `.91` (17 050) | 🟡 объём — это машинные туннели (`id_nl`, `id_ed25519_hermesexit`, deadman), а не люди; но два внешних IP (`147.189.174.159`, `78.30.219.250`) не из основной сети — подтвердить, что это MG/Иван, и записать в инвентарь | подтвердить владельцев, иначе — разбор журналов |
| F8 | deploy-ключ и sudo-правило в порядке (`deploy-ci` → только `deploy.sh`), read-only deploy key #161824208 = нужный отпечаток | 🟢 | — |

## 7. GTD

Строки заведены этим же проходом в `Uprava/GTD_NEXT_ACTIONS.md` (раздел «Residuals registered
07-12-2026»), отдельными карточками — формулировки в §6, здесь только ссылки на ID:

| Находка | Строка GTD | Эффорт | Квадрант |
|---|---|---|---|
| F1 — права сессий `644/755` + артефакт `session.madeline:` | `Z7J` | XS ~15 мин | Q1 |
| F4 — стоячий SFTP-ключ `restic-push-92-to-91` | `Z7K` | S ~10 мин | Q1 |
| F6 — RSA-4096 без владельца на `.91` | `Z7L` | S ~20 мин | Q1 |
| F3 — дрейф репо-копии бэкап-скрипта vs живой `gdrive` | `Z7M` | S ~20 мин | Q2 |
| F7 — два внешних root-IP в журнале `.92` | `Z7N` | XS ~10 мин | Q2 |
| F5/S9 — provisioning SLI RSA-пары при вооружении | `Z7Q` | S ~15 мин | Q3 |

_Гасунс_
