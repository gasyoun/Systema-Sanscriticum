<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ScheduleLabel;
use PHPUnit\Framework\TestCase;

final class ScheduleLabelUnicodeNameTest extends TestCase
{
    public function test_unicode_boundary_whitespace_does_not_change_name_word_count(): void
    {
        $this->assertSame(
            'Имя Отчество Фамилия',
            ScheduleLabel::teacherDisplay("\u{00A0}Фамилия\u{202F}Имя Отчество\u{00A0}"),
        );
        $this->assertSame(
            'Имя Фамилия',
            ScheduleLabel::teacherDisplay("\u{00A0}Имя Фамилия\u{202F}"),
        );
        $this->assertSame('Имя', ScheduleLabel::teacherDisplay("\u{00A0}Имя\u{202F}"));
        $this->assertSame('', ScheduleLabel::teacherDisplay("\u{00A0}\u{202F}\t"));
    }

    public function test_ordinary_and_multipart_names_keep_the_existing_ordering_rules(): void
    {
        $this->assertSame('', ScheduleLabel::teacherDisplay(''));
        $this->assertSame('Имя', ScheduleLabel::teacherDisplay('  Имя  '));
        $this->assertSame('Имя  Фамилия', ScheduleLabel::teacherDisplay('  Имя  Фамилия  '));
        $this->assertSame('Имя Отчество Фамилия', ScheduleLabel::teacherDisplay('Фамилия  Имя  Отчество'));
        $this->assertSame('Имя Второе Отчество Фамилия', ScheduleLabel::teacherDisplay('Фамилия Имя Второе Отчество'));
        $this->assertSame('Имя Второе Отчество Фамилия', ScheduleLabel::teacherDisplay("\u{202F}Фамилия Имя Второе Отчество\u{00A0}"));
    }
}
