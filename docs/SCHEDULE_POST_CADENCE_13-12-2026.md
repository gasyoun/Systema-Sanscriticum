# Пост расписания в чатах групп: полное — раз в год, при изменении — следующие 4 (H8890)

_Created: 13-12-2026 · Last updated: 13-12-2026_

Рулинг MG 13-12-2026 (чат): «Не повторять каждую неделю. Полное — только раз
в год. Если что-то меняется — давать следующие 4, не полное. Во всех группах.»

Повод: пост расписания уходил в чат обучения целиком каждый раз, когда
расписание менялось, — а меняется оно почти каждую неделю (новая строка
занятия, перенос, правка даты). Для «Грамматики по Кочергиной гр.64» это
65 строк на каждое изменение.

## Правило

| Событие | Что уходит в чат группы |
|---|---|
| Первый пост группы (полного ещё не было) | полный: ритм, «Прошло занятий: N · последнее: …», все будущие занятия |
| Изменение расписания, с прошлого полного прошло меньше 365 дней | **следующие 4 занятия** (+ та же строка-статус) |
| Изменение расписания, прошло 365 дней и больше **и группа ещё идёт** | полный пост (годовое обновление) |
| Закончившаяся группа (нет будущих занятий) | **никогда** полный пост — зомби не воскрешаем (H8897, MG 13-12-2026) |
| Ручной прогон `courses:post-schedule {courseId}` | полный пост — явное действие человека, сбрасывает годовой счётчик |

Счётчик — на группу (поток), не на курс: у курса с двумя группами у каждой
свой чат и свой годовой отсчёт. Годовое обновление — привилегия идущего
потока: у закончившейся группы будущих занятий нет, и полный пост поднял бы
мёртвую ветку в чате (MG 13-12-2026: «зомби воскрешать не надо»).

## Где живёт

- [FullSchedulePost](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/FullSchedulePost.php) — `telegramHtml(?int $futureLimit)`; короткий вариант = `FullSchedulePost::NEXT_LESSONS` (4); `hasFutureLessons()` отвечает, идёт ли поток. Нумерация занятий остаётся абсолютной, прошедшее по-прежнему сворачивается в строку-статус.
- [SchedulePostSender](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Schedule/SchedulePostSender.php) — `modeForGroup()` выбирает вариант (`MODE_FULL` / `MODE_NEXT4`), `FULL_POST_INTERVAL_DAYS = 365`; отметка `schedule_posts.full_sent_at` — якорь годового счётчика. `text_hash`/`sent_at` остаются памятью последнего отправленного варианта: неизменённый текст не уходит повторно на вторые сутки.
- [PostCourseSchedule](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Console/Commands/PostCourseSchedule.php) — ручной вызов курса полный, `--due`-свип в auto-режиме.
- [ScheduleConfirmService](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/app/Services/Telegram/ScheduleConfirmService.php) — пилот подтверждения преподавателем показывает в личке и публикует в группу ОДИН И ТОТ ЖЕ вариант; хэш версии считается по полному тексту, чтобы смена варианта не выглядела новой версией расписания.
- Миграция [`2026_12_13_000000_add_full_sent_at_to_schedule_posts_table.php`](https://github.com/gasyoun/Systema-Sanscriticum/blob/main/database/migrations/2026_12_13_000000_add_full_sent_at_to_schedule_posts_table.php) — колонка + бэкфилл `full_sent_at = sent_at` для существующих строк (их последний текст БЫЛ полным постом), иначе в день выката каждая группа получила бы немедленный полный повтор.

## Что НЕ меняется

- Витрины: `/raspisanie`, виджет, страница курса, hero-schedule — там расписание
  живёт целиком и кликабельно, это не чат.
- `text()` (превью в админке и `--dry`) — полный текст.
- Ответы в личке студенту (`student-schedule-help`): это адресный ответ на
  вопрос, а не пост в группу.

## Проверки

```bash
php -d memory_limit=-1 vendor/bin/phpunit --filter \
  'FullSchedulePostTest|SchedulePostSenderTest|PostCourseScheduleCommandTest|ScheduleConfirmTest'
```

13-12-2026: 48 тестов, 209 assertions — зелёные. Pint чист.

_к.ф.н. М.Ю. Гасунс_
