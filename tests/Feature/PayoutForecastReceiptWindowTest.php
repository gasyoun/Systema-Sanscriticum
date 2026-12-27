<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\FinanceSnapshot;
use App\Models\Payment;
use App\Models\Teacher;
use App\Models\User;
use App\Services\PayoutForecastService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PayoutForecastReceiptWindowTest extends TestCase
{
    use RefreshDatabase;

    public function test_year_view_uses_each_teachers_own_receipts_for_every_due_week(): void
    {
        $this->travelTo(Carbon::parse('2031-02-01 09:00:00'));
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $rate = [['from' => '2030-01-01', 'to' => null, 'value_pct' => 25, 'bank_slice_pct' => null]];
        $fixtureNames = ['Fixture Amber', 'Fixture Blue', 'Fixture Green'];
        config([
            'features.teacher_weekly_payout_calendar' => true,
            'features.teacher_payout_year_view' => true,
            'services.tochka.token' => '',
            'services.tochka.balance_cache_seconds' => 0,
            'teacher_rates' => ['recipients' => collect($fixtureNames)->mapWithKeys(
                fn (string $name): array => [$name => ['name' => $name, 'rate_periods' => $rate]],
            )->all()],
        ]);

        $teacher = fn (string $name): Teacher => Teacher::factory()->create(['name' => $name]);
        $block = function (Teacher $teacher, string $date): Course {
            $course = Course::factory()->create(['teacher_id' => $teacher->id]);
            CourseBlock::factory()->create([
                'course_id' => $course->id, 'number' => 4, 'starts_at' => '2031-01-20', 'ends_at' => $date,
            ]);

            return $course;
        };
        $student = User::factory()->create();
        $pay = fn (Course $course, int $amount, int $daysAgo) => Payment::withoutEvents(
            fn () => Payment::create([
                'user_id' => $student->id, 'course_id' => $course->id, 'amount' => $amount,
                'status' => 'paid', 'tariff' => 'full', 'received_account' => Payment::RECEIVED_SCHOOL,
                'is_conditional' => false,
            ])->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly(),
        );
        [$amber, $blue, $green] = array_map($teacher, $fixtureNames);
        $pay($block($amber, '2031-02-10'), 1200, 3);
        $blueCourse = $block($blue, '2031-02-12');
        $pay($blueCourse, 2000, 2);
        $pay($blueCourse, 9000, 32);
        $block($blue, '2031-03-05');
        $block($green, '2031-03-06');
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));
        $forecast = app(PayoutForecastService::class);
        $before = $forecast->fingerprint();

        $response = $this->get('/admin/teacher-weekly-payout-calendar?tab=year')->assertOk();
        $page = new Crawler($response->getContent());
        $display = fn (string $name): array => $page->filterXPath('//tr[td[normalize-space(.)="'.$name.'"]]')
            ->each(fn (Crawler $row): string => $row->text());
        $this->assertCount(1, $display($amber->name));
        $this->assertStringContainsString('300,00 ₽', $display($amber->name)[0]);
        $this->assertCount(2, $display($blue->name));
        foreach ($display($blue->name) as $row) {
            $this->assertStringContainsString('500,00 ₽', $row);
        }
        $this->assertSame([], $display($green->name));

        $grid = $forecast->yearGrid(2031);
        $weeks = collect($grid['weeks'])->keyBy('iso_week');
        $this->assertSame(800.0, $weeks[Carbon::parse('2031-02-10')->isoWeek]['rub_need_forecast']);
        $this->assertSame(500.0, $weeks[Carbon::parse('2031-03-05')->isoWeek]['rub_need_forecast']);
        $this->assertSame($before, $forecast->fingerprint());
        $this->assertFalse($grid['money_tables_moved']);
        $this->assertSame(0, FinanceSnapshot::query()->count());
        Http::assertNothingSent();
    }
}
