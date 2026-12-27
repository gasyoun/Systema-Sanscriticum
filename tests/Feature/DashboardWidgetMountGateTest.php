<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\LeadCost\LeadCostStatsWidget;
use App\Filament\Resources\CourseMaterialResource\LessonFilesOnLibraryWidget;
use App\Filament\Widgets\CourseEarningsChart;
use App\Filament\Widgets\DebtorsTotalWidget;
use App\Filament\Widgets\StudentStatsOverview;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Filament проверяет canView виджета только на hydrate. Первый Livewire-mount
 * иначе отдаёт школьный долг, выручку и бюджет рекламы роли, которой страница
 * эти цифры не показывает. Виджет файлов уроков ещё и не сужает список
 * курсами преподавателя.
 */
class DashboardWidgetMountGateTest extends TestCase
{
    use RefreshDatabase;

    private const FOREIGN_LESSON = 'Foreign Lesson Files';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_teacher_cannot_mount_school_debt_or_revenue_widgets(): void
    {
        $this->actingAs($this->teacherUser());

        Livewire::test(DebtorsTotalWidget::class)->assertForbidden();
        Livewire::test(CourseEarningsChart::class)->assertForbidden();
        Livewire::test(StudentStatsOverview::class)->assertForbidden();
        Livewire::test(LeadCostStatsWidget::class)->assertForbidden();
    }

    public function test_student_cannot_mount_school_money_widgets(): void
    {
        $this->actingAs(User::factory()->create(['role' => null]));

        Livewire::test(DebtorsTotalWidget::class)->assertForbidden();
        Livewire::test(StudentStatsOverview::class)->assertForbidden();
        Livewire::test(LeadCostStatsWidget::class)->assertForbidden();
        Livewire::test(LessonFilesOnLibraryWidget::class)->assertForbidden();
    }

    public function test_manager_still_mounts_debt_and_lead_cost_widgets(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        Livewire::test(DebtorsTotalWidget::class)->assertSee('Общий долг');
        Livewire::test(LeadCostStatsWidget::class)->assertSee('Бюджет Директа');
        Livewire::test(StudentStatsOverview::class)->assertForbidden();
    }

    public function test_accountant_still_mounts_revenue_widgets(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));

        Livewire::test(StudentStatsOverview::class)->assertSee('Всего студентов');
        Livewire::test(DebtorsTotalWidget::class)->assertForbidden();
    }

    public function test_teacher_library_widget_hides_another_course_lesson_files(): void
    {
        $ownTeacher = Teacher::query()->create([
            'name' => 'Свой преподаватель',
            'email' => 'own-library-teacher@example.test',
        ]);
        $foreignTeacher = Teacher::query()->create([
            'name' => 'Чужой преподаватель',
            'email' => 'foreign-library-teacher@example.test',
        ]);

        $foreignCourse = Course::factory()->create([
            'title' => 'Чужой курс файлов',
            'teacher_id' => $foreignTeacher->id,
        ]);
        Lesson::factory()->create([
            'course_id' => $foreignCourse->id,
            'title' => self::FOREIGN_LESSON,
            'attachments' => ['lesson-materials/foreign-handout.pdf'],
        ]);

        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $ownTeacher->id,
        ]);

        $this->actingAs($teacher);

        Livewire::test(LessonFilesOnLibraryWidget::class)
            ->assertDontSee(self::FOREIGN_LESSON)
            ->assertDontSee('foreign-handout.pdf');
    }

    public function test_admin_library_widget_still_lists_lesson_files(): void
    {
        $course = Course::factory()->create(['title' => 'Курс файлов админа']);
        Lesson::factory()->create([
            'course_id' => $course->id,
            'title' => self::FOREIGN_LESSON,
            'attachments' => ['lesson-materials/foreign-handout.pdf'],
        ]);

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        Livewire::test(LessonFilesOnLibraryWidget::class)
            ->assertSee(self::FOREIGN_LESSON)
            ->assertSee('foreign-handout.pdf');
    }

    private function teacherUser(): User
    {
        $teacher = Teacher::query()->create([
            'name' => 'Препод mount-гейта',
            'email' => 'widget-mount-teacher@example.test',
        ]);

        return User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
    }
}
