<?php

declare(strict_types=1);

namespace Tests\Feature\Transcripts;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TranscriptQueueLimitTest extends TestCase
{
    use RefreshDatabase;

    private function pending(Course $course, string $title, string $date): Lesson
    {
        return Lesson::factory()->create([
            'course_id' => $course->id, 'title' => $title, 'lesson_date' => $date,
            'youtube_url' => 'https://media.example.test/fixture', 'transcript_file' => null,
        ]);
    }

    /** @return array<string,array{string}> */
    public static function noCapacity(): array
    {
        return ['zero' => ['0'], 'negative' => ['-1']];
    }

    #[DataProvider('noCapacity')]
    public function test_a_non_positive_budget_lists_nothing_in_either_format(string $limit): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $course = Course::factory()->create();
        $this->pending($course, 'Fixture pending lesson', '2027-01-11');
        $this->pending($course, 'Fixture later lesson', '2027-01-12');

        $this->assertSame(0, Artisan::call('lessons:transcript-queue', ['--limit' => $limit]));
        $this->assertSame([], json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(0, Artisan::call('lessons:transcript-queue', ['--limit' => $limit, '--format' => 'table']));
        $output = Artisan::output();
        $this->assertStringContainsString('Всего: 0', $output);
        $this->assertStringNotContainsString('Fixture pending lesson', $output);
        $this->assertDatabaseCount('lessons', 2);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_omitting_the_limit_and_requesting_one_preserve_selection_and_order(): void
    {
        $course = Course::factory()->create();
        $second = $this->pending($course, 'Fixture second', '2027-01-12');
        $first = $this->pending($course, 'Fixture first', '2027-01-11');
        $this->pending(Course::factory()->create(), 'Different course', '2027-01-01');
        $finished = $this->pending($course, 'Already transcribed', '2027-01-01');
        $finished->updateQuietly(['transcript_file' => 'fixture/already-done.json']);
        $filter = ['--course' => [$course->id]];

        $this->assertSame(0, Artisan::call('lessons:transcript-queue', $filter));
        $this->assertSame([$first->id, $second->id], array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'lesson_id'));
        $this->assertSame(0, Artisan::call('lessons:transcript-queue', $filter + ['--limit' => '1']));
        $this->assertSame([$first->id], array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'lesson_id'));
    }
}
