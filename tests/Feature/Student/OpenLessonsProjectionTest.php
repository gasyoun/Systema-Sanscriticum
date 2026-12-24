<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OpenLessonsProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_loads_only_displayed_lesson_columns_and_preserves_filters_and_order(): void
    {
        $student = User::factory()->create();
        $course = Course::factory()->create(['title' => 'Синтетический курс для открытых уроков']);

        $older = Lesson::factory()->for($course)->free()->create([
            'title' => 'Синтетический ранний урок',
            'topic' => 'Синтетическая тема раннего урока',
            'lesson_date' => '2026-01-01',
        ]);
        $first = Lesson::factory()->for($course)->free()->create([
            'title' => 'Синтетический первый урок',
            'topic' => 'Синтетическая тема одного урока',
            'lesson_date' => '2026-01-02',
        ]);
        $second = Lesson::factory()->for($course)->free()->create([
            'title' => 'Синтетический второй урок',
            'topic' => 'Синтетическая тема другого урока',
            'lesson_date' => '2026-01-02',
        ]);
        Lesson::factory()->for($course)->free()->unpublished()->create([
            'title' => 'Синтетический скрытый урок',
            'lesson_date' => '2026-01-03',
        ]);
        Lesson::factory()->for($course)->create([
            'title' => 'Синтетический платный урок',
            'lesson_date' => '2026-01-03',
        ]);

        // Populate unused heavy columns directly in the isolated test database;
        // do not run model callbacks for unrelated flashcard/homework features.
        DB::table('lessons')->whereIn('id', [$older->id, $first->id, $second->id])->update([
            'content_html' => str_repeat('synthetic body ', 1000),
            'flash_cards' => json_encode([str_repeat('synthetic flashcard ', 500)]),
            'homework_prompt' => str_repeat('synthetic homework ', 500),
            'attachments' => json_encode([str_repeat('synthetic attachment ', 100)]),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->actingAs($student)->get('/open-lessons')->assertOk();
            $queries = collect(DB::getQueryLog())->pluck('query')->map(
                fn (string $sql) => strtolower(str_replace(['"', '`'], '', $sql))
            )->filter(
                fn (string $sql) => str_contains($sql, 'from lessons')
                    && str_contains($sql, 'is_free')
                    && str_contains($sql, 'is_published')
                    && str_contains($sql, 'order by lesson_date desc, id desc')
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $queries);
        $this->assertStringContainsString(
            'select id, course_id, lesson_date, title, topic from lessons',
            $queries->first(),
        );

        $lessons = $response->viewData('lessons');
        $this->assertSame([$second->id, $first->id, $older->id], $lessons->pluck('id')->all());
        foreach ($lessons as $lesson) {
            $this->assertSame(['id', 'course_id', 'lesson_date', 'title', 'topic'], array_keys($lesson->getAttributes()));
            $this->assertTrue($lesson->relationLoaded('course'));
            $this->assertSame($course->id, $lesson->course->id);
            $this->assertSame(['id', 'title', 'slug'], array_keys($lesson->course->getAttributes()));
            $response->assertSee($lesson->title)
                ->assertSee($lesson->topic)
                ->assertSee($lesson->course->title)
                ->assertSee($lesson->lesson_date->translatedFormat('d F Y'))
                ->assertSee(route('student.lesson', ['slug' => $course->slug, 'lessonId' => $lesson->id]), false);
        }

        $response->assertDontSee('Синтетический скрытый урок')
            ->assertDontSee('Синтетический платный урок')
            ->assertSeeInOrder([$second->title, $first->title, $older->title]);
    }

    public function test_guest_access_remains_unchanged(): void
    {
        $this->get('/open-lessons')->assertRedirect('/login');
    }
}
