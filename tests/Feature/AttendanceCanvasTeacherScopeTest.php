<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\AttendanceDashboard;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AttendanceCanvasTeacherScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.attendance_dashboard' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_teacher_canvas_omits_another_teachers_grammar(): void
    {
        [$ownTeacher, $ownUser, $foreignCourse, $ownCourse] = $this->twoGrammars();

        $this->actingAs($ownUser);

        $transfer = (new AttendanceDashboard)->canvasTransfer()['rows'];
        $courses = array_column($transfer, 'course');
        $groups = array_column($transfer, 'group');

        $this->assertContains($ownCourse->title, $courses);
        $this->assertNotContains($foreignCourse->title, $courses);
        $this->assertNotContains('Чужая группа зонд', $groups);

        $timings = (new AttendanceDashboard)->canvasTimings();
        $this->assertSame(1, $timings['without']);
        $this->assertSame([], $timings['rows']);

        $page = Livewire::actingAs($ownUser)->test(AttendanceDashboard::class);
        $page->call('canvasTransfer');
        $returned = json_encode($page->effects['returns'] ?? [], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($ownCourse->title, (string) $returned);
        $this->assertStringNotContainsString($foreignCourse->title, (string) $returned);
        $this->assertStringNotContainsString('Чужая группа зонд', (string) $returned);

        $this->assertSame($ownTeacher->id, $ownUser->teacher_id);
    }

    public function test_co_teacher_sees_the_shared_grammar_and_admin_sees_both(): void
    {
        [, , $foreignCourse, $ownCourse] = $this->twoGrammars();
        $coTeacher = Teacher::factory()->create();
        $foreignCourse->teachers()->attach($coTeacher->id);
        $coUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $coTeacher->id,
        ]);

        $this->actingAs($coUser);
        $coCourses = array_column((new AttendanceDashboard)->canvasTransfer()['rows'], 'course');
        $this->assertSame([$foreignCourse->title], $coCourses);
        $this->assertSame(1, (new AttendanceDashboard)->canvasTimings()['without']);

        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $this->actingAs($admin);
        $adminCourses = array_column((new AttendanceDashboard)->canvasTransfer()['rows'], 'course');
        $this->assertContains($ownCourse->title, $adminCourses);
        $this->assertContains($foreignCourse->title, $adminCourses);
        $this->assertSame(2, (new AttendanceDashboard)->canvasTimings()['without']);
    }

    public function test_teacher_without_a_teacher_row_sees_no_canvas_courses(): void
    {
        $this->twoGrammars();
        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => null,
        ]);

        $this->actingAs($teacher);

        $this->assertSame([], (new AttendanceDashboard)->canvasTransfer()['rows']);
        $this->assertSame(0, (new AttendanceDashboard)->canvasTimings()['without']);
    }

    /** @return array{Teacher, User, Course, Course} */
    private function twoGrammars(): array
    {
        $ownTeacher = Teacher::factory()->create();
        $foreignTeacher = Teacher::factory()->create();
        $ownUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $ownTeacher->id,
        ]);

        $ownCourse = $this->grammar('Грамматика по Кочергиной своя', $ownTeacher, 'Своя группа', 3);
        $foreignCourse = $this->grammar('Грамматика по Кочергиной чужая', $foreignTeacher, 'Чужая группа зонд', 8);

        return [$ownTeacher, $ownUser, $foreignCourse, $ownCourse];
    }

    private function grammar(string $title, Teacher $teacher, string $groupName, int $lesson): Course
    {
        $course = Course::factory()->create([
            'title' => $title,
            'teacher_id' => $teacher->id,
            'is_active' => true,
            'is_visible' => true,
        ]);
        $course->groups()->attach(Group::factory()->create(['name' => $groupName])->id);
        Lesson::create([
            'title' => 'Кочергина '.$lesson.' (читка)',
            'course_id' => $course->id,
            'lesson_date' => now()->subDay()->format('Y-m-d H:i:s'),
        ]);

        return $course;
    }
}
