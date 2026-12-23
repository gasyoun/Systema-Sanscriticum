<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CourseWaitlistItem;
use App\Models\User;
use App\Support\StudentAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StudentAvailabilityRotatingWaitlistTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-29 23:59', 'Europe/Moscow'));
        config(['features.waitlist_voting' => true, 'features.availability_windows' => true]);
        Http::fake();
        Queue::fake();
        $this->student = User::factory()->create(['timezone' => 'Europe/Moscow']);
        $this->actingAs($this->student);
        foreach ([
            'Before anchor' => 'пн 00:15', 'Tuesday midnight' => 'вт 00:00',
            'Wednesday end' => 'ср 01:00', 'Wednesday late' => 'ср 01:01',
            'Thursday off' => 'чт 00:15', 'Saturday on' => 'сб 00:15',
        ] as $title => $slot) {
            CourseWaitlistItem::create([
                'slug' => str_replace(' ', '-', strtolower($title)), 'course_title' => $title,
                'teacher_name' => 'Test', 'kind' => 'other', 'min_payers' => 3, 'slot' => $slot,
            ]);
        }
    }

    public function test_a_rotating_window_shows_offers_for_its_actual_on_days(): void
    {
        $this->saveDays(['MO' => [$this->window('cycle')]]);
        $gate = app(StudentAvailability::class);
        $this->assertTrue($gate->allows($this->student, '2026-12-01 00:00'));
        $this->assertFalse($gate->allows($this->student, '2026-12-03 00:15'));

        $this->get(route('student.dashboard'))->assertOk()
            ->assertSeeText('Tuesday midnight')->assertSeeText('Wednesday end')->assertSeeText('Saturday on')
            ->assertDontSeeText('Thursday off')->assertDontSeeText('Wednesday late')->assertDontSeeText('Before anchor');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_weekly_preferences_stay_on_their_weekday_and_rotating_blackouts_still_win(): void
    {
        $weekly = ['TU' => [$this->window('weekly')]];
        $this->saveDays($weekly);
        $this->get(route('student.dashboard'))->assertOk()
            ->assertSeeText('Tuesday midnight')->assertDontSeeText('Wednesday end')->assertDontSeeText('Saturday on');

        $this->saveDays($weekly + ['MO' => [$this->window('cycle', 'deny')]]);
        $this->get(route('student.dashboard'))->assertOk()->assertDontSeeText('Tuesday midnight');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function window(string $mode, string $kind = 'allow'): array
    {
        $window = ['enabled' => 1, 'kind' => $kind, 'start' => '00:00', 'end' => '01:00', 'repeat_mode' => $mode];

        return $mode === 'cycle' ? $window + ['anchor_date' => '2026-12-01', 'cycle_on_days' => 2, 'cycle_off_days' => 2] : $window;
    }

    private function saveDays(array $days): void
    {
        $this->post(route('student.availability.store'), ['tzid' => 'Europe/Moscow', 'days' => $days])
            ->assertSessionHasNoErrors()->assertRedirect(route('student.availability'));
    }
}
