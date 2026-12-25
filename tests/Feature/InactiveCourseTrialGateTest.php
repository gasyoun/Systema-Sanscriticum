<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Schedule;
use App\Support\TrialBookToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class InactiveCourseTrialGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'features.crm_trial_widget_public' => true,
            'features.crm_trial_booking' => true,
        ]);
    }

    public function test_archived_visible_course_is_absent_from_feed_and_cannot_be_booked(): void
    {
        $made = $this->makeTrial('Архивный видимый', 'archived-visible', visible: true, active: false);

        $this->getJson('/api/public/schedule')
            ->assertOk()
            ->assertJsonMissing(['slug' => 'archived-visible']);

        $this->postJson('/api/public/schedule/book', [
            'book_token' => TrialBookToken::for((int) $made['schedule']->id),
            'email' => 'archived-trial@example.test',
            'name' => 'Гость',
        ])->assertStatus(422)->assertJsonValidationErrors('book_token');

        $this->assertSame(0, Deal::query()->count());
        $this->assertSame(0, Lead::query()->count());
    }

    public function test_hidden_active_course_cannot_be_booked_with_a_direct_token(): void
    {
        $made = $this->makeTrial('Скрытый активный', 'hidden-active', visible: false, active: true);

        $this->getJson('/api/public/schedule')
            ->assertOk()
            ->assertJsonMissing(['slug' => 'hidden-active']);

        $this->postJson('/api/public/schedule/book', [
            'book_token' => TrialBookToken::for((int) $made['schedule']->id),
            'email' => 'hidden-trial@example.test',
        ])->assertStatus(422)->assertJsonValidationErrors('book_token');

        $this->assertSame(0, Deal::query()->count());
    }

    public function test_active_visible_course_still_books_a_free_trial(): void
    {
        $made = $this->makeTrial('Идущий курс', 'running-trial', visible: true, active: true);

        $feed = $this->getJson('/api/public/schedule')->assertOk()->json('data');
        $row = collect($feed)->first(fn (array $item): bool => ($item['course']['slug'] ?? null) === 'running-trial');
        $this->assertNotNull($row);
        $this->assertTrue($row['bookable']);

        $this->postJson('/api/public/schedule/book', [
            'book_token' => $row['book_token'],
            'email' => 'running-trial@example.test',
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame(1, Deal::query()->count());
        $this->assertSame($made['schedule']->id, Deal::query()->sole()->schedule_id);
    }

    public function test_inactive_waitlist_course_on_showcase_stays_bookable(): void
    {
        $made = $this->makeTrial('Курс из ждуна', 'waitlist-trial', visible: true, active: false);
        CourseWaitlistItem::create([
            'slug' => 'waitlist-trial-item',
            'course_id' => $made['course']->id,
            'course_title' => 'Курс из ждуна',
            'teacher_name' => 'Преподаватель',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => CourseWaitlistItem::STATUS_COLLECTING,
            'is_listed' => true,
            'earliest_start_at' => '2027-10-01',
        ]);

        $feed = $this->getJson('/api/public/schedule')->assertOk()->json('data');
        $row = collect($feed)->first(fn (array $item): bool => ($item['course']['slug'] ?? null) === 'waitlist-trial');
        $this->assertNotNull($row);
        $this->assertTrue($row['bookable']);

        $this->postJson('/api/public/schedule/book', [
            'book_token' => $row['book_token'],
            'email' => 'waitlist-trial@example.test',
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame(1, Deal::query()->count());
    }

    /**
     * @return array{course: Course, schedule: Schedule}
     */
    private function makeTrial(string $title, string $slug, bool $visible, bool $active): array
    {
        $course = Course::factory()->create([
            'title' => $title,
            'slug' => $slug,
            'is_visible' => $visible,
            'is_active' => $active,
        ]);
        $schedule = Schedule::create([
            'title' => $title.' — пробное',
            'course_id' => $course->id,
            'start' => now()->addDays(2)->setTime(20, 0),
            'end' => now()->addDays(2)->setTime(21, 30),
        ]);
        $course->update(['trial_schedule_id' => $schedule->id]);

        return ['course' => $course->fresh(), 'schedule' => $schedule];
    }
}
