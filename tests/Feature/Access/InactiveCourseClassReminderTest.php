<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Jobs\SendMessengerAlerts;
use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InactiveCourseClassReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_course_does_not_send_class_reminders_or_group_links(): void
    {
        Queue::fake();
        $this->enableReminders();
        [$course, $schedule] = $this->courseClass(active: false);

        $this->artisan('zapisi:remind-classes')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertNull($schedule->fresh()->zapisi_reminded_at);

        $this->artisan('classes:post-group-link')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertNull($schedule->fresh()->group_link_posted_at);

        Bus::fake();
        $this->artisan('classes:remind-upcoming')->assertSuccessful();
        Bus::assertNotDispatched(SendMessengerAlerts::class);
        $this->assertNull($schedule->fresh()->reminded_at);
        $this->assertFalse($course->fresh()->is_active);
    }

    public function test_active_course_still_posts_the_group_reminder(): void
    {
        Queue::fake();
        $this->enableReminders();
        [, $schedule] = $this->courseClass(active: true);

        $this->artisan('zapisi:remind-classes')->assertSuccessful();

        $text = Queue::pushed(SendZapisiBotMessageJob::class)->sole()->text;
        $this->assertStringContainsString('active-reminder-secret', $text);
        $this->assertNotNull($schedule->fresh()->zapisi_reminded_at);
    }

    private function enableReminders(): void
    {
        config([
            'features.telegram_zapisi_bot' => true,
            'features.class_link_autopost' => true,
        ]);
        MarketingSetting::create([
            'zapisi_reminder_lead_minutes' => 60,
            'class_link_autopost_enabled' => true,
            'class_link_autopost_lead_minutes' => 15,
            'class_reminders_enabled' => true,
            'class_reminder_lead_minutes' => 60,
            'dm_suppressed_when_group_chat' => false,
        ]);
    }

    /**
     * @return array{0: Course, 1: Schedule}
     */
    private function courseClass(bool $active): array
    {
        $course = Course::factory()->create([
            'is_active' => $active,
            'is_visible' => true,
        ]);
        $group = Group::create([
            'name' => 'Поток напоминаний',
            'telegram_chat_id' => '-100555',
            'status' => Group::STATUS_ACTIVE,
        ]);
        $course->groups()->attach($group);
        $student = User::factory()->create(['telegram_id' => 4242]);
        $group->users()->attach($student->id);

        $schedule = Schedule::create([
            'title' => 'Занятие курса',
            'course_id' => $course->id,
            'group_id' => $group->id,
            'start' => now()->addMinutes(10),
            'link' => $active
                ? 'https://zoom.example.test/j/active-reminder-secret'
                : 'https://zoom.example.test/j/archived-reminder-secret',
        ]);

        return [$course, $schedule];
    }
}
