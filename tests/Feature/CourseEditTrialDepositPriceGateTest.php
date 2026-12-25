<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Models\Course;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseEditTrialDepositPriceGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_course_form_hides_trial_deposit_and_guest_visit(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertDontSee('Цена пробного')
            ->assertDontSee('Сумма депозита')
            ->assertDontSee('Разовое бесплатное посещение')
            ->assertSee('Доступен студентам в ЛК');
    }

    public function test_teacher_save_cannot_open_trial_deposit_or_guest_visit(): void
    {
        [$teacherUser, $course, $schedule] = $this->teacherCourse(withSchedule: true);
        $course->update([
            'title' => 'Курс учителя',
            'trial_price' => 1500,
            'trial_schedule_id' => $schedule->id,
            'deposit_amount' => 900,
            'guest_visit_enabled' => false,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->set('data.title', 'Курс учителя после правки')
            ->set('data.trial_price', 1)
            ->set('data.deposit_amount', 1)
            ->set('data.guest_visit_enabled', true)
            ->set('data.trial_schedule_id', $schedule->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $course->refresh();

        $this->assertSame('Курс учителя после правки', $course->title);
        $this->assertSame('1500.00', (string) $course->trial_price);
        $this->assertSame($schedule->id, (int) $course->trial_schedule_id);
        $this->assertSame('900.00', (string) $course->deposit_amount);
        $this->assertFalse((bool) $course->guest_visit_enabled);
    }

    public function test_admin_can_still_set_trial_deposit_and_guest_visit(): void
    {
        [, $course, $schedule] = $this->teacherCourse(withSchedule: true);
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertSee('Цена пробного')
            ->assertSee('Сумма депозита')
            ->assertSee('Разовое бесплатное посещение')
            ->fillForm([
                'trial_price' => 1200,
                'trial_schedule_id' => $schedule->id,
                'deposit_amount' => 800,
                'guest_visit_enabled' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $course->refresh();

        $this->assertSame('1200.00', (string) $course->trial_price);
        $this->assertSame($schedule->id, (int) $course->trial_schedule_id);
        $this->assertSame('800.00', (string) $course->deposit_amount);
        $this->assertTrue((bool) $course->guest_visit_enabled);
    }

    /**
     * @return array{0: User, 1: Course, 2?: Schedule}
     */
    private function teacherCourse(bool $withSchedule = false): array
    {
        $teacher = Teacher::create([
            'name' => 'Препод курса',
            'email' => 'teacher-course-price@example.test',
        ]);
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Курс учителя',
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);

        if (! $withSchedule) {
            return [$teacherUser, $course];
        }

        $schedule = Schedule::create([
            'title' => 'Занятие курса',
            'start' => now()->addDays(2),
            'course_id' => $course->id,
        ]);

        return [$teacherUser, $course, $schedule];
    }
}
