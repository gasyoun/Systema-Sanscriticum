<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CertificateResource\Pages\ListCertificates;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CertificateGroupIssueGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_issue_course_certificates_to_another_course_group(): void
    {
        [$teacher, $course] = $this->teacherCourse();
        $foreign = $this->foreignGroupWithStudent();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacher)
            ->test(ListCertificates::class)
            ->callAction('issue_bulk', [
                'course_id' => $course->id,
                'course_title' => '',
                'template' => 'gasuns',
                'group_id' => $foreign['group']->id,
            ]);

        $this->assertFalse(
            Certificate::query()
                ->where('user_id', $foreign['student']->id)
                ->where('course_id', $course->id)
                ->exists()
        );
    }

    public function test_teacher_can_issue_certificates_to_a_group_of_their_course(): void
    {
        [$teacher, $course, $group] = $this->teacherCourse();
        $student = User::factory()->create(['name' => 'Свой студент сертификата', 'is_admin' => false]);
        $group->users()->attach($student->id);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacher)
            ->test(ListCertificates::class)
            ->callAction('issue_bulk', [
                'course_id' => $course->id,
                'course_title' => '',
                'template' => 'gasuns',
                'group_id' => $group->id,
            ]);

        $this->assertTrue(
            Certificate::query()
                ->where('user_id', $student->id)
                ->where('course_id', $course->id)
                ->exists()
        );
    }

    public function test_admin_can_still_issue_certificates_to_the_selected_group(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $course = Course::factory()->create(['title' => 'Курс админской выдачи']);
        $group = Group::create(['name' => 'Группа админской выдачи', 'slug' => 'admin-cert-g', 'status' => 'active']);
        $course->groups()->attach($group->id);
        $student = User::factory()->create(['is_admin' => false]);
        $group->users()->attach($student->id);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(ListCertificates::class)
            ->callAction('issue_bulk', [
                'course_id' => $course->id,
                'course_title' => '',
                'template' => 'gasuns',
                'group_id' => $group->id,
            ]);

        $this->assertTrue(
            Certificate::query()
                ->where('user_id', $student->id)
                ->where('course_id', $course->id)
                ->exists()
        );
    }

    /** @return array{0: User, 1: Course, 2: Group} */
    private function teacherCourse(): array
    {
        $card = Teacher::create(['name' => 'Свой', 'email' => 'own-cert-gate@example.test']);
        $course = Course::factory()->create(['teacher_id' => $card->id, 'title' => 'Свой курс сертификата']);
        $group = Group::create(['name' => 'Своя группа сертификата', 'slug' => 'own-cert-gate-g', 'status' => 'active']);
        $course->groups()->attach($group->id);
        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $card->id,
        ]);

        return [$teacher, $course, $group];
    }

    /** @return array{group: Group, student: User} */
    private function foreignGroupWithStudent(): array
    {
        $card = Teacher::create(['name' => 'Чужой', 'email' => 'foreign-cert-gate@example.test']);
        $course = Course::factory()->create(['teacher_id' => $card->id, 'title' => 'Чужой курс сертификата']);
        $group = Group::create(['name' => 'Чужая группа сертификата', 'slug' => 'foreign-cert-gate-g', 'status' => 'active']);
        $course->groups()->attach($group->id);
        $student = User::factory()->create(['name' => 'Чужой студент сертификата', 'is_admin' => false]);
        $group->users()->attach($student->id);

        return ['group' => $group, 'student' => $student];
    }
}
