<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `message_templates.title` — не внутренняя подпись, а ТЕМА письма, которую
 * читает ученик: `DozhimDripDispatcher::send()` отдаёт её в
 * `DebtorReminderMail` как subject. Заготовки дожим-дрипа сеялись
 * техническими названиями («Дожим · День 3 — рассрочка и куратор»), и ученик
 * получал письмо с рабочим термином в теме (MG 29-11-2026). Тема переведена в
 * форму §2.6 голосового контракта: «<факт> — {course}».
 *
 * Правка адресная, а не «перезалить сидер»: MessageTemplateSeeder идемпотентен
 * по title, поэтому новое имя создало бы ВТОРУЮ заготовку с тем же dozhim_step —
 * и дрип выбирал бы из двух (first()) с неопределённым порядком.
 *
 * Каждая строка обновляется только если текст все ещё совпадает с отгруженным
 * дефолтом: ручная правка оператора в админке не затирается (её видно по
 * MessageTemplateAudit).
 */
return new class extends Migration
{
    /**
     * @var list<array{step:string, old_title:string, new_title:string, old_body?:string, new_body?:string}>
     */
    private const RENAMES = [
        [
            'step' => 'day0',
            'old_title' => 'Дожим · День 0 — способы оплаты',
            'new_title' => 'Напоминание об оплате — {course}',
            'old_body' => "Намасте, {name}!\n\nВидим, что оформление курса «{course}» ещё не завершено оплатой. Если что-то не получилось — доступны разные способы оплаты, включая рассрочку. Продолжить оформление: {pay_link}",
            'new_body' => "Намасте, {name}!\n\nВидим, что оформление курса «{course}» ещё не завершено оплатой. Если что-то не получилось — доступны разные способы оплаты, включая оплату по частям. Продолжить оформление: {pay_link}",
        ],
        [
            'step' => 'day3',
            'old_title' => 'Дожим · День 3 — рассрочка и куратор',
            'new_title' => 'Оплата по частям — {course}',
            'old_body' => "Намасте, {name}!\n\nЕсли вопрос в сумме — можно оформить курс «{course}» в рассрочку. А если остались сомнения или вопросы по программе — куратор с радостью ответит лично, просто напишите в этот же чат.\n\nОформить: {pay_link}",
            'new_body' => "Намасте, {name}!\n\nЕсли вопрос в сумме — можно оформить курс «{course}» по частям. А если остались сомнения или вопросы по программе — куратор с радостью ответит лично, просто напишите в этот же чат.\n\nОформить: {pay_link}",
        ],
        [
            'step' => 'day7',
            'old_title' => 'Дожим · День 7 — обратная связь',
            'new_title' => 'Оплата пока не поступила — {course}',
        ],
    ];

    /** Апселл живёт без dozhim_step — его опознаём по категории и точному title. */
    private const UPSELL = [
        'old_title' => 'Дожим · апсейл смежного продукта',
        'new_title' => 'Другие наши программы — {course}',
    ];

    public function up(): void
    {
        foreach (self::RENAMES as $rename) {
            $query = DB::table('message_templates')
                ->where('dozhim_step', $rename['step'])
                ->where('title', $rename['old_title']);

            $values = ['title' => $rename['new_title'], 'updated_at' => now()];

            if (isset($rename['old_body'], $rename['new_body'])) {
                // Тело правим отдельным запросом и только при точном совпадении
                // с дефолтом — иначе молча переписали бы текст оператора.
                DB::table('message_templates')
                    ->where('dozhim_step', $rename['step'])
                    ->where('body', $rename['old_body'])
                    ->update(['body' => $rename['new_body'], 'updated_at' => now()]);
            }

            $query->update($values);
        }

        DB::table('message_templates')
            ->where('category', 'dozhim')
            ->whereNull('dozhim_step')
            ->where('title', self::UPSELL['old_title'])
            ->update(['title' => self::UPSELL['new_title'], 'updated_at' => now()]);
    }

    public function down(): void
    {
        foreach (self::RENAMES as $rename) {
            DB::table('message_templates')
                ->where('dozhim_step', $rename['step'])
                ->where('title', $rename['new_title'])
                ->update(['title' => $rename['old_title'], 'updated_at' => now()]);

            if (isset($rename['old_body'], $rename['new_body'])) {
                DB::table('message_templates')
                    ->where('dozhim_step', $rename['step'])
                    ->where('body', $rename['new_body'])
                    ->update(['body' => $rename['old_body'], 'updated_at' => now()]);
            }
        }

        DB::table('message_templates')
            ->where('category', 'dozhim')
            ->whereNull('dozhim_step')
            ->where('title', self::UPSELL['new_title'])
            ->update(['title' => self::UPSELL['old_title'], 'updated_at' => now()]);
    }
};
