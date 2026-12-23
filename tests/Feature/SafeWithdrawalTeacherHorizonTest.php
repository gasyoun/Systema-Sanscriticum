<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\Teacher;
use App\Models\User;
use App\Services\TeacherSalaryService;
use App\Services\TeacherWeeklyPayoutCalendarService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SafeWithdrawalTeacherHorizonTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string,array{string,string,int,bool}> */
    public static function dates(): array
    {
        return [
            'today in the current week' => ['2027-01-13', '2027-01-13', 7, true],
            'later this week' => ['2027-01-13', '2027-01-15', 7, true],
            'last day of the horizon' => ['2027-01-13', '2027-01-20', 7, true],
            'after the horizon in the last week' => ['2027-01-13', '2027-01-22', 7, false],
            'next ISO year in range' => ['2026-12-30', '2027-01-06', 10, true],
            'past day in the current week' => ['2027-01-13', '2027-01-11', 7, false],
        ];
    }

    private function prepareReport(string $today, int $days): Teacher
    {
        $this->travelTo(Carbon::parse($today.' 12:00:00'));
        Http::preventStrayRequests();
        config([
            'safe_withdrawal.horizon_days' => $days,
            'services.tochka.token' => '',
            'services.tochka.balance_cache_seconds' => 0,
        ]);
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));

        return Teacher::factory()->create(['name' => 'Fixture class lead', 'payout_currency' => 'EUR']);
    }

    private function dueBlock(Teacher $teacher, string $day): void
    {
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        CourseBlock::factory()->create([
            'course_id' => $course->id, 'number' => 4,
            'starts_at' => Carbon::parse($day)->subDays(10), 'ends_at' => $day,
        ]);
    }

    private function reportMarksEur(): bool
    {
        $page = $this->get('/admin/safe-withdrawal')->assertOk();
        $row = (new Crawler($page->getContent()))->filterXPath('//tr[td[contains(normalize-space(.),"Преподаватели —")]]');
        $this->assertCount(1, $row);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('teacher_payouts', 0);
        $this->assertDatabaseCount('finance_snapshots', 0);
        Http::assertNothingSent();

        return str_contains($row->text(), '+ EUR');
    }

    #[DataProvider('dates')]
    public function test_report_marks_obligations_by_due_date_not_the_monday_of_the_week(string $today, string $due, int $days, bool $inRange): void
    {
        $teacher = $this->prepareReport($today, $days);
        $this->dueBlock($teacher, $due);
        $this->assertSame($inRange, $this->reportMarksEur());
    }

    public function test_ruble_obligation_keeps_the_existing_balance_cap_and_is_counted_once(): void
    {
        $teacher = $this->prepareReport('2027-01-13', 7);
        $teacher->update(['payout_currency' => 'RUB']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $course->forceFill(['salary_type' => 'percent', 'salary_value' => 30])->saveQuietly();
        $block = CourseBlock::factory()->create([
            'course_id' => $course->id, 'number' => 4, 'starts_at' => now()->subDays(10), 'ends_at' => '2027-01-15',
        ]);
        Tariff::factory()->block(4)->create(['course_id' => $course->id, 'price' => 10000]);
        $receipt = new Payment([
            'user_id' => User::factory()->create()->id, 'course_id' => $course->id,
            'amount' => 20000, 'tariff' => 'full', 'status' => 'paid',
        ]);
        $receipt->saveQuietly();
        $salary = app(TeacherSalaryService::class);
        $expected = min(
            (float) $salary->summaryForAll()[$teacher->id]['balance'],
            (float) $salary->periodTotals($teacher, now()->subMonths(3)->startOfDay(), now())['net'],
        );
        $this->assertGreaterThan(0, $expected);
        $this->dueBlock($teacher, '2027-01-16');
        $page = $this->get('/admin/safe-withdrawal')->assertOk();
        $row = (new Crawler($page->getContent()))->filterXPath('//tr[td[contains(normalize-space(.),"Преподаватели —")]]');
        $this->assertCount(1, $row);
        $this->assertSame(number_format($expected, 2, ',', ' ').' ₽', $row->filter('td')->last()->text());
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('teacher_payouts', 0);
        $this->assertDatabaseCount('finance_snapshots', 0);
        $this->assertSame('2027-01-15', $block->fresh()->ends_at->toDateString());
        Http::assertNothingSent();
    }

    public function test_a_second_due_date_can_be_in_range_even_when_the_weekly_grid_combines_rows(): void
    {
        $teacher = $this->prepareReport('2027-01-13', 7);
        $this->dueBlock($teacher, '2027-01-11');
        $this->dueBlock($teacher, '2027-01-15');

        $calendar = app(TeacherWeeklyPayoutCalendarService::class)->grid(2027);
        $week = collect($calendar['weeks'])->firstWhere('iso_week', now()->isoWeek);
        $this->assertCount(1, $week['due']);
        $this->assertSame($teacher->id, $week['due'][0]['teacher_id']);
        $this->assertCount(2, $week['due'][0]['triggers']);
        $this->assertTrue($this->reportMarksEur());
    }
}
