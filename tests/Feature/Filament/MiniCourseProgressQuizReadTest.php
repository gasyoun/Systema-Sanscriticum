<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\CourseQuizAttempt;
use App\Models\User;
use App\Support\MiniCourseProgress;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MiniCourseProgressQuizReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_read_indexes_attempts_without_loading_answers(): void
    {
        Http::preventStrayRequests();
        config(['mini_courses.slug' => 'fixture-mini-course']);
        $course = Course::factory()->create(['slug' => 'fixture-mini-course']);
        $first = CourseQuiz::create(['course_id' => $course->id, 'block_number' => 1, 'title' => 'Первый тест']);
        $second = CourseQuiz::create(['course_id' => $course->id, 'block_number' => 2, 'title' => 'Второй тест']);
        $owner = User::factory()->create(['name' => 'Учебный участник']);
        $other = User::factory()->create();
        foreach ([$owner, $other] as $user) {
            $user->courses()->attach($course->id, ['status' => 'Записался', 'created_at' => now(), 'updated_at' => now()]);
        }

        $fixtureTime = Carbon::parse('2026-12-10 10:00:00');
        foreach ([
            [$owner, $first, 6, 8, true],
            [$owner, $first, 6, 9, true],
            [$owner, $first, 7, 10, false],
            [$other, $first, 2, 5, false],
            [$other, $second, 3, 5, true],
        ] as $i => [$user, $quiz, $score, $total, $passed]) {
            $attempt = new CourseQuizAttempt([
                'user_id' => $user->id,
                'course_quiz_id' => $quiz->id,
                'score' => $score,
                'total' => $total,
                'passed' => $passed,
                'answers' => ['fixture'],
            ]);
            $attempt->created_at = $fixtureTime->copy()->addMinutes($i);
            $attempt->save();
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]))
                ->get('/admin/mini-course-progress')
                ->assertOk()
                ->assertSee($owner->name)
                ->assertSee('6/9');

            $reads = collect(DB::getQueryLog())->pluck('query')
                ->filter(fn (string $sql): bool => str_contains(strtolower($sql), 'course_quiz_attempts'));
            $this->assertCount(1, $reads);
            $this->assertStringNotContainsString('select *', strtolower($reads->first()));
            $this->assertStringNotContainsString('answers', strtolower($reads->first()));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $rows = MiniCourseProgress::rows($course->id);
        $quiz = $rows[$owner->id]->quizzes[1];
        $this->assertSame(3, $quiz['attempts']);
        $this->assertTrue($quiz['passed']);
        $this->assertSame(6, $quiz['score']);
        $this->assertSame(9, $quiz['total']);
        $this->assertTrue($quiz['last_at']->equalTo($fixtureTime->copy()->addMinutes(2)));
        $this->assertSame(0, $rows[$owner->id]->quizzes[2]['attempts']);
        $this->assertSame(1, $rows[$other->id]->quizzes[1]['attempts']);
        $this->assertTrue($rows[$other->id]->quizzes[2]['passed']);
    }
}
