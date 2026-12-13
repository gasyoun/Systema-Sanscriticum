---
metadoc: SCHEDULE_POST_CADENCE_13-12-2026.md
Created: 13-12-2026
Last updated: 13-12-2026
genre: policy
owner: DeepSeek (ollama-cloud/deepseek-v4.1-flash:1017)
---

_Created: 13-12-2026 · Last updated: 13-12-2026_

Политика постов расписания в чатах обучения групп (H8890, рулинг MG
13-12-2026): полное расписание — не чаще раза в 365 дней на группу, при любом
изменении — только следующие 4 занятия; ручной прогон курса остаётся полным.

Потребители: [app/Services/Schedule/SchedulePostSender.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/SchedulePostSender.php) (выбор варианта + `schedule_posts.full_sent_at`), [app/Services/Schedule/FullSchedulePost.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/FullSchedulePost.php) (`telegramHtml($futureLimit)`, `NEXT_LESSONS`), [app/Console/Commands/PostCourseSchedule.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Console/Commands/PostCourseSchedule.php) (ручной полный / `--due` auto), [app/Services/Telegram/ScheduleConfirmService.php](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Telegram/ScheduleConfirmService.php) (черновик и публикация — один вариант). Не меняет витрины (`/raspisanie`, виджет, страница курса) и `text()`.

История ревизий: 13-12-2026 H8890 — создание (правило, точки кода, миграция
`full_sent_at`, тесты 47/47); 13-12-2026 H8897 — годовое обновление только для
идущей группы (`hasFutureLessons()`); 13-12-2026 H8903 — закончившийся поток не
получает постов вовсе, чат кормит только живой поток, тесты 49/49.

_к.ф.н. М.Ю. Гасунс_
