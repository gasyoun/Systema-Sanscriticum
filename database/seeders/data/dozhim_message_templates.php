<?php

declare(strict_types=1);

use App\Models\MessageTemplate;

/**
 * Четыре заготовки дожим-дрипа (H2059, IMPLEMENTATION H-B п.3/5) из таблицы
 * NF-кейса: три несут dozhim_step и участвуют в авто-дрипе (day0/day3/day7 по
 * порядку), апселл шага не несёт — оператор отправляет его вручную.
 *
 * Вынесены из `MessageTemplateSeeder` как данные: тот
 * файл упёрся в token-size-gate (20 000 Б на файл), и любая новая строка в нём
 * требовала обхода гейта. Класс сидера остался один — `db:seed
 * --class=MessageTemplateSeeder` по-прежнему сеет всё.
 *
 * **title здесь — ТЕМА ПИСЬМА, которую читает ученик**: `DozhimDripDispatcher`
 * отдаёт её в `DebtorReminderMail` как subject (и рендерит `{course}`, так что
 * плейсхолдер в теме допустим). Поэтому в title — только форма тем денежных
 * писем §2.6 голосового контракта (`docs/VOICE_CONTRACT_MONEY_SURFACES_RU.md`):
 * «<факт> — {course}». Внутренние слова стадии («дожим», «день 3») живут в
 * `dozhim_step` и в подписях админки — в тему письма они не попадают
 * (MG 29-11-2026: «даже у меня волосы встают дыбом от получения таких писем»).
 *
 * @return list<array{title:string, body:string, category:string, dozhim_step?:string}>
 */
return [
    [
        'title' => 'Напоминание об оплате — {course}',
        'body' => "Намасте, {name}!\n\nВидим, что оформление курса «{course}» ещё не завершено оплатой. Если что-то не получилось — доступны разные способы оплаты, включая оплату по частям. Продолжить оформление: {pay_link}",
        'category' => MessageTemplate::CATEGORY_DOZHIM,
        'dozhim_step' => MessageTemplate::DOZHIM_STEP_DAY0,
    ],
    [
        'title' => 'Оплата по частям — {course}',
        'body' => "Намасте, {name}!\n\nЕсли вопрос в сумме — можно оформить курс «{course}» по частям. А если остались сомнения или вопросы по программе — куратор с радостью ответит лично, просто напишите в этот же чат.\n\nОформить: {pay_link}",
        'category' => MessageTemplate::CATEGORY_DOZHIM,
        'dozhim_step' => MessageTemplate::DOZHIM_STEP_DAY3,
    ],
    [
        'title' => 'Оплата пока не поступила — {course}',
        'body' => "Намасте, {name}!\n\nЗаметили, что оформление курса «{course}» пока не завершилось оплатой — расскажите, пожалуйста, что смутило или помешало? Это поможет нам сделать курс понятнее, а вам — быстрее принять решение.",
        'category' => MessageTemplate::CATEGORY_DOZHIM,
        'dozhim_step' => MessageTemplate::DOZHIM_STEP_DAY7,
    ],
    [
        'title' => 'Другие наши программы — {course}',
        'body' => "Намасте, {name}!\n\nПока раздумываете над курсом «{course}» — обратите внимание и на другие наши программы, которые часто берут вместе с ним. Расскажем подробнее, если интересно.\n\nЛичный кабинет: {pay_link}",
        'category' => MessageTemplate::CATEGORY_DOZHIM,
    ],
];
