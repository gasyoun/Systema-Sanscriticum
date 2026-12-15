# Кабинет-бот: tg-fanout признан штатным вебхуком, реестр больше не зовёт его «починить»

`telegram:webhooks` показывал @samskrtamru_bot как расхождение: реестр ждал
прямой `https://103.112.71.201/api/telegram/webhook`, а бот с 10-12 смотрит в
`https://147.189.174.159:8443/tg91/webhook/c23daadb-…/webhook`. Это не
случайный перекат n8n: адрес ведёт в tg-fanout, который раздаёт один вебхук
двум потребителям — Laravel и n8n-воркфлоу «БОТ ТУКАН USERs» (карточка
согласия на обработку ПД + policy_accepted в Google Sheets). Прямой URL без
fanout остановил бы карточку согласия.

**Что сделано.** Необязательный `TELEGRAM_CABINET_WEBHOOK_URL` (config
`services.telegram.cabinet_webhook_url`). Если задан: реестр считает его
эталоном кабинет-бота, а `telegram:webhooks --set` больше не перезаписывает
его прямым адресом (и не запускает войну 429/флипов). Владелец адреса —
`/opt/n8n/tg-webhook-guard-check.sh` на .91, он и держит fanout. Прод:
`TELEGRAM_CABINET_WEBHOOK_URL=<tg-fanout URL>` + `config:cache`.

Проверки: `SyncTelegramWebhooksTest` +1 (fanout URL принимается как
эталон, `--set --only=cabinet` не шлёт setWebhook).
