<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\MiniCourseProgress;
use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\CourseQuizAttempt;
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

final class MiniCourseProgressEnrollmentSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_enrollment_sort_changes_record_order_and_respects_the_final_filter(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['mini_courses.slug' => 'enrollment-sort-fixture']);
        $course = Course::factory()->create(['slug' => 'enrollment-sort-fixture', 'is_active' => true]);
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        // Creation order deliberately differs from enrollment order.
        $late = User::factory()->create(['name' => 'Fixture late']);
        $firstTie = User::factory()->create(['name' => 'Fixture tied first']);
        $early = User::factory()->create(['name' => 'Fixture early']);
        $secondTie = User::factory()->create(['name' => 'Fixture tied second']);
        foreach ([
            [$late, '2031-02-20 11:00:00'],
            [$firstTie, '2031-01-18 11:00:00'],
            [$early, '2031-01-03 11:00:00'],
            [$secondTie, '2031-01-18 11:00:00'],
        ] as [$student, $date]) {
            $student->courses()->attach($course->id, ['status' => 'Записался', 'created_at' => $date, 'updated_at' => $date]);
        }
        $outside = User::factory()->create(['name' => 'Fixture not enrolled']);

        $quiz = CourseQuiz::create(['course_id' => $course->id, 'block_number' => 6, 'title' => 'Итог']);
        foreach ([$late, $early, $secondTie] as $student) {
            CourseQuizAttempt::create([
                'user_id' => $student->id,
                'course_quiz_id' => $quiz->id,
                'score' => 1,
                'total' => 1,
                'passed' => true,
                'answers' => [],
            ]);
        }

        $enrollments = DB::table('course_user')->orderBy('user_id')->get()->toArray();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        $page = Livewire::test(MiniCourseProgress::class)->assertSuccessful()
            ->assertCanSeeTableRecords([$late, $firstTie, $secondTie, $early], inOrder: true)
            ->assertCanNotSeeTableRecords([$outside])
            ->sortTable('enrolled_at', 'asc')
            ->assertCanSeeTableRecords([$early, $firstTie, $secondTie, $late], inOrder: true);
        $this->assertSame([$early->id, $firstTie->id, $secondTie->id, $late->id], $page->instance()->getTableRecords()->pluck('id')->all());

        $page->filterTable('final', 'passed')
            ->assertCanSeeTableRecords([$early, $secondTie, $late], inOrder: true)
            ->assertCanNotSeeTableRecords([$firstTie, $outside])
            ->sortTable('enrolled_at', 'desc')
            ->assertCanSeeTableRecords([$late, $secondTie, $early], inOrder: true)
            ->removeTableFilter('final')
            ->assertCanSeeTableRecords([$late, $firstTie, $secondTie, $early], inOrder: true)
            ->searchTable('Fixture tied')
            ->assertCanSeeTableRecords([$firstTie, $secondTie], inOrder: true)
            ->assertCanNotSeeTableRecords([$late, $early, $outside]);

        $this->assertEquals($enrollments, DB::table('course_user')->orderBy('user_id')->get()->toArray());
        $this->assertDatabaseCount('course_quiz_attempts', 3);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }
}
