<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Database\Seeders\BuhlerLessonPagesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

final class ProbeBuhlerLessonRenderTest extends TestCase
{
    use RefreshDatabase;

    private function seedCourse(): Course
    {
        return Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG,
            'title' => 'Грамматика по Бюлеру',
            'is_visible' => true,
            'is_active' => true,
        ]);
    }

    private function pay(Course $course, int $startBlock, int $endBlock): User
    {
        $student = User::factory()->create();
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 4800,
            'tariff' => 'block_'.$startBlock.'-'.$endBlock,
            'status' => 'paid',
            'start_block' => $startBlock,
            'end_block' => $endBlock,
        ]);

        return $student;
    }

    /** @test */
    public function it_reports_marker_presence_without_leaving_writes(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);
        $lessons = Lesson::where('course_id', $course->id)->orderBy('block_number')->get();
        $lesson = $lessons->firstOrFail();
        $student = $this->pay(
            $course,
            (int) $lessons->min('block_number'),
            (int) $lessons->max('block_number'),
        );

        $before = $student->fresh()->last_activity_at;
        $viewsBefore = DB::table('lesson_views')->count();

        $output = new BufferedOutput();
        $exitCode = Artisan::call('buhler:probe-lesson', [
            'user_id' => $student->id,
        ], $output);
        $text = $output->fetch();

        $this->assertSame(0, $exitCode, $text);
        $this->assertStringContainsString('lesson='.$lesson->id, $text);
        $this->assertStringContainsString('status=200', $text);
        $this->assertStringContainsString('missing=-', $text);
        $this->assertStringNotContainsString($student->name, $text);
        $this->assertStringNotContainsString('<', $text);

        // The probe dispatches a real request; none of its writes may survive.
        $this->assertEquals($before, $student->fresh()->last_activity_at);
        $this->assertSame($viewsBefore, DB::table('lesson_views')->count());
    }

    /** @test */
    public function an_unpaid_student_fails_without_printing_the_page(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);
        $lesson = Lesson::where('course_id', $course->id)->firstOrFail();
        $student = User::factory()->create();

        $this->artisan('buhler:probe-lesson', ['user_id' => $student->id])
            ->expectsOutputToContain('status=302')
            ->assertFailed();
    }
}
