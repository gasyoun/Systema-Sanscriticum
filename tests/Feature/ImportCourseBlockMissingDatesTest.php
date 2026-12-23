<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Schedule;
use App\Support\CourseNameResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportCourseBlockMissingDatesTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-06 12:00:00'));
        config(['services.n8n.schedule_sheet_webhook' => '']);
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->app->instance(CourseNameResolver::class, new CourseNameResolver(Storage::disk('local')->path('no-aliases.csv')));
        $this->course = Course::factory()->create(['title' => 'Fixture CSV calendar']);
    }

    private function block(int $number, ?string $start, ?string $end): CourseBlock
    {
        return CourseBlock::factory()->create([
            'number' => $number, 'course_id' => $this->course->id, 'starts_at' => $start, 'ends_at' => $end,
        ]);
    }

    private function import(string $rows, bool $dryRun = false): string
    {
        $disk = Storage::disk('local');
        $disk->put('blocks.csv', "ID,Название курса,Блок,Начало,Конец\n".$rows);
        $this->assertSame(0, Artisan::call('blocks:import-csv', [
            'path' => $disk->path('blocks.csv'), '--dry-run' => $dryRun,
        ]));

        return Artisan::output();
    }

    public function test_filling_a_missing_end_keeps_the_manual_start_and_the_future_lesson(): void
    {
        $block = $this->block(1, '2027-01-10 09:00:00', null);
        $lesson = Schedule::create([
            'title' => 'Fixture scheduled session', 'course_id' => $this->course->id,
            'start' => '2027-01-20 09:00:00', 'end' => '2027-01-20 11:00:00',
        ]);
        $csv = "1,Fixture CSV calendar,1,17.01.2027,02.02.2027\n";
        $this->import($csv, dryRun: true);
        $this->assertNull($block->fresh()->ends_at);
        $this->import($csv);

        $this->assertSame('2027-01-20 09:00:00', $lesson->fresh()->start->toDateTimeString());
        $this->assertSame('2027-01-20 11:00:00', $lesson->fresh()->end->toDateTimeString());
        $this->assertSame('2027-01-10 09:00:00', $block->fresh()->starts_at->toDateTimeString());
        $this->assertSame('2027-02-02 23:59:59', $block->fresh()->ends_at->toDateTimeString());
        Http::assertNothingSent();
    }

    public function test_missing_starts_are_filled_without_replacing_saved_ends(): void
    {
        $block = $this->block(1, null, '2027-01-30 15:45:00');
        $filled = $this->block(2, '2027-01-15 10:00:00', '2027-01-30 16:00:00');
        $empty = $this->block(3, null, null);
        $this->import(implode("\n", array_map(
            fn (int $number) => "0,Fixture CSV calendar,{$number},12.01.2027,02.02.2027",
            [1, 2, 3, 4]
        )));
        $this->assertSame('2027-01-30 15:45:00', $block->fresh()->ends_at->toDateTimeString());
        $this->assertSame('2027-01-12 00:00:00', $block->fresh()->starts_at->toDateTimeString());
        $this->assertSame('2027-01-15 10:00:00', $filled->fresh()->starts_at->toDateTimeString());
        $this->assertSame('2027-01-30 16:00:00', $filled->fresh()->ends_at->toDateTimeString());
        $this->assertSame('2027-01-12 00:00:00', $empty->fresh()->starts_at->toDateTimeString());
        $this->assertSame('2027-02-02 23:59:59', $empty->fresh()->ends_at->toDateTimeString());
        $this->assertDatabaseHas('course_blocks', ['course_id' => $this->course->id, 'number' => 4, 'starts_at' => '2027-01-12 00:00:00', 'ends_at' => '2027-02-02 23:59:59']);
    }

    public function test_a_csv_boundary_that_conflicts_with_a_saved_date_is_reported_and_left_unapplied(): void
    {
        $block = $this->block(1, null, '2027-01-15 12:00:00');
        $csv = "1,Fixture CSV calendar,1,17.01.2027,02.02.2027\n";
        foreach ([true, false] as $dryRun) {
            $output = $this->import($csv, $dryRun);
            $this->assertNull($block->fresh()->starts_at);
            $this->assertSame('2027-01-15 12:00:00', $block->fresh()->ends_at->toDateTimeString());
            $this->assertStringContainsString('row 2:', $output);
        }

        $invalid = $this->import("2,Fixture CSV calendar,2,23.01.2027,18.01.2027\n");
        $this->assertStringContainsString('row 2:', $invalid);
        $this->assertDatabaseMissing('course_blocks', ['course_id' => $this->course->id, 'number' => 2]);
    }
}
