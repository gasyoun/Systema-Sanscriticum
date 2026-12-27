<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseMaterialResource\Pages\CreateCourseMaterial;
use App\Filament\Resources\CourseMaterialResource\Pages\EditCourseMaterial;
use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Group;
use App\Models\Lesson;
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

final class CourseMaterialCourseGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['features.course_library' => true]);
    }

    public function test_teacher_cannot_save_a_visible_material_onto_another_teachers_course(): void
    {
        [$teacherUser, $own, $ownLesson, $foreign, $foreignLesson, $student] = $this->fixture();

        Livewire::actingAs($teacherUser)
            ->test(CreateCourseMaterial::class)
            ->fillForm([
                'course_id' => $foreign->id,
                'lesson_id' => null,
                'source_url' => 'https://example.test/foreign-course.pdf',
                'title' => 'Материал чужого курса',
                'is_visible' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['course_id']);

        $this->assertDatabaseMissing('course_materials', ['title' => 'Материал чужого курса']);

        $this->actingAs($student)
            ->get(route('student.course.library', $foreign->slug))
            ->assertOk()
            ->assertDontSee('Материал чужого курса');

        $this->assertNotNull($ownLesson->id);
        $this->assertNotNull($foreignLesson->id);
        $this->assertNotNull($own->id);
    }

    public function test_teacher_cannot_attach_another_courses_lesson(): void
    {
        [$teacherUser, $own, , , $foreignLesson] = $this->fixture();

        Livewire::actingAs($teacherUser)
            ->test(CreateCourseMaterial::class)
            ->fillForm([
                'course_id' => $own->id,
                'lesson_id' => $foreignLesson->id,
                'source_url' => 'https://example.test/foreign-lesson.pdf',
                'title' => 'Материал чужого урока',
                'is_visible' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['lesson_id']);

        $this->assertDatabaseMissing('course_materials', ['title' => 'Материал чужого урока']);
    }

    public function test_teacher_can_save_a_material_on_their_own_course_and_lesson(): void
    {
        [$teacherUser, $own, $ownLesson] = $this->fixture();

        Livewire::actingAs($teacherUser)
            ->test(CreateCourseMaterial::class)
            ->fillForm([
                'course_id' => $own->id,
                'lesson_id' => $ownLesson->id,
                'source_url' => 'https://example.test/own-lesson.pdf',
                'title' => 'Материал своего урока',
                'is_visible' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('course_materials', [
            'title' => 'Материал своего урока',
            'course_id' => $own->id,
            'lesson_id' => $ownLesson->id,
        ]);
    }

    public function test_teacher_cannot_move_an_existing_material_onto_another_course(): void
    {
        [$teacherUser, $own, $ownLesson, $foreign] = $this->fixture();

        $material = CourseMaterial::create([
            'course_id' => $own->id,
            'lesson_id' => $ownLesson->id,
            'title' => 'Свой материал',
            'source_url' => 'https://example.test/own.pdf',
            'is_visible' => true,
        ]);

        Livewire::actingAs($teacherUser)
            ->test(EditCourseMaterial::class, ['record' => $material->getRouteKey()])
            ->fillForm([
                'course_id' => $foreign->id,
                'lesson_id' => null,
                'source_url' => 'https://example.test/own.pdf',
                'title' => 'Свой материал',
                'is_visible' => true,
            ])
            ->call('save')
            ->assertHasFormErrors(['course_id']);

        $this->assertSame($own->id, $material->fresh()->course_id);
    }

    public function test_admin_cannot_attach_a_lesson_from_another_course(): void
    {
        [, $own, , , $foreignLesson] = $this->fixture();
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        Livewire::actingAs($admin)
            ->test(CreateCourseMaterial::class)
            ->fillForm([
                'course_id' => $own->id,
                'lesson_id' => $foreignLesson->id,
                'source_url' => 'https://example.test/admin-mismatch.pdf',
                'title' => 'Материал с чужим уроком',
                'is_visible' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['lesson_id']);

        $this->assertDatabaseMissing('course_materials', ['title' => 'Материал с чужим уроком']);
    }

    /**
     * @return array{0: User, 1: Course, 2: Lesson, 3: Course, 4: Lesson, 5: User}
     */
    private function fixture(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $own = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'title' => 'Свой курс библиотеки',
            'slug' => 'own-library-course',
            'is_active' => true,
        ]);
        $ownLesson = Lesson::factory()->for($own)->create([
            'title' => 'Свой урок библиотеки',
            'is_published' => true,
            'is_free' => true,
        ]);

        $foreignTeacher = Teacher::factory()->create();
        $foreign = Course::factory()->create([
            'teacher_id' => $foreignTeacher->id,
            'title' => 'Чужой курс библиотеки',
            'slug' => 'foreign-library-course',
            'is_active' => true,
        ]);
        $foreignLesson = Lesson::factory()->for($foreign)->create([
            'title' => 'Чужой урок библиотеки',
            'is_published' => true,
            'is_free' => true,
        ]);
        $group = Group::factory()->create();
        $foreign->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        return [$teacherUser, $own, $ownLesson, $foreign, $foreignLesson, $student];
    }
}
