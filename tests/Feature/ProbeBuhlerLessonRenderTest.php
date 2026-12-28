<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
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

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.club_membership', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_three_tier_offer', true);
    }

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

    private function makeMember(User $student): void
    {
        $club = Course::factory()->create(['slug' => 'club']);

        Payment::create([
            'user_id' => $student->id,
            'course_id' => $club->id,
            'amount' => 2000,
            'tariff' => 'membership_club_1m',
            'status' => 'paid',
        ]);

        $this->assertTrue(
            ClubMembership::query()
                ->where('user_id', $student->id)
                ->where('tier_code', MembershipTier::Club)
                ->exists(),
        );
    }

    /** @test */
    public function it_reports_marker_presence_without_leaving_writes(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);
        $lessons = Lesson::where('course_id', $course->id)->orderBy('block_number')->get();
        $this->assertCount(count(BuhlerLessonPages::pages()), $lessons);
        $student = $this->pay(
            $course,
            (int) $lessons->min('block_number'),
            (int) $lessons->max('block_number'),
        );
        $this->makeMember($student);

        $before = $student->fresh()->last_activity_at;
        $viewsBefore = DB::table('lesson_views')->count();

        $output = new BufferedOutput;
        $exitCode = Artisan::call('buhler:probe-lesson', [
            'user_id' => $student->id,
        ], $output);
        $text = $output->fetch();

        $this->assertSame(0, $exitCode, $text);
        foreach ($lessons as $lesson) {
            $this->assertStringContainsString('lesson='.$lesson->id.' status=200', $text);
        }
        $this->assertStringContainsString('status=200', $text);
        $this->assertStringContainsString('missing=-', $text);
        $this->assertStringNotContainsString($student->name, $text);
        $this->assertStringNotContainsString('<', $text);

        // The probe dispatches a real request; none of its writes may survive.
        $this->assertEquals($before, $student->fresh()->last_activity_at);
        $this->assertSame($viewsBefore, DB::table('lesson_views')->count());
    }

    /** @test */
    public function a_missing_page_fails_the_batch_but_the_remaining_page_can_be_probed_explicitly(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);
        $lessons = Lesson::where('course_id', $course->id)->orderBy('block_number')->get();
        $student = $this->pay($course, (int) $lessons->min('block_number'), (int) $lessons->max('block_number'));
        $this->makeMember($student);
        $remaining = $lessons->firstOrFail();
        $missing = $lessons->last();
        $missing->delete();

        $this->artisan('buhler:probe-lesson', ['user_id' => $student->id])
            ->expectsOutputToContain('Bühler lesson selection mismatch')
            ->assertFailed();

        $this->artisan('buhler:probe-lesson', ['user_id' => $student->id, '--lesson' => $missing->id])
            ->assertFailed();

        $this->artisan('buhler:probe-lesson', ['user_id' => $student->id, '--lesson' => $remaining->id])
            ->expectsOutputToContain('lesson='.$remaining->id.' status=200')
            ->assertSuccessful();
    }

    /** @test */
    public function a_duplicate_title_cannot_replace_a_missing_page_in_the_batch(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);
        $lessons = Lesson::where('course_id', $course->id)->orderBy('block_number')->get();
        $student = $this->pay($course, (int) $lessons->min('block_number'), (int) $lessons->max('block_number'));
        $this->makeMember($student);
        $lessons->last()->update(['title' => $lessons->firstOrFail()->title]);

        $this->artisan('buhler:probe-lesson', ['user_id' => $student->id])
            ->expectsOutputToContain('Bühler lesson selection mismatch')
            ->assertFailed();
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

    /** @test */
    public function a_paid_non_member_fails_the_member_only_probe(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);
        $lessons = Lesson::where('course_id', $course->id)->get();
        $student = $this->pay(
            $course,
            (int) $lessons->min('block_number'),
            (int) $lessons->max('block_number'),
        );

        $this->artisan('buhler:probe-lesson', ['user_id' => $student->id])
            ->expectsOutputToContain('status=302')
            ->assertFailed();
    }
}
