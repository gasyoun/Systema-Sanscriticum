<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class TeacherWeeklyPayoutCalendarIsoYearTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, int}> */
    public static function dates(): array
    {
        return [
            'January in the previous ISO year' => ['2027-01-01', 2026],
            'December in the next ISO year' => ['2018-12-31', 2019],
            'ordinary January week' => ['2027-01-05', 2027],
        ];
    }

    private function setUpDueBlock(string $date): Teacher
    {
        $this->travelTo(Carbon::parse($date.' 12:00:00'));
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config([
            'features.teacher_weekly_payout_calendar' => true,
            'features.teacher_payout_year_view' => false,
            'services.tochka.token' => '',
            'services.tochka.balance_cache_seconds' => 0,
        ]);
        $teacher = Teacher::factory()->create(['name' => 'Fixture ISO teacher']);
        $course = Course::factory()->live()->create(['teacher_id' => $teacher->id]);
        CourseBlock::factory()->current()->create([
            'course_id' => $course->id,
            'number' => 4,
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->endOfDay(),
        ]);

        return $teacher;
    }

    #[DataProvider('dates')]
    public function test_accountant_sees_the_block_ending_today_in_the_default_weekly_calendar(string $date, int $year): void
    {
        $teacher = $this->setUpDueBlock($date);
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));
        $page = $this->get('/admin/teacher-weekly-payout-calendar')->assertOk();
        $row = (new Crawler($page->getContent()))->filterXPath(
            '//tr[td[contains(normalize-space(.),"Fixture ISO teacher")]][td[contains(normalize-space(.),"конец блока 4")]]'
        );
        $this->assertCount(1, $row);
        $this->assertSame((string) now()->isoWeek, $row->filter('td')->first()->text());
        $weekEnd = Carbon::now()->setISODate($year, (int) now()->isoWeek, 7);
        $this->assertStringContainsString($weekEnd->format('d.m.Y'), $row->filter('td')->eq(1)->text());
        $this->assertStringContainsString('#'.$teacher->id, $row->text());
        $this->assertStringContainsString(now()->format('d.m.Y'), $row->text());
        $this->assertNoMoneyWrites();
    }

    #[DataProvider('dates')]
    public function test_command_opens_the_current_iso_year_unless_a_different_year_is_requested(string $date, int $year): void
    {
        $teacher = $this->setUpDueBlock($date);
        $this->assertSame(0, Artisan::call('teacher-payouts:week-calendar', ['--json' => true]));
        $grid = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($year, $grid['year']);
        $this->assertFalse($grid['money_tables_moved']);
        $due = collect($grid['weeks'])->firstWhere('iso_week', now()->isoWeek)['due'];
        $this->assertSame([$date], collect($due)->where('teacher_id', $teacher->id)->pluck('due_on')->all());

        $otherYear = $year === (int) now()->year ? $year - 1 : (int) now()->year;
        $this->assertSame(0, Artisan::call('teacher-payouts:week-calendar', ['--json' => true, '--year' => $otherYear]));
        $other = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($otherYear, $other['year']);
        $this->assertEmpty(collect($other['weeks'])->pluck('due')->flatten(1)->where('teacher_id', $teacher->id)->all());
        $this->assertNoMoneyWrites();
    }

    private function assertNoMoneyWrites(): void
    {
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('teacher_payouts', 0);
        $this->assertDatabaseCount('finance_snapshots', 0);
        Http::assertNothingSent();
    }
}
