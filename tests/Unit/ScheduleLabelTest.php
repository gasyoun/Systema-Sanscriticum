<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ScheduleLabel;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MG 28-09-2026: единое оформление подписей на /raspisanie.
 */
class ScheduleLabelTest extends TestCase
{
    #[Test]
    public function strips_current_year_but_keeps_other_years(): void
    {
        $this->assertSame(
            'Йога-сутры Патанджали, вт 15:00',
            ScheduleLabel::displayTitle('Йога-сутры Патанджали, вторник 15:00 (2026)', 2026)
        );
        $this->assertSame(
            'Грамматика хинди №5, вт (2025)',
            ScheduleLabel::displayTitle('Грамматика хинди гр. 5, вторник (2025)', 2026)
        );
        $this->assertSame(
            'Избранные главы из Бхагавадгиты 4 цикл (2025-2026)',
            ScheduleLabel::displayTitle('Избранные главы из Бхагавадгиты 4 цикл (2025-2026)', 2026)
        );
    }

    #[Test]
    public function names_grammar_subject_and_number(): void
    {
        $this->assertSame(
            'Грамматика санскрита по Кочергиной №61',
            ScheduleLabel::displayTitle('Грамматика по Кочергиной гр.61', 2026)
        );
        $this->assertSame(
            'Грамматика санскрита по Бюллеру №27',
            ScheduleLabel::displayTitle('Грамматика по Бюллеру гр.27', 2026)
        );
        $this->assertSame(
            'Грамматика хинди №1, ср 8:00',
            ScheduleLabel::displayTitle('Грамматика хинди гр. 1, среда 8:00 (2026)', 2026)
        );
    }

    #[Test]
    public function abbreviates_weekdays(): void
    {
        $this->assertSame(
            'Что-то, вс 10:00',
            ScheduleLabel::displayTitle('Что-то, воскресенье 10:00 (2026)', 2026)
        );
    }

    public function test_wednesday_is_only_abbreviated_in_a_timed_schedule_suffix(): void
    {
        $this->assertSame(
            'Городская среда',
            ScheduleLabel::displayTitle('Городская среда', 2026),
        );
        $this->assertSame(
            'Курс «среда обитания»',
            ScheduleLabel::displayTitle('Курс «среда обитания»', 2026),
        );
        $this->assertSame(
            'Среда обитания: вводный курс, ср в 8:00',
            ScheduleLabel::displayTitle('Среда обитания: вводный курс, среда в 8:00', 2026),
        );
        $this->assertSame(
            'Городская среда 18:00',
            ScheduleLabel::displayTitle('Городская среда 18:00', 2026),
        );
        $this->assertSame(
            'Курс (ср, 08:00)',
            ScheduleLabel::displayTitle('Курс (СРЕДА, 08:00)', 2026),
        );
    }

    #[Test]
    public function reorders_teacher_name(): void
    {
        $this->assertSame(
            'Эдгар Зигфридович Лейтан',
            ScheduleLabel::teacherDisplay('Лейтан Эдгар Зигфридович')
        );
        $this->assertSame(
            'Марцис Юрьевич Гасунс',
            ScheduleLabel::teacherDisplay('Гасунс Марцис Юрьевич')
        );
        $this->assertSame('Санка Уша', ScheduleLabel::teacherDisplay('Санка Уша'));
        $this->assertSame('Уша Санка', ScheduleLabel::teacherDisplay('Уша Санка'));
        $this->assertSame('Платон', ScheduleLabel::teacherDisplay('Платон'));
    }

    #[Test]
    public function builds_next_and_progress_labels(): void
    {
        $next = Carbon::parse('2026-10-05 20:00'); // понедельник, 41-я неделя

        $this->assertSame('пн 20:00', ScheduleLabel::nextLabel($next));
        $this->assertSame('сейчас 6-е (нед. 41)', ScheduleLabel::progressLabel(5, $next));
        $this->assertSame('сейчас 1-е (нед. 41)', ScheduleLabel::progressLabel(0, $next));
        $this->assertNull(ScheduleLabel::nextLabel(null));
        $this->assertNull(ScheduleLabel::progressLabel(5, null));
    }

    public function test_next_label_keeps_the_sunday_weekday(): void
    {
        $next = Carbon::parse('2030-01-06 07:05:00', 'Europe/Moscow');

        $this->assertSame('вс 07:05', ScheduleLabel::nextLabel($next));
    }
}
