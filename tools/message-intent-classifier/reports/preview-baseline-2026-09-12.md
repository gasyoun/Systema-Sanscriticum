# Wave-1 baseline: offline classification of frozen corpora

_Generated: 2026-09-12 · rules/v1 frozen seed · deterministic, no LLM_

Gate (plan decision #15): precision >= 0.93 per category at n_gold >= 30.
Categories with n_gold < 30 are marked **insufficient-evidence** and are
**never auto-reply eligible**, regardless of their measured precision.

| corpus | records | results |
|---|---|---|
| eval | 157573 | `/tmp/mic_masked/results/eval.jsonl` |

## Corpus `eval`

| plane | records | coverage |
|---|---|---|
| topic | 157573 | 27.3% |
| objection | 157573 | 7.0% |
| intent | 157573 | 15.5% |
| meta | 157573 | 4.0% |

### topic · coverage 27.3%

| category | n_pred | n_gold | precision | recall | f1 | verdict |
|---|---|---|---|---|---|---|
| access_login | 654 | 0 | - | - | - | insufficient-evidence |
| certificate | 464 | 0 | - | - | - | insufficient-evidence |
| homework_progress | 361 | 0 | - | - | - | insufficient-evidence |
| materials_content | 1424 | 0 | - | - | - | insufficient-evidence |
| membership_club | 43 | 0 | - | - | - | insufficient-evidence |
| payment_billing | 20039 | 0 | - | - | - | insufficient-evidence |
| recording_access | 9345 | 0 | - | - | - | insufficient-evidence |
| schedule | 1897 | 0 | - | - | - | insufficient-evidence |
| tech_issue | 524 | 0 | - | - | - | insufficient-evidence |
| zoom_link | 8215 | 0 | - | - | - | insufficient-evidence |

### objection · coverage 7.0%

| category | n_pred | n_gold | precision | recall | f1 | verdict |
|---|---|---|---|---|---|---|
| b10_trust | 23 | 0 | - | - | - | insufficient-evidence |
| b11_what_next | 148 | 0 | - | - | - | insufficient-evidence |
| b1_time | 1523 | 0 | - | - | - | insufficient-evidence |
| b2_price | 2026 | 0 | - | - | - | insufficient-evidence |
| b3_self_doubt | 575 | 0 | - | - | - | insufficient-evidence |
| b4_purpose | 21 | 0 | - | - | - | insufficient-evidence |
| b5_course_fit | 212 | 0 | - | - | - | insufficient-evidence |
| b6_start_date | 3237 | 0 | - | - | - | insufficient-evidence |
| b7_logistics | 56 | 0 | - | - | - | insufficient-evidence |
| b8_payment_mechanics | 2179 | 0 | - | - | - | insufficient-evidence |
| b9_risk_trial | 969 | 0 | - | - | - | insufficient-evidence |

### intent · coverage 15.5%

| category | n_pred | n_gold | precision | recall | f1 | verdict |
|---|---|---|---|---|---|---|
| buy_signal | 817 | 0 | - | - | - | insufficient-evidence |
| catalog_browse | 123 | 0 | - | - | - | insufficient-evidence |
| complaint | 15 | 0 | - | - | - | insufficient-evidence |
| help_menu | 16 | 0 | - | - | - | insufficient-evidence |
| learn_start | 286 | 0 | - | - | - | insufficient-evidence |
| price_query | 4744 | 0 | - | - | - | insufficient-evidence |
| schedule_query | 1595 | 0 | - | - | - | insufficient-evidence |
| spam_noise | 15725 | 0 | - | - | - | insufficient-evidence |
| trial_request | 1106 | 0 | - | - | - | insufficient-evidence |

### meta · coverage 4.0%

| category | n_pred | n_gold | precision | recall | f1 | verdict |
|---|---|---|---|---|---|---|
| human_trigger | 4686 | 0 | - | - | - | insufficient-evidence |
| new_contact | 381 | 0 | - | - | - | insufficient-evidence |
| sanskrit_term | 176 | 0 | - | - | - | insufficient-evidence |
| urgent | 1120 | 0 | - | - | - | insufficient-evidence |

### Uncategorized top-50 of 93186

- `1000042645:1` Здравствуйте, как можно попасть на курс? Спасибо
- `1000042645:2` Намо намах!
- `1000042645:3` Из какого Вы города?
- `1000042645:4` Курган
- `1000042645:6` Добрый день, Ирина! Позвольте поинтересоваться, где Вы увидели анонс про курс "Йога-сутры"?
- `1000042645:7` Добрый день, Ирина! Скажите, остались ли у вас вопросы или сомнения по поводу курса "Йога-сутры"?
- `1000338774:1` Парибок
- `1000338774:2` Намо намах!
- `1000338774:3` 💖💫  Подскажите, Вы из какого города?
- `1000338774:4` Из Костомукши
- `1000338774:7` 💖💫 Вот здесь можно узнать подробнее о пройденных темах курса [URL]
- `1000338774:8` 💖💫 А вот здесь посмотреть фрагменты занятий [URL]
- `1001083223:1` Добрый день 🙏
- `1001083223:2` Намо намах!
- `1001083223:4` Гита
- `1001083223:5` 🪐 Елена, скажите, пожалуйста, из какого Вы города?
- `1001083223:6` Я живу в Италии, недалеко от Перуджи, в горах, в лесу, 15 до ближайших услуг
- `1001083223:9` Нет, не достаточно, у меня проблемы с оллатой на Россию..
- `1001083223:10` 🍀 Paypal вам также недоступен?
- `1001083223:11` У меня нет paypal
- `1001083223:13` Хорошо, я поспрашиваю у знакомых
- `1001123234:2` Доброе утро, Александра! Из какого города будете?
- `1001123234:3` Из Дели, Индия
- `1001123234:4` Из Индия сегодня?
- `1001123234:5` увидела новость в паблике "Индийский дневник"
- `1001123234:6` Аа, давно как в Дели?
- `1001123234:7` в Дели несколько месяцев
- `1001123234:8` места на открытый урок ограничены?
- `1001123234:9` пока Вы влезаете ))
- `1001123234:11` Добро пожаловать в предгруппу по аюрведе: [URL]
- `1001123234:12` благодарю 🙏
- `1001123234:14` ⚜️Добрый день, уважаемая Александра! У нас с сентября планируется запуск новых курсов по санскриту. Интересно ли вам?🍀
- `1002802033:2` Добрый вечер! Из какого города будете?
- `1002802033:3` Из Нижнекамска, Татарстан
- `1002802033:4` Добро пожаловать [URL]
- `1002802033:6` ⚜️Добрый день, уважаемая Гульнара! У нас с сентября планируется запуск новых курсов по санскриту. Интересно ли вам?🍀
- `100525062:1` Добрый день! А как можно записаться на онлайн-курс «Йога сутры» с А.В. Парибком?
- `100525062:2` Намо намах!
- `100525062:3` Добрый день, подскажите, пожалуйста, из какого Вы города?
- `100525062:4` Из Москвы
- `100525062:6` Спасибо большое 🙏
- `100525062:7` и, если смею уточнить, где увидели анонс?
- `100525062:8` Я увидела в инстаграмме у Игоря Пантюшева анонс
- `100525062:9` Что из книг Парибка читали? Какие плейлисты его видео уже смотрели?
- `100525062:11` Добрый день, Инна! Скажите, остались ли у вас вопросы или сомнения по поводу курса "Йога-сутры"?
- `100525062:14` 💖 Здравствуйте, уважаемая Инна. Поясните, пожалуйста, Вы идёте на курс "Йога-сутр"?💫
- `100525062:16` Планируем, а пока samskrtam.ru/t
- `100525062:18` 🧚‍♀️🪐🌞🪬 Добрый вечер, Инна! Завтра  утром будет зачет по рецитации гимна Шиве 🙏 Хотите ли послушать, как проходит отрабо
- `100525062:20` Спасибо 🙏
- `100525062:23` Спасибо за информацию 🙏

## Gate summary

The frozen masked snapshots carry no gold labels (mask_corpus.py emits
raw dialogs only), so precision columns are empty by construction:
this baseline publishes **coverage + categorized volume** only. The
0.93 per-category precision gate becomes decidable once a labeled eval
slice exists (ClassifierPrecisionTest-style fixture); until then every
category stays **insufficient-evidence → never auto-reply eligible**.

No category measured below-gate at n_gold >= 30.
