# meta — RUNBOOK_SECRETS_ROTATION_07-12-2026.md

_Created: 07-12-2026 · Last updated: 07-12-2026_

- **Что это:** операторский ранбук ротации долгоживущих секретов прода (`.madeline`-сессии,
  ed25519 deploy/SFTP/root, SLI RSA) — инварианты, живой инвентарь, процедуры, приёмка, откат,
  каденция. Два файла: [часть 1](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_SECRETS_ROTATION_07-12-2026.md)
  (§0–§1, §3–§7) и [часть 2 — процедуры](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_SECRETS_ROTATION_PROCEDURES_07-12-2026.md)
  (§2.1–§2.6); разрез сделан по смысловой границе из-за token-size-gate (20 000 Б на файл).
- **Заказ:** пункт C внешнего security-прохода 07-12-2026. Код не меняется: только ключи,
  `.env`, строки БД, UI Telegram/GitHub и права файлов.
- **Источники фактов:** живые пробы 07-12-2026 — `.92` (`/root/.ssh`, `authorized_keys`,
  `systemd`, `restic-backup.log`, `telegram_support_accounts`, `.env` по именам ключей),
  `.91` (`/home/restic-push/.ssh`, `sshd_config.d/60-restic-append-only.conf`, `/srv/restic`),
  GitHub API (`deploy keys`, `environments/production/secrets`, прогоны `deploy.yml`);
  плюс [docs/deploy.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/deploy.md),
  [docs/RUNBOOK_USERBOT_SESSION_RECOVERY.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/RUNBOOK_USERBOT_SESSION_RECOVERY.md),
  [docs/telegram-userbot-inventory.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/telegram-userbot-inventory.md),
  `config/services.php`, `config/money_sli.php`, `config/features.php`.
- **Не является:** DR-доком бэкапов ([ops/migrate/RUNBOOK.md](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/ops/migrate/RUNBOOK.md)),
  ранбуком восстановления сессии (см. выше) и аудитом периметра ([AUDIT_EXTERNAL_PERIMETER_14-09-2026](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/docs/AUDIT_EXTERNAL_PERIMETER_14-09-2026.md)).
- **Секреты:** в документе нет ни одного приватного значения — только имена, отпечатки публичных
  ключей, режимы файлов и даты.
- **Устаревание:** инвентарь §1 снят 07-12-2026; при следующей ротации обновить таблицу, не
  переписывая процедуры.

_Гасунс_
