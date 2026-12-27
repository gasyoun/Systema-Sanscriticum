<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CertificateResource;
use App\Filament\Resources\CertificateResource\Pages\CreateCertificate;
use App\Filament\Resources\CertificateResource\Pages\EditCertificate;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CertificateStudentCourseGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_create_form_hides_a_student_from_another_course(): void
    {
        $this->fakeSideEffects();
        [$teacherUser, $course, $ownStudent] = $this->teacherCourse();
        $foreign = User::factory()->create(['name' => 'ЧужойУченикСертификат8844']);
        $foreignCourse = Course::factory()->create(['title' => 'Чужой курс сертификата']);
        $foreignGroup = Group::factory()->create();
        $foreignCourse->groups()->attach($foreignGroup->id);
        $foreign->groups()->attach($foreignGroup->id);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = $this->actingAs($teacherUser)
            ->get(CertificateResource::getUrl('create'))
            ->assertOk();
        // Filament кладёт подписи select в JSON с \u0022, поэтому assertSeeText их не видит.
        $this->assertStringContainsString($ownStudent->name, $page->getContent());
        $this->assertStringNotContainsString($foreign->name, $page->getContent());

        $this->assertSame($course->id, $course->fresh()->id);
    }

    public function test_teacher_cannot_issue_a_certificate_to_a_student_outside_the_course(): void
    {
        $this->fakeSideEffects();
        [$teacherUser, $course] = $this->teacherCourse();
        $foreign = User::factory()->create(['name' => 'ЧужойПолучательСертификата']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);

        Livewire::test(CreateCertificate::class)
            ->fillForm([
                'user_id' => $foreign->id,
                'course_id' => $course->id,
                'student_name' => $foreign->name,
                'course_title' => $course->title,
                'document_type' => 'certificate',
                'template' => 'gasuns',
            ])
            ->call('create')
            ->assertHasFormErrors(['user_id']);

        $this->assertDatabaseMissing('certificates', [
            'user_id' => $foreign->id,
            'course_id' => $course->id,
        ]);
    }

    public function test_teacher_can_issue_a_certificate_to_a_student_of_the_selected_course(): void
    {
        $this->fakeSideEffects();
        [$teacherUser, $course, $ownStudent] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);

        Livewire::test(CreateCertificate::class)
            ->fillForm([
                'user_id' => $ownStudent->id,
                'course_id' => $course->id,
                'student_name' => $ownStudent->name,
                'course_title' => $course->title,
                'document_type' => 'certificate',
                'template' => 'gasuns',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('certificates', [
            'user_id' => $ownStudent->id,
            'course_id' => $course->id,
        ]);
    }

    public function test_teacher_cannot_reassign_a_certificate_to_a_foreign_student(): void
    {
        $this->fakeSideEffects();
        [$teacherUser, $course, $ownStudent] = $this->teacherCourse();
        $foreign = User::factory()->create(['name' => 'ЧужойНаРедактировании']);
        $certificate = Certificate::create([
            'user_id' => $ownStudent->id,
            'course_id' => $course->id,
            'student_name' => $ownStudent->name,
            'course_title' => $course->title,
            'template' => 'gasuns',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);

        Livewire::test(EditCertificate::class, ['record' => $certificate->id])
            ->fillForm(['user_id' => $foreign->id])
            ->call('save')
            ->assertHasFormErrors(['user_id']);

        $this->assertSame($ownStudent->id, $certificate->fresh()->user_id);
    }

    public function test_admin_can_issue_a_certificate_to_any_student(): void
    {
        $this->fakeSideEffects();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $course = Course::factory()->create(['title' => 'Админский курс сертификата']);
        $student = User::factory()->create(['name' => 'Студент без группы']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(CreateCertificate::class)
            ->fillForm([
                'user_id' => $student->id,
                'course_id' => $course->id,
                'student_name' => $student->name,
                'course_title' => $course->title,
                'document_type' => 'certificate',
                'template' => 'gasuns',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('certificates', [
            'user_id' => $student->id,
            'course_id' => $course->id,
        ]);
    }

    private function fakeSideEffects(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
    }

    /**
     * @return array{0: User, 1: Course, 2: User}
     */
    private function teacherCourse(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Курс преподавателя сертификата',
            'teacher_id' => $teacher->id,
        ]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $student = User::factory()->create(['name' => 'СвойУченикСертификата']);
        $student->groups()->attach($group->id);

        return [$teacherUser, $course, $student];
    }
}
