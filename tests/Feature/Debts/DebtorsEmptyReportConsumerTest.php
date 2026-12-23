<?php

declare(strict_types=1);

namespace Tests\Feature\Debts;

use App\Filament\Pages\Debtors;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Teacher;
use App\Models\TeacherPayout;
use App\Models\User;
use App\Services\DebtorsReport;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DebtorsEmptyReportConsumerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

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
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $teacher = Teacher::factory()->create(['name' => 'Fixture Instructor']);
        Course::factory()->create(['teacher_id' => $teacher->id, 'is_active' => true]);
        $this->assertTrue(app(DebtorsReport::class)->referenceBlocks()->isEmpty());
    }

    public function test_week_calendar_opens_for_a_course_with_no_reference_block(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));
        $this->get('/admin/teacher-weekly-payout-calendar')->assertOk()
            ->assertSeeText('Собранность должников по преподавателям');
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, TeacherPayout::query()->count());
        Http::assertNothingSent();
    }

    public function test_filtering_an_empty_report_keeps_its_empty_state(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        Livewire::test(Debtors::class)
            ->assertSee('Должников не найдено')
            ->filterTable('debt_type', 'no_payment')
            ->assertSee('Должников не найдено')
            ->assertCountTableRecords(0);
        Http::assertNothingSent();
    }
}
