<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Widgets\SalesFunnelChart;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H223 stretch: воронка продаж снова видна менеджеру/админу и показывает
 * конверсию «лид → клиент» в заголовке.
 */
class SalesFunnelChartTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function widget_is_visible_to_manager_but_not_to_teacher(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        $this->assertTrue(SalesFunnelChart::canView());

        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));
        $this->assertFalse(SalesFunnelChart::canView());
    }

    /** @test */
    public function heading_reports_zero_conversion_without_leads(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        $this->assertSame('Воронка продаж (конверсия 0%)', (new SalesFunnelChart)->getHeading());
    }

    public function test_chart_does_not_count_outgoing_payments_as_paying_clients(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        [$student, $expenseOnly, $pendingOnly] = User::factory()->count(3)->create()->all();
        [$teacherBuyer, $salaryOnly] = User::factory()->count(2)->create(['role' => Roles::TEACHER])->all();
        foreach (range(1, 4) as $number) {
            DB::table('leads')->insert(['name' => 'Учебная заявка '.$number, 'contact' => 'test'.$number.'@example.invalid']);
        }
        foreach ([
            [$student, 'full', 'paid'], [$student, 'block_2', 'success'],
            [$teacherBuyer, 'salary_payout', 'paid'], [$teacherBuyer, 'full', 'success'],
            [$salaryOnly, 'salary_payout', 'paid'], [$expenseOnly, 'Расход', 'success'],
            [$pendingOnly, 'full', 'pending'],
        ] as [$user, $tariff, $status]) {
            DB::table('payments')->insert(['user_id' => $user->id, 'amount' => 100, 'tariff' => $tariff, 'status' => $status]);
        }

        $chart = Livewire::withoutLazyLoading()->test(SalesFunnelChart::class)->assertSuccessful();
        $options = (new Crawler($chart->html()))->filter('[x-data*="cachedData"]')->attr('x-data');
        $this->assertSame(1, preg_match("/cachedData:\s*JSON\.parse\('([^']*)'\)/", $options, $match));
        $data = json_decode(json_decode('"'.$match[1].'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([4, 2], $data['datasets'][0]['data']);
        $chart->assertSee('Воронка продаж (конверсия 50%)');
        Http::assertNothingSent();
    }
}
