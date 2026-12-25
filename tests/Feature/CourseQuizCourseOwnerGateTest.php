<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseQuizResource;
use App\Filament\Resources\CourseQuizResource\Pages\EditCourseQuiz;
use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseQuizCourseOwnerGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_quiz_form_hides_a_course_they_do_not_teach(): void
    {
        [$teacherUser, $course, $quiz] = $this->teacherQuiz();
        $foreign = Course::factory()->create(['title' => 'ЧужойКурсКвиза8844']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = $this->actingAs($teacherUser)
            ->get(CourseQuizResource::getUrl('edit', ['record' => $quiz]))
            ->assertOk();

        $this->assertStringContainsString($course->title, $page->getContent());
        $this->assertStringNotContainsString($foreign->title, $page->getContent());
    }

    public function test_teacher_cannot_move_a_quiz_onto_another_teachers_course(): void
    {
        [$teacherUser, $course, $quiz] = $this->teacherQuiz();
        $foreign = Course::factory()->create(['title' => 'Чужой курс для переноса квиза']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourseQuiz::class, ['record' => $quiz->id])
            ->fillForm([
                'course_id' => $foreign->id,
                'block_number' => 1,
                'title' => 'Квиз своего курса',
                'pass_score' => 60,
                'is_active' => true,
            ])
            ->call('save')
            ->assertHasFormErrors(['course_id']);

        $this->assertSame($course->id, $quiz->fresh()->course_id);
    }

    public function test_teacher_can_still_rename_a_quiz_of_their_course(): void
    {
        [$teacherUser, $course, $quiz] = $this->teacherQuiz();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourseQuiz::class, ['record' => $quiz->id])
            ->fillForm([
                'course_id' => $course->id,
                'block_number' => 1,
                'title' => 'Квиз после правки',
                'pass_score' => 60,
                'is_active' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Квиз после правки', $quiz->fresh()->title);
        $this->assertSame($course->id, $quiz->fresh()->course_id);
    }

    public function test_admin_can_move_a_quiz_to_another_course(): void
    {
        [, , $quiz] = $this->teacherQuiz();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $other = Course::factory()->create(['title' => 'Курс администратора для квиза']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(EditCourseQuiz::class, ['record' => $quiz->id])
            ->fillForm([
                'course_id' => $other->id,
                'block_number' => 1,
                'title' => 'Квиз своего курса',
                'pass_score' => 60,
                'is_active' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($other->id, $quiz->fresh()->course_id);
    }

    /**
     * @return array{0: User, 1: Course, 2: CourseQuiz}
     */
    private function teacherQuiz(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'СвойКурсКвиза',
            'teacher_id' => $teacher->id,
        ]);
        $quiz = CourseQuiz::create([
            'course_id' => $course->id,
            'block_number' => 1,
            'title' => 'Квиз своего курса',
            'pass_score' => 60,
            'is_active' => true,
        ]);

        return [$teacherUser, $course, $quiz];
    }
}
