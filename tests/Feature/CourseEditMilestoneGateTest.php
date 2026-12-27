<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Filament\Resources\CourseResource\RelationManagers\CertificateMilestonesRelationManager;
use App\Models\CertificateMilestone;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseEditMilestoneGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_course_edit_hides_certificate_milestones(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertDontSee('Вехи сертификатов')
            ->assertSee('FAQ по курсу');
    }

    public function test_teacher_cannot_mount_or_create_a_milestone(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(CertificateMilestonesRelationManager::class, [
                'ownerRecord' => $course,
                'pageClass' => EditCourse::class,
            ])
            ->assertForbidden();

        $this->assertSame(0, CertificateMilestone::query()->where('course_id', $course->id)->count());
    }

    public function test_admin_can_still_create_a_milestone(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $course = Course::factory()->create([
            'title' => 'Курс вех',
            'slug' => 'kurs-veh-admin',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertSee('Вехи сертификатов');

        Livewire::actingAs($admin)
            ->test(CertificateMilestonesRelationManager::class, [
                'ownerRecord' => $course,
                'pageClass' => EditCourse::class,
            ])
            ->assertOk()
            ->callTableAction('create', data: [
                'title' => 'Окончание курса',
                'certificate_title' => 'Сертификат курса',
                'trigger_type' => CertificateMilestone::TRIGGER_LESSON_COUNT,
                'document_type' => CertificateMilestone::DOC_CERTIFICATE,
                'trigger_lesson' => 16,
                'template' => 'gasuns',
                'auto_issue_enabled' => true,
                'is_active' => true,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas(CertificateMilestone::class, [
            'course_id' => $course->id,
            'title' => 'Окончание курса',
            'trigger_lesson' => 16,
        ]);
    }

    /** @return array{0: User, 1: Course} */
    private function teacherCourse(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Курс вех',
            'slug' => 'kurs-veh-gate',
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);

        return [$teacherUser, $course];
    }
}
