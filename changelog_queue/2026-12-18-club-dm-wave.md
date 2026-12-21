# Письма о клубе по подписке из @rusamskrtam — `club:dm-wave`

Добавлена разовая управляемая волна писем о подписке на кабинет
(«Шикша» / «Арий») из личного аккаунта `@rusamskrtam`.

**Что сделано.**
- `App\Services\ClubDmWave` собирает когорту по оплатам за 6 месяцев:
  положительный платеж за курс (кроме курса-членства), согласие
  `wants_messenger_announcements`, отсутствие служебного аккаунта и
  действующей платной подписки, личный чат с входящим сообщением в аккаунт.
  `--prepare` пишет утверждаемую `cohort.csv` и `excluded.csv` с причинами,
  `--apply` ставит pending-исходящие в support-очередь.
- `SupportReplyService::queueAutomatedDmToChat()` — отправка в конкретный
  утвержденный чат с явным аккаунтом: поддержка не может выбрать группу или
  Telegram Business вместо личного диалога. Доставку делает
  `telegram-support:sync`; флаг `CLUB_DM_WAVE_ENABLED` выключен по умолчанию.
- Текст: `config/club_dm.php` (`CLUB_DM_WAVE_TEMPLATE`), цены `{price_club}` /
  `{price_top}` — из активных тарифов курса `club`, персонализация —
  `users.greetingName()`, ссылка — `/klub`. Журнал постановок и защита от
  дублей — `state.json`; статус — `club:dm-wave --status`.
- Часовой слот `club-dm-wave` регистрируется только при включенном флаге.
- ENV-инвентарь регенерирован (`CLUB_DM_WAVE_*`).

Проверки: `ClubDmWaveTest` 10 passed (58 assertions); Pint clean.
Флаг OFF, рассылка не запускалась. Тексты и порядок включения —
[CLUB_DM_WAVE_2026-12-18.md](CLUB_DM_WAVE_2026-12-18.md).
