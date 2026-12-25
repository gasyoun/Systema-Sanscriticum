<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Services\Schedule\TextbookScale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TextbookProjectionSessionCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekly_forecast_counts_two_separate_classes_on_one_day_not_four_textbook_units(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00', 'Europe/Moscow'));
        Http::fake();
        Queue::fake();
        config(['features.weekly_finish_report' => true]);

        $course = Course::factory()->create(['title' => 'Кочергина: тестовый поток', 'is_active' => true, 'is_visible' => true]);
        $group = Group::factory()->create();
        $course->groups()->attach($group);
        foreach ([
            9 => 'Кочергина 33 (читка), Кочергина 34 (читка)',
            18 => 'Кочергина 35 (читка), Кочергина 36 (читка)',
        ] as $hour => $title) {
            $start = now()->subDay()->setTime($hour, 0);
            Schedule::create(['course_id' => $course->id, 'group_id' => $group->id, 'title' => $title, 'start' => $start, 'end' => $start->copy()->addHour()]);
            Lesson::create(['course_id' => $course->id, 'group_id' => $group->id, 'title' => $title, 'lesson_date' => $start]);
        }
        Schedule::create(['course_id' => $course->id, 'group_id' => $group->id, 'title' => 'Следующее занятие', 'start' => now()->addWeek()]);

        $this->assertSame(0, Artisan::call('care:weekly-finish', ['--dry-run' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('Канва: Урок 36/40', $output);
        $this->assertStringContainsString('до конца ≈ 2 наших занятий', $output);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_recent_window_counts_each_record_once_and_preserves_individual_unit_weights(): void
    {
        $lessons = static function (): \Generator {
            foreach ([
                'Кочергина 15 (читка)',
                'Кочергина 35 (читка), Кочергина 33 (читка)',
                'Кочергина 35 (проверка), Кочергина 36 (читка), Кочергина 36 (проверка)',
                'Кочергина 35 (читка)',
                'Бюлер 36 (читка)',
            ] as $title) {
                yield (object) ['title' => $title];
            }
        };

        $this->assertSame([15 => 1, 33 => 1, 35 => 3, 36 => 1], TextbookScale::lessonWeights($lessons()));
        $projection = TextbookScale::projection($lessons(), 36, 40, 'kochergina', 2);
        $this->assertSame(2, $projection['recent_lessons']);
        $this->assertSame(3, $projection['recent_sessions']);
        $this->assertSame(6, $projection['projection_sessions']);
    }
}
