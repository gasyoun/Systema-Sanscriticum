<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseQuizResource;
use App\Filament\Resources\CourseQuizResource\Pages\ListCourseQuizzes;
use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

final class CourseQuizListOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_sorting_by_course_name_keeps_each_courses_stages_in_order(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'quiz-order@example.test']);
        $a = Course::factory()->create(['title' => 'Ведическая фонетика', 'teacher_id' => $teacher->id]);
        $b = Course::factory()->create(['title' => 'Классический синтаксис', 'teacher_id' => $teacher->id]);
        $sameTitle = Course::factory()->create(['title' => $a->title, 'teacher_id' => $teacher->id]);
        $quiz = static fn (Course $course, int $stage): CourseQuiz => CourseQuiz::create([
            'course_id' => $course->id,
            'block_number' => $stage,
            'title' => 'Этап '.$stage,
        ]);
        $a3 = $quiz($a, 3);
        $b2 = $quiz($b, 2);
        $same2 = $quiz($sameTitle, 2);
        $a1 = $quiz($a, 1);
        $same1 = $quiz($sameTitle, 1);
        $a2 = $quiz($a, 2);
        $b1 = $quiz($b, 1);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        DB::enableQueryLog();
        $this->get(CourseQuizResource::getUrl('index'))->assertOk()
            ->assertSeeText('Ведическая фонетика')
            ->assertSeeText('Классический синтаксис');
        $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($sql) => strtolower(str_replace(['"', chr(96)], '', $sql)));
        DB::disableQueryLog();
        $this->assertTrue($queries->contains(fn ($sql) => str_starts_with($sql, 'select id, title, teacher_id from courses')));

        Livewire::test(ListCourseQuizzes::class)
            ->call('sortTable', 'course.title', 'asc')
            ->assertCanSeeTableRecords([$a1, $a2, $a3, $same1, $same2, $b1, $b2], inOrder: true)
            ->call('sortTable', 'course.title', 'desc')
            ->assertCanSeeTableRecords([$b1, $b2, $a1, $a2, $a3, $same1, $same2], inOrder: true)
            ->filterTable('course', (string) $a->id)
            ->call('sortTable', 'block_number', 'desc')
            ->assertCanSeeTableRecords([$a3, $a2, $a1], inOrder: true)
            ->assertCanNotSeeTableRecords([$same1, $same2, $b1, $b2]);
    }

    public function test_teacher_listing_keeps_primary_and_co_taught_courses_only(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::factory()->create();
        $other = Teacher::factory()->create();
        $primary = Course::factory()->create(['title' => 'Учебный основной курс', 'teacher_id' => $teacher->id]);
        $coTaught = Course::factory()->create(['title' => 'Учебный совместный курс', 'teacher_id' => $other->id]);
        $coTaught->teachers()->attach($teacher);
        $foreign = Course::factory()->create(['title' => 'Учебный чужой курс', 'teacher_id' => $other->id]);
        foreach ([$primary, $coTaught, $foreign] as $course) {
            CourseQuiz::create(['course_id' => $course->id, 'block_number' => 1, 'title' => 'Учебный квиз '.$course->id]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $response = $this->get(CourseQuizResource::getUrl('index'))->assertOk();
        $response->assertSeeText('Учебный основной курс')->assertSeeText('Учебный совместный курс');
        $response->assertDontSeeText('Учебный квиз '.$foreign->id);
    }
}
