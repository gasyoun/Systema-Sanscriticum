<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Widgets\TeacherSalariesTotalWidget;
use App\Filament\Widgets\UpcomingPromisesWidget;
use App\Models\Course;
use App\Models\PaymentPromise;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Дашборд прячет виджеты от преподавателя редиректом, но Livewire-компонент
 * остаётся смонтируемым. Обещания оплаты и школьная зарплатная шапка должны
 * отвечать тем же ролям, что страницы «Должники» и «Зарплаты».
 */
class DashboardPromiseWidgetAccessTest extends TestCase
{
    use RefreshDatabase;

    private const STUDENT_NAME = 'Promise Leak Student';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_teacher_cannot_read_upcoming_payment_promises(): void
    {
        $this->promiseForNamedStudent();
        $teacher = $this->teacherUser();

        $this->actingAs($teacher);

        Livewire::test(UpcomingPromisesWidget::class)
            ->assertForbidden();

        $this->assertFalse(UpcomingPromisesWidget::canView());
    }

    public function test_accountant_dashboard_does_not_list_debtor_promises(): void
    {
        $this->promiseForNamedStudent();
        $accountant = User::factory()->create(['role' => Roles::ACCOUNTANT]);

        $this->actingAs($accountant)
            ->get('/admin')
            ->assertOk()
            ->assertDontSee(self::STUDENT_NAME);
    }

    public function test_teacher_cannot_waive_a_promise_through_the_widget(): void
    {
        $promise = $this->promiseForNamedStudent();
        $teacher = $this->teacherUser();

        $this->actingAs($teacher);

        try {
            Livewire::test(UpcomingPromisesWidget::class)
                ->callTableBulkAction('waive', [$promise]);
        } catch (\Throwable) {
            // Скрытое или запрещённое действие не должно менять обещание.
        }

        $this->assertSame(PaymentPromise::STATUS_ACTIVE, $promise->fresh()->status);
    }

    public function test_manager_still_sees_upcoming_promises(): void
    {
        $this->promiseForNamedStudent();
        $manager = User::factory()->create(['role' => Roles::MANAGER]);

        $this->actingAs($manager);

        $this->assertTrue(UpcomingPromisesWidget::canView());

        Livewire::test(UpcomingPromisesWidget::class)
            ->assertSee(self::STUDENT_NAME);
    }

    public function test_manager_cannot_open_the_school_salary_header(): void
    {
        $manager = User::factory()->create(['role' => Roles::MANAGER]);

        $this->actingAs($manager);

        Livewire::test(TeacherSalariesTotalWidget::class)
            ->assertForbidden();

        $this->assertFalse(TeacherSalariesTotalWidget::canView());
    }

    public function test_accountant_still_opens_the_school_salary_header(): void
    {
        $accountant = User::factory()->create(['role' => Roles::ACCOUNTANT]);

        $this->actingAs($accountant);

        $this->assertTrue(TeacherSalariesTotalWidget::canView());

        Livewire::test(TeacherSalariesTotalWidget::class)
            ->assertSee('Начислено за месяц');
    }

    public function test_teacher_still_opens_own_salary_header(): void
    {
        $teacher = $this->teacherUser();

        $this->actingAs($teacher);

        $this->assertTrue(TeacherSalariesTotalWidget::canView());

        Livewire::test(TeacherSalariesTotalWidget::class)
            ->assertSee('Начислено за месяц');
    }

    private function teacherUser(): User
    {
        $teacher = Teacher::query()->create([
            'name' => 'Препод виджета',
            'email' => 'widget-teacher@example.test',
        ]);

        return User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
    }

    private function promiseForNamedStudent(): PaymentPromise
    {
        $student = User::factory()->create(['name' => self::STUDENT_NAME]);

        return PaymentPromise::query()->create([
            'user_id' => $student->id,
            'course_id' => Course::factory()->create()->id,
            'promised_at' => now()->addDay(),
            'amount' => 5000,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);
    }
}
