<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\MiniCourseProgress;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class MiniCourseProgressUnknownDatesTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private User $undated;

    private User $dated;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-25 12:00', 'Europe/Moscow'));
        Http::fake();
        Queue::fake();
        $this->course = Course::factory()->create(['slug' => 'sample-mini-course']);
        config(['mini_courses.slug' => $this->course->slug]);
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $this->undated = User::factory()->create(['name' => 'Undated']);
        $this->dated = User::factory()->create(['name' => 'Dated']);
        foreach ([[$this->undated, null], [$this->dated, '2026-10-17 09:00:00']] as [$student, $at]) {
            DB::table('course_user')->insert(['course_id' => $this->course->id, 'user_id' => $student->id, 'created_at' => $at]);
        }
    }

    public function test_enrollment_table_and_csv_leave_the_unknown_date_empty(): void
    {
        $notEnrolled = User::factory()->create();
        $table = Livewire::test(MiniCourseProgress::class)
            ->assertCanSeeTableRecords([$this->undated, $this->dated])->assertCanNotSeeTableRecords([$notEnrolled]);
        $csv = $table->callAction('export')->assertFileDownloaded('mini-course-progress-2026-10-25.csv');
        $lines = preg_split('/\r?\n/', trim(base64_decode($csv->effects['download']['content'], true)));
        $rows = collect(array_slice($lines, 1))->map(fn (string $line): array => str_getcsv($line, ';', '"', ''))->keyBy(0);

        $this->assertSame('2026-10-17', $rows['Dated'][6]);
        $this->assertSame('', $rows['Undated'][6]);
        $table->assertTableColumnStateSet('enrolled_at', '17.10.26', $this->dated)
            ->assertTableColumnStateSet('enrolled_at', null, $this->undated);
        $this->assertDatabaseHas('course_user', ['user_id' => $this->undated->id, 'created_at' => null]);
    }

    public function test_a_completed_lesson_without_a_timestamp_keeps_its_checkmark_without_a_made_up_date(): void
    {
        foreach (['Undated lesson' => null, 'Dated lesson' => '2026-10-19 18:00:00'] as $title => $at) {
            $lesson = Lesson::factory()->for($this->course)->create(['title' => $title]);
            DB::table('lesson_user')->insert(['user_id' => $this->undated->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'updated_at' => $at]);
        }

        Lesson::factory()->for($this->course)->create(['title' => 'Pending lesson']);
        $modal = Livewire::test(MiniCourseProgress::class)->mountTableAction('details', $this->undated);
        $details = (new Crawler($modal->html()))->filter('.mini-course-progress-details');
        $row = fn (string $title): string => $details->filterXPath('.//span[normalize-space(.)="'.$title.'"]/parent::div')->text();
        $this->assertSame('✓ Dated lesson 19.10.26', $row('Dated lesson'));
        $this->assertSame('○ Pending lesson', $row('Pending lesson'));
        $this->assertSame('✓ Undated lesson', $row('Undated lesson'));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
