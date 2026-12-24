<?php

declare(strict_types=1);

namespace Tests\Feature\OpenLessonCards;

use App\Jobs\SendOpenLessonCardJob;
use App\Models\BotSubscriber;
use App\Models\Course;
use App\Models\MarketingSetting;
use App\Models\OpenLessonRsvp;
use App\Models\Schedule;
use App\Services\OpenLessonCards\OpenLessonCardSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InactiveCourseOpenLessonCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_course_open_lesson_does_not_send_the_zoom_link(): void
    {
        $this->enableCards();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 55]], 200)]);

        $schedule = $this->openLesson(active: false);
        OpenLessonRsvp::create([
            'schedule_id' => $schedule->id,
            'chat_id' => '555001',
            'going_at' => now(),
        ]);

        Queue::fake();
        $this->artisan('open-lessons:cards --stage=zoom')->assertSuccessful();
        Queue::assertNothingPushed();

        $outcome = app(OpenLessonCardSender::class)->sendZoom($schedule->fresh(), '555001');
        $this->assertSame(OpenLessonCardSender::SKIPPED, $outcome);
        Http::assertNothingSent();
        $this->assertNull(OpenLessonRsvp::query()->where('chat_id', '555001')->value('zoom_sent_at'));
    }

    public function test_active_course_open_lesson_still_queues_the_zoom_card(): void
    {
        $this->enableCards();
        $schedule = $this->openLesson(active: true);
        OpenLessonRsvp::create([
            'schedule_id' => $schedule->id,
            'chat_id' => '555001',
            'going_at' => now(),
        ]);

        Queue::fake();
        $this->artisan('open-lessons:cards --stage=zoom')->assertSuccessful();
        Queue::assertPushed(SendOpenLessonCardJob::class, 1);
    }

    public function test_open_lesson_without_a_course_still_queues_the_zoom_card(): void
    {
        $this->enableCards();
        $schedule = Schedule::create([
            'title' => 'Открытое занятие без курса',
            'start' => now()->addMinutes(10),
            'link' => 'https://zoom.example.test/j/open-no-course',
            'bot_card_enabled' => true,
        ]);
        OpenLessonRsvp::create([
            'schedule_id' => $schedule->id,
            'chat_id' => '555001',
            'going_at' => now(),
        ]);

        Queue::fake();
        $this->artisan('open-lessons:cards --stage=zoom')->assertSuccessful();
        Queue::assertPushed(SendOpenLessonCardJob::class, 1);
    }

    private function enableCards(): void
    {
        config([
            'features.open_lesson_cards' => true,
            'open_lesson_cards.test_chat_ids' => [],
            'open_lesson_cards.zoom_lead_minutes' => 30,
        ]);
        MarketingSetting::create(['tg_bot_username' => 'samskrte_bot', 'tg_bot_token' => 'MAGNET-TOKEN']);
        BotSubscriber::create(['chat_id' => '555001']);
    }

    private function openLesson(bool $active): Schedule
    {
        $course = Course::factory()->create([
            'is_active' => $active,
            'is_visible' => true,
        ]);

        return Schedule::create([
            'title' => 'Открытое занятие курса',
            'course_id' => $course->id,
            'start' => now()->addMinutes(10),
            'link' => 'https://zoom.example.test/j/archived-open-secret',
            'bot_card_enabled' => true,
        ]);
    }
}
