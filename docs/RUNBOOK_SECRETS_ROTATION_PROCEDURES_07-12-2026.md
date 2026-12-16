# RUNBOOK — ротация долгоживущих секретов, часть 2: процедуры

_Created: 07-12-2026 · Last updated: 07-12-2026_ · [метадок](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_SECRETS_ROTATION_07-12-2026.meta.md) · часть 1 (инварианты, инвентарь, §3 приёмка, §4 откат, каденция, находки, GTD) — [RUNBOOK_SECRETS_ROTATION_07-12-2026](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_SECRETS_ROTATION_07-12-2026.md)

## 2. Процедуры

Общий шаблон для всех ed25519: **добавить новое → проверить новое → переключить потребителя →
снять старое → доказать отказ старого**. Ниже — конкретика по каждому.

### 2.1. S4 — CI deploy key (`systema-ci-deploy`)

**Триггер:** подозрение на утечку Environment secret; уход человека с доступом к GitHub
Environments; плановая ротация (см. §5). **Время:** ~25–30 мин, из них 10 — человек в GitHub UI.
**Радиус:** только CI-выкладка; сайт продолжает работать (deploy.sh идемпотентен и health-checked).

1. Человек генерирует пару **у себя** (не на прод):
   ```bash
   ssh-keygen -t ed25519 -C "systema-ci-deploy $(date +%d-%m-%Y)" -f ~/.ssh/id_ed25519_systema_ci_$(date +%Y%m) -N ''
   ```
2. Агент добавляет **публичную** часть в `.92` (append, права не ломать):
   ```bash
   ssh root@193.232.229.92 'cat >> /home/deploy/.ssh/authorized_keys' < ~/.ssh/id_ed25519_systema_ci_NEW.pub
   ssh root@193.232.229.92 'chown deploy:deploy /home/deploy/.ssh/authorized_keys; chmod 600 /home/deploy/.ssh/authorized_keys; ssh-keygen -lf /home/deploy/.ssh/authorized_keys'
   ```
   Overlap: старый ключ остаётся рабочим.
3. Проверка нового ключа (без выкладки):
   ```bash
   ssh -i ~/.ssh/id_ed25519_systema_ci_NEW -o BatchMode=yes deploy@<DEPLOY_HOST> 'id -un; sudo -n -l | grep -c deploy.sh'
   ```
   Ожидание: `deploy` и `2` (правило `/etc/sudoers.d/deploy-ci` не меняется — оно привязано к
   пользователю, не к ключу).
4. Человек обновляет GitHub → Settings → Environments → `production` → `DEPLOY_SSH_KEY`
   (значение — новый приватный ключ целиком). `DEPLOY_HOST`/`DEPLOY_USER` не трогаются.
5. Прогон `.github/workflows/deploy.yml` (`workflow_dispatch`) — успех = доказательство, что
   секрет принят. Прогон идемпотентен: если `main` уже выложен, deploy.sh завершится no-op-ветками.
6. Агент снимает старую строку из `authorized_keys` (точечно, по отпечатку, не «переписать файл»):
   ```bash
   ssh root@193.232.229.92 'ssh-keygen -lf /home/deploy/.ssh/authorized_keys'   # найти строку старого fp
   # удалить ровно одну строку со старым отпечатком, затем:
   ssh root@193.232.229.92 'ssh-keygen -lf /home/deploy/.ssh/authorized_keys'
   ```
7. Доказать отказ старого: `ssh -i <OLD> -o BatchMode=yes deploy@<DEPLOY_HOST> 'id -un'` →
   `Permission denied (publickey)`. Локальную копию старого приватного ключа уничтожить.

**Откат:** до шага 6 старый ключ жив → откат = вернуть прежнее значение `DEPLOY_SSH_KEY`.
После шага 6 откат = повторить шаги 1–5 со старым ключом.
**Evidence:** два `ssh-keygen -lf` (было/стало), транскрипт `id -un` новым ключом, URL прогона, отказ старого.

### 2.2. S5 — prod→GitHub pull key (read-only deploy key)

**Триггер:** компрометация `.92`/ключа, потеря ключа. По [docs/deploy.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/deploy.md)
плановая ротация не нужна (deploy key не истекает), но при компрометации — обязательна, и порядок
здесь обратный привычному: **сначала отозвать на GitHub, потом менять файл**, потому что прод
только тянет и «мёртвый» ключ не ломает ничего живого.
**Время:** ~15–20 мин. **Радиус:** прод перестаёт получать новый код (сайт жив; auto-deploy
фьюз сработает громко).

1. GitHub → Settings → Deploy keys → удалить `samskrte.ru prod — read-only deploy key` (id `161824208`).
2. На `.92` сгенерировать новую пару (рядом, не поверх):
   ```bash
   ssh root@193.232.229.92 'ssh-keygen -t ed25519 -N "" -C "samskrte-prod deploy key (ro) $(date +%d-%m-%Y)" -f /root/.ssh/id_ed25519_github_systema.new'
   ```
3. Человек добавляет `.new.pub` в GitHub → Deploy keys, **read-only ON**.
4. Проверка до подмены:
   ```bash
   ssh root@193.232.229.92 'GIT_SSH_COMMAND="ssh -i /root/.ssh/id_ed25519_github_systema.new -o IdentitiesOnly=yes" git ls-remote git@github.com:gasyoun/Systema-Sanscriticum.git | head -1'
   ```
5. Подмена файла (атомарно, старый — в `.old` до приёмки):
   ```bash
   ssh root@193.232.229.92 'cd /root/.ssh && mv id_ed25519_github_systema id_ed25519_github_systema.old && mv id_ed25519_github_systema.new id_ed25519_github_systema && mv id_ed25519_github_systema.new.pub id_ed25519_github_systema.pub && chmod 600 id_ed25519_github_systema'
   ```
   `Host github.com` в `/root/.ssh/config` уже указывает на это имя + `IdentitiesOnly yes` — конфиг не меняется.
6. Живая проверка: `git -C /var/www/html fetch --dry-run` (или дождаться ближайшего auto-deploy и
   увидеть `git pull` без 401) → удалить `.old`.
7. Evidence: `ssh-keygen -lf` нового ключа (= отпечаток в GitHub UI), строка `git ls-remote`/`fetch`.

**Откат:** `.old` лежит рядом до шага 6; вернуть `mv` обратно + восстановить deploy key в GitHub (тот же публичный ключ).

### 2.3. S6 — SFTP push key `restic-push` (сначала решение: ротировать или отозвать)

**Факт 07-12-2026:** ровно этот ключ авторизован на `.91`, но **живого писателя у него нет**:
часовой бэкап идёт в `rclone:gdrive:Backups/restic-estate`
(`/usr/local/sbin/systema-restic-run.sh`, sha `b4a39319…`; лог `lane=systema dest=gdrive … run_complete overall_rc=0`),
а `/srv/restic` на `.91` содержит только `msi` (22-10) и `status` — репозитория `/srv/restic/systema` там больше нет.
При этом **репозиторная копия** `ops/backup/systema-restic-run.sh` (sha `9d27a95d…`) всё ещё целится в
`sftp:restic-push@192.168.200.91:/systema` — док/код дрейф (F3). Не выполнять процедуру по репозиторной копии.

**Вариант A (рекомендуемый) — отозвать.** Ключ, которым никто не пользуется, — это стоячий креденшл.
1. На `.91` убрать строку `restic-push-92-to-91` из `/home/restic-push/.ssh/authorized_keys`
   (`restic-push` — `nologin` + chroot; правит root на `.91`).
2. На `.92` удалить `/root/.ssh/id_restic_push{,.pub}` и `Host 192.168.200.91` из `/root/.ssh/config`.
3. Проверить, что ничего не сломалось: `restic-backup.timer` следующий прогон зелёный
   (`tail -3 /var/log/restic-backup.log`), `systema-restic-s3-verify.sh` не вызывается (S3-нога и так `SKIP`).
**Вариант B — ротировать (если писатель появится).** Новую пару — на `.92`, публичную — в
`authorized_keys` на `.91`, затем `IdentityFile` в `Host 192.168.200.91`, живая проба:
`sftp put` OK / `sftp rm` → `Permission denied` (append-only `-P remove,rmdir` держится), затем снять старую строку.
**Время:** A — 10 мин, B — 20–30 мин. **Радиус:** ноль (потребителя нет) или только будущая SFTP-нога.

### 2.4. S7 — inter-host root key (`root@samskrtam50`) и S8 — личный ключ MG

1. Новая пара — на `.91` как root (`ssh-keygen -t ed25519 -f /root/.ssh/id_ed25519.new -N ''`).
2. Публичную — в `.92:/root/.ssh/authorized_keys` (append).
3. Проверка: `ssh -i /root/.ssh/id_ed25519.new root@192.168.200.92 'hostname'` → `samskrtam150`.
4. Подмена `id_ed25519` на `.91`, снятие старой строки на `.92`, отказ старого ключа.
5. S8 (личный ключ MG) ротирует **человек** у себя; агент только держит overlap в
   `authorized_keys` на `.91` и `.92` и снимает старую строку после подтверждения.

**Попутный аудит (обязателен в том же окне):** в `.91:/root/.ssh/authorized_keys` живёт
**RSA-4096 без комментария** (`SHA256:ypT7N98g1lCjMgyGtEHcuBMPxqvD7+IPx7GwzQQ1yXY`) — владелец не
задокументирован; история каталога показывает чужую активность ключей
(`removed_zkey_14-09.txt`, `authorized_keys.bak-crypto-14-09`, `authorized_keys.bak-azzfnloat-10-11`).
Пока владелец не подтверждён — ключ не трогать, но завести строку (F6). Также в
`.92:/root/.ssh/authorized_keys` есть `ssh-rsa`-строка без комментария — на современном OpenSSH
(RSA/SHA-1) она, скорее всего, уже неаутентифицирует; проверить и либо пометить, либо снять.

### 2.5. S1–S3 — сессия MadelineProto (`.madeline`)

Это **не ключ, а авторизация MTProto**: «ротация» = отозвать старую авторизацию в Telegram и
войти заново (новый `AUTH_KEY`). Пароля и срока у неё нет — поэтому в реестре долгоживущих
секретов она самая «вечная» и самая опасная при утечке: `safe.php` = полный доступ к аккаунту.

**Предусловия:** человек с телефоном аккаунта + код + 2FA; `TELEGRAM_SUPPORT_API_ID/HASH` на месте;
никто не держит `Cache::lock('madeline-session')`.

1. Baseline: `du -sh` каталога, mtime, строки `telegram_support_accounts` (07-12: `support` on,
   `telegram-business` on, `harvester` off, `rusamskrtam`/`marcisgasuns` off), `telegram-support:daemon --status`.
2. Остановить писателей и дождаться TTL замка (900 с) — **не сбивать**:
   `supervisorctl status | grep -i -E 'madeline|telegram'`, `pgrep -af 'session.madeline'`.
3. **Человек** отзывает сессию: Telegram → Settings → Devices → завершить сеанс аккаунта.
   С этого момента старый `safe.php` бесполезен даже при утечке.
4. Каталог увести в сторону (не удалять сразу, если не инцидент):
   `mv storage/app/telegram-support/session.madeline storage/app/telegram-support/session.madeline.rotated-$(date +%F)`
5. Вход: для дефолтной сессии — первый интерактивный прогон `php artisan telegram-support:sync`
   (телефон → код → 2FA в CLI); для именованного аккаунта — `php artisan telegram-support:login --account=<name>`.
   Коды читает человек; агенту они не передаются.
6. Приёмка: `php artisan telegram-support:sync --account=support` зелёный;
   `php artisan telegram-harvest:sync --peer=@samskrte --json` → `{"status":"ok",…,"failed":0}`;
   в `storage/logs/madelineproto.log` нет `AUTH_RESTART`/`session is busy`.
7. `.rotated` удалить (при подозрении на утечку — сразу; иначе через 14 дней).

**Гигиена в том же окне (без кода, chmod):** каталоги сессий сейчас **755**, `safe.php` — **644**
(читаемо любым локальным пользователем, включая `deploy`/`ivan`); привести к `750`/`640`, владелец —
тот, кто пишет (`www-data` для S1/S3; для S2 сейчас `root:root` — это осознанный выбор MG 16-09,
но права всё равно сузить). Заодно убрать артефакт `storage/app/telegram-support/session.madeline:`
(0 байт, `root`, 10-10 — след неудачного редиректа).

**Выполнено на живом проде 07-12-2026 (GTD-строка `Z7J`):** каталоги → `750`, файлы → `640`,
артефакт `session.madeline:` удалён. Снимки прав до/после —
`/root/backups/perm-snapshots/telegram-support-20261207-1154.before.txt` и `…-1155.after.txt`.
Контрольные пробы: `deploy`, `ivan` и `hermes` (группа `webteam`) получают `Permission denied` на
`safe.php` обеих живых сессий; владельцы (`www-data` для S1/S3, `root` для S2) читают.
**Измеренный предел chmod-only:** живые писатели перезаписывают `safe.php` с umask `0022` — через
~2 мин после `chmod` (запись 11:57:12) файл снова `644`, то есть `640` на файлах живых сессий не
удерживается. Каталоги `750` переживают перезапись и являются фактической границей доступа, поэтому
порядок «сначала каталоги» обязателен. Долгосрочное закрепление — `UMask=0027` у демона
(`systema-madeline-daemon.service` — управляемый файл, правится через `scripts/server_guards.conf`)
и тот же umask у CLI-писателей (cron/`schedule:run`); без этого один `chmod` ≠ «права сужены».

**Время:** 15–20 мин + до 15 мин ожидания замка. **Радиус:** поддержка/бизнес-лейн и harvest до
успешного релогина; остальные сессии (S2/S3) не затрагиваются.

### 2.6. S9 — SLI RSA (`MONEY_SLI_WEBHOOK_PRIVATE_KEY` / `TOCHKA_SLI_WEBHOOK_PUBLIC_KEY`)

**Особенность:** пара целиком наша. Приватным ключом мы подписываем синтетический вебхук,
публичным — проверяем его в `WebhookController::tryDecodeWithSliKey` (fallback **только** для
SLI-пробы; боевая подпись Точки не заменяется). Значит ротация **не требует координации с банком**
и не трогает реальные платежи — редкий случай, когда ротация дешёвая и безопасная.

**Сейчас (07-12-2026) заводить нечего: ключей в `.env` нет, флаги `MONEY_SLI_*` отсутствуют
(default `false`), cron-строки `money:sli-synthetic-pay` / `money:sli-hourly-reconcile` стоят и
делают no-op.** Поэтому первый проход — это **provisioning**, а не ротация; делать его имеет смысл
одновременно с вооружением флагов (DEPLOY_QUEUE H4672).

1. Сгенерировать пару **на `.92`** (ключ не покидает сервер):
   ```bash
   ssh root@193.232.229.92 'cd /root && openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out /root/.money-sli-key-$(date +%F).pem && chmod 600 /root/.money-sli-key-*.pem && openssl rsa -in /root/.money-sli-key-$(date +%F).pem -pubout'
   ```
2. Приватный — в `.env` одной строкой (переводы строк → `\n`, как ждёт конфиг):
   `MONEY_SLI_WEBHOOK_PRIVATE_KEY="<PEM целиком одной строкой: заголовок/тело/подвал ключа, переводы строк экранированы как \n>"`.
3. Публичный — в JWK-форме в `TOCHKA_SLI_WEBHOOK_PUBLIC_KEY` (собрать из `-pubout`; формат — как в
   [DEPLOY_QUEUE §H4672](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/DEPLOY_QUEUE.md)).
4. `php artisan config:cache` (обязательно: конфиг кэшируется), затем
   `php artisan money:sli-synthetic-pay --dry`, затем боевой прогон вручную и один автоматический
   по cron — оба зелёные (`payment.status===paid`, доступ выдан и снят).
5. Ротация в будущем = шаги 1–4 + перезапись обоих значений (старый публичный ключ удаляется сразу:
   overlap не нужен, потому что подписываем и проверяем мы сами).
**Время:** ~15 мин. **Радиус:** только SLI-проба; реальные платежи не затрагиваются.
