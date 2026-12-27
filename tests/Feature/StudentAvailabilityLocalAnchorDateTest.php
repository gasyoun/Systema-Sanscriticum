<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\StudentAvailabilityWindow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class StudentAvailabilityLocalAnchorDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['features.availability_windows' => true]);
    }

    #[DataProvider('localDates')]
    public function test_new_cycles_start_on_today_in_the_displayed_zone(string $moscowTime, ?string $zone, string $expected): void
    {
        $this->travelTo(Carbon::parse($moscowTime, 'Europe/Moscow'));
        $form = $this->formFor(User::factory()->create(['timezone' => $zone]));

        $this->assertStringContainsString('Время: '.($zone ?? 'Europe/Moscow'), $form->text());
        $dates = $form->filter('input[name$="[anchor_date]"]')->each(fn (Crawler $input) => $input->attr('value'));
        $this->assertSame(array_fill(0, 14, $expected), $dates);
        $this->assertDatabaseCount('student_availability_windows', 0);
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function localDates(): array
    {
        return [
            'Tokyo is already in the new year' => ['2030-12-31 23:30', 'Asia/Tokyo', '2031-01-01'],
            'Los Angeles is still on the previous day' => ['2031-01-01 02:00', 'America/Los_Angeles', '2030-12-31'],
            'Moscow fallback' => ['2031-01-01 02:00', null, '2031-01-01'],
        ];
    }

    public function test_saved_and_restored_dates_take_precedence_over_the_local_default(): void
    {
        $this->travelTo(Carbon::parse('2030-12-31 23:30', 'Europe/Moscow'));
        $student = User::factory()->create(['timezone' => 'Asia/Tokyo']);
        $window = StudentAvailabilityWindow::create([
            'user_id' => $student->id, 'source' => 'student', 'kind' => 'allow', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO',
            'start_time' => '09:00', 'end_time' => '12:00', 'tzid' => 'Asia/Tokyo',
            'repeat_mode' => 'cycle', 'cycle_on_days' => 2, 'cycle_off_days' => 2, 'anchor_date' => '2030-12-23',
        ]);
        $field = 'input[name="days[MO][0][anchor_date]"]';

        $this->assertSame('2030-12-23', $this->formFor($student)->filter($field)->attr('value'));
        $this->withSession(['_old_input' => ['days' => ['MO' => [['anchor_date' => '2031-01-06']]]]]);
        $this->assertSame('2031-01-06', $this->formFor($student)->filter($field)->attr('value'));
        $this->assertSame('2030-12-23', $window->fresh()->anchor_date->toDateString());
    }

    private function formFor(User $student): Crawler
    {
        $response = $this->actingAs($student)->get(route('student.availability'))->assertOk();

        return (new Crawler($response->getContent()))->filter('form[action="'.route('student.availability.store').'"]');
    }
}
