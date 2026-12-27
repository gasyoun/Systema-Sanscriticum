<?php

declare(strict_types=1);

namespace Tests\Feature\OpenLessonCards;

use App\Models\Course;
use App\Models\Schedule;
use App\Services\OpenLessonCards\OpenLessonOccasions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenLessonOccasionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_find_uses_a_valid_end_time_for_an_enabled_lesson(): void
    {
        Http::preventStrayRequests();
        $now = Carbon::parse('2031-02-01 12:00:00', 'Europe/Moscow');

        $this->travelTo($now, function () use ($now) {
            $course = Course::factory()->create();
            $occasions = app(OpenLessonOccasions::class);
            // Start/end offsets in minutes, bot card enabled, should be available.
            $cases = [
                'long lesson still ongoing' => [-180, 30, true, true],
                'short lesson already over' => [-90, -30, true, false],
                'no end within default window' => [-90, null, true, true],
                'no end outside default window' => [-121, null, true, false],
                'long lesson at its exact end' => [-180, 0, true, true],
                'invalid end uses default window' => [-90, -100, true, true],
                'future enabled lesson is available' => [20, 40, true, true],
                'disabled lesson remains unavailable' => [20, 40, false, false],
            ];

            foreach ($cases as $label => [$start, $end, $enabled, $allowed]) {
                $lesson = Schedule::create([
                    'title' => 'Синтетическое занятие',
                    'course_id' => $course->id,
                    'start' => $now->copy()->addMinutes($start),
                    'end' => $end === null ? null : $now->copy()->addMinutes($end),
                    'bot_card_enabled' => $enabled,
                ]);

                $found = $occasions->find($lesson->id);

                $this->assertSame($allowed ? $lesson->getKey() : null, $found?->getKey(), $label);
            }
        });
    }
}
