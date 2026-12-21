<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\HindiTgCuratedPractice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HindiTgCuratedPracticeReadQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_linked_lesson_rows_are_loaded_together_without_reordering_items(): void
    {
        Http::preventStrayRequests();
        $hindi = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $course = Course::factory()->create(['slug' => 'hindi-synthetic-batch', 'is_active' => true]);
        $course->categories()->attach($hindi);
        $group = Group::factory()->create();
        $course->groups()->attach($group);
        $student = User::factory()->create(['role' => null]);
        $student->groups()->attach($group);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'full',
            'status' => 'paid',
        ]));
        $ids = Lesson::factory()->count(2)->for($course)->create([
            'block_number' => 1,
            'is_free' => false,
            'is_published' => true,
        ])->modelKeys();
        $rows = [];
        for ($number = 1; $number <= 12; $number++) {
            $rows[] = [
                'id' => 'fixture-'.$number,
                'type' => 'translate',
                'prompt' => 'Синтетическое упражнение '.$number,
                'answer' => 'यह पुस्तक है',
                'lesson_id' => $number % 3 === 0 ? null : $ids[$number % 2],
            ];
        }

        $fixture = tempnam(sys_get_temp_dir(), 'hindi-practice-test-');
        self::assertIsString($fixture);
        try {
            file_put_contents($fixture, json_encode(['items' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $items = app(HindiTgCuratedPractice::class)->itemsFor($student, $fixture);
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
        } finally {
            unlink($fixture);
        }

        self::assertSame(array_column($rows, 'id'), array_column($items, 'id'));
        self::assertSame(array_column($rows, 'prompt'), array_column($items, 'prompt'));
        self::assertSame(array_column($rows, 'lesson_id'), array_column($items, 'lesson_id'));
        $lessonLoads = array_filter($queries, static function (array $query): bool {
            $sql = str_replace(['"', chr(96)], '', $query['query']);

            return preg_match('/\bfrom lessons where lessons\.id\s+(?:=|in\s*\()/i', $sql) === 1;
        });
        self::assertCount(1, $lessonLoads, 'Fetch the rows by lesson ID in one query.');
    }
}
