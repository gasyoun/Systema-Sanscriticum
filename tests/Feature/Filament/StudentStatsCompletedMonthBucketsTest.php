<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Widgets\CourseEarningsChart;
use App\Filament\Widgets\StudentStatsOverview;
use App\Models\Course;
use App\Models\User;
use App\Support\Roles;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Js;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StudentStatsCompletedMonthBucketsTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('reportDates')]
    public function test_card_counts_each_of_the_twelve_completed_months_once(string $today, string $firstMonth): void
    {
        $this->travelTo(Carbon::parse($today));
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $student = User::factory()->create();
        $row = ['user_id' => $student->id, 'amount' => 100, 'status' => 'paid', 'tariff' => 'standard'];

        // Distinct counts make skipped and repeated months visible in the actual chart.
        $start = CarbonImmutable::parse($firstMonth);
        $rows = [];
        foreach (range(1, 12) as $count) {
            $date = $start->addMonths($count - 1)->endOfMonth()->toDateTimeString();
            array_push($rows, ...array_fill(0, $count, $row + ['created_at' => $date]));
        }

        $end = $start->addYear();
        $rows[] = $row + ['created_at' => $start->subSecond()->toDateTimeString()];
        $rows[] = $row + ['created_at' => $end->toDateTimeString()];
        $lastSecond = $end->subSecond()->toDateTimeString();
        $rows[] = array_merge($row, ['status' => 'pending', 'created_at' => $lastSecond]);
        $rows[] = array_merge($row, ['tariff' => 'salary_payout', 'created_at' => $lastSecond]);
        DB::table('payments')->insert($rows);

        $card = (new Crawler(Livewire::mount(StudentStatsOverview::class, ['lazy' => false])))
            ->filter('.fi-wi-stats-overview-stat')
            ->reduce(fn (Crawler $stat): bool => $stat->filter('.fi-wi-stats-overview-stat-label')->text() === 'Оплат в месяц (среднее)');

        $this->assertCount(1, $card);
        $this->assertSame('6.5', $card->filter('.fi-wi-stats-overview-stat-value')->text());
        $this->assertStringContainsString(
            'values: '.Js::from(range(1, 12))->toHtml(),
            $card->filter('.fi-wi-stats-overview-stat-chart')->attr('x-data'),
        );
    }

    public function test_revenue_widgets_use_canonical_school_revenue_only(): void
    {
        $this->travelTo(Carbon::parse('2025-03-15 10:00:00'));
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $student = User::factory()->create();
        $course = Course::factory()->create();
        $month = '2025-02-10 12:00:00';
        $base = [
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'paid',
            'created_at' => $month,
            'updated_at' => $month,
            'is_conditional' => false,
            'received_account' => 'school',
        ];
        DB::table('payments')->insert([
            array_merge($base, ['amount' => 10000, 'tariff' => 'block_1']),
            array_merge($base, ['amount' => 5000, 'tariff' => 'block_1', 'received_account' => 'teacher_personal']),
            array_merge($base, ['amount' => 2000, 'tariff' => 'block_1', 'is_conditional' => true]),
            array_merge($base, ['amount' => -1000, 'tariff' => 'Расход']),
        ]);

        $cards = (new Crawler(Livewire::mount(StudentStatsOverview::class, ['lazy' => false])))
            ->filter('.fi-wi-stats-overview-stat');
        $value = function (string $label) use ($cards): string {
            $card = $cards->reduce(fn (Crawler $stat): bool => trim($stat->filter('.fi-wi-stats-overview-stat-label')->text()) === $label);
            $this->assertCount(1, $card);

            return trim($card->filter('.fi-wi-stats-overview-stat-value')->text());
        };
        $this->assertSame('10 000 ₽', $value('Общая выручка'));
        $this->assertSame('10 000 ₽', $value('LTV Студента'));
        $this->assertSame('0.1', $value('Оплат в месяц (среднее)'));

        $method = new \ReflectionMethod(CourseEarningsChart::class, 'getData');
        $method->setAccessible(true);
        $chart = $method->invoke(new CourseEarningsChart);
        $this->assertSame([10000.0], array_map('floatval', $chart['datasets'][0]['data']));
        $this->assertSame([$course->title], $chart['labels']);
    }

    /** @return array<string, array{string, string}> */
    public static function reportDates(): array
    {
        return [
            'after a 28-day February' => ['2025-03-29', '2024-03-01'],
            'last day following a leap February' => ['2024-03-31', '2023-03-01'],
            'January across the year boundary' => ['2025-01-31', '2024-01-01'],
            'ordinary day of the month' => ['2025-03-15', '2024-03-01'],
        ];
    }
}
