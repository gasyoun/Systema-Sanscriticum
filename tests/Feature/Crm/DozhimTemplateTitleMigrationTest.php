<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Бэкфилл темы письма на проде — единственное место, где правка реально доходит
 * до уже посеянных заготовок: MessageTemplateSeeder идемпотентен по title и
 * новое имя создало бы вторую заготовку с тем же dozhim_step.
 *
 * Пины: (1) три шага опознаются по dozhim_step, апселл — по категории и точному
 * title; (2) тело, отредактированное оператором, не затирается; (3) повторный
 * прогон не плодит строк; (4) down() возвращает отгруженные названия.
 */
class DozhimTemplateTitleMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_DAY0_BODY = "Намасте, {name}!\n\nВидим, что оформление курса «{course}» ещё не завершено оплатой. Если что-то не получилось — доступны разные способы оплаты, включая рассрочку. Продолжить оформление: {pay_link}";

    private const OLD_DAY3_BODY = "Намасте, {name}!\n\nЕсли вопрос в сумме — можно оформить курс «{course}» в рассрочку. А если остались сомнения или вопросы по программе — куратор с радостью ответит лично, просто напишите в этот же чат.\n\nОформить: {pay_link}";

    private function migration(): object
    {
        $migration = require database_path('migrations/2026_11_29_120000_rename_dozhim_template_titles_to_student_subjects.php');

        $this->assertIsObject($migration, 'миграция должна возвращать анонимный класс');

        return $migration;
    }

    private function seedShippedTemplates(?string $day3Body = null): void
    {
        MessageTemplate::create([
            'title' => 'Дожим · День 0 — способы оплаты',
            'body' => self::OLD_DAY0_BODY,
            'category' => MessageTemplate::CATEGORY_DOZHIM,
            'dozhim_step' => MessageTemplate::DOZHIM_STEP_DAY0,
            'is_active' => true,
        ]);
        MessageTemplate::create([
            'title' => 'Дожим · День 3 — рассрочка и куратор',
            'body' => $day3Body ?? self::OLD_DAY3_BODY,
            'category' => MessageTemplate::CATEGORY_DOZHIM,
            'dozhim_step' => MessageTemplate::DOZHIM_STEP_DAY3,
            'is_active' => true,
        ]);
        MessageTemplate::create([
            'title' => 'Дожим · День 7 — обратная связь',
            'body' => 'День 7',
            'category' => MessageTemplate::CATEGORY_DOZHIM,
            'dozhim_step' => MessageTemplate::DOZHIM_STEP_DAY7,
            'is_active' => true,
        ]);
        MessageTemplate::create([
            'title' => 'Дожим · апсейл смежного продукта',
            'body' => 'Апселл',
            'category' => MessageTemplate::CATEGORY_DOZHIM,
            'is_active' => true,
        ]);
    }

    private function titleOfStep(string $step): ?string
    {
        return MessageTemplate::query()->where('dozhim_step', $step)->value('title');
    }

    /** @test */
    public function renames_every_shipped_title_and_keeps_the_stage_identity(): void
    {
        $this->seedShippedTemplates();

        $this->migration()->up();

        $this->assertSame('Напоминание об оплате — {course}', $this->titleOfStep(MessageTemplate::DOZHIM_STEP_DAY0));
        $this->assertSame('Оплата по частям — {course}', $this->titleOfStep(MessageTemplate::DOZHIM_STEP_DAY3));
        $this->assertSame('Оплата пока не поступила — {course}', $this->titleOfStep(MessageTemplate::DOZHIM_STEP_DAY7));

        $upsell = MessageTemplate::query()->where('category', MessageTemplate::CATEGORY_DOZHIM)->whereNull('dozhim_step')->firstOrFail();
        $this->assertSame('Другие наши программы — {course}', $upsell->title);

        // Ровно те же четыре строки — правка имён, не размножение заготовок.
        $this->assertSame(4, MessageTemplate::query()->count());
    }

    /** @test */
    public function replaces_рассрочка_with_по_частям_in_the_shipped_bodies(): void
    {
        $this->seedShippedTemplates();

        $this->migration()->up();

        $day0 = MessageTemplate::query()->where('dozhim_step', MessageTemplate::DOZHIM_STEP_DAY0)->value('body');
        $day3 = MessageTemplate::query()->where('dozhim_step', MessageTemplate::DOZHIM_STEP_DAY3)->value('body');

        $this->assertStringContainsString('включая оплату по частям', $day0);
        $this->assertStringNotContainsString('рассрочк', $day0);
        $this->assertStringContainsString('оформить курс «{course}» по частям', $day3);
        $this->assertStringNotContainsString('рассрочк', $day3);
    }

    /** @test */
    public function never_overwrites_a_body_the_operator_edited(): void
    {
        $this->seedShippedTemplates(day3Body: 'Свой текст оператора про куратора.');

        $this->migration()->up();

        $day3 = MessageTemplate::query()->where('dozhim_step', MessageTemplate::DOZHIM_STEP_DAY3)->firstOrFail();

        $this->assertSame('Оплата по частям — {course}', $day3->title);
        $this->assertSame('Свой текст оператора про куратора.', $day3->body);
    }

    /** @test */
    public function second_run_is_a_no_op(): void
    {
        $this->seedShippedTemplates();
        $migration = $this->migration();

        $migration->up();
        $migration->up();

        $this->assertSame(4, MessageTemplate::query()->count());
        $this->assertSame('Оплата по частям — {course}', $this->titleOfStep(MessageTemplate::DOZHIM_STEP_DAY3));
    }

    /** @test */
    public function down_restores_the_shipped_titles(): void
    {
        $this->seedShippedTemplates();
        $migration = $this->migration();

        $migration->up();
        $migration->down();

        $this->assertSame('Дожим · День 3 — рассрочка и куратор', $this->titleOfStep(MessageTemplate::DOZHIM_STEP_DAY3));
        $this->assertStringContainsString('в рассрочку', (string) MessageTemplate::query()->where('dozhim_step', MessageTemplate::DOZHIM_STEP_DAY3)->value('body'));
    }
}
