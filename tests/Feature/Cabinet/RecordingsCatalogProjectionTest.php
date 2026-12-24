<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecordingsCatalogProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_library_fetches_only_needed_course_columns_and_preserves_shelves(): void
    {
        config(['features.cabinet_hybrid' => true]);
        $student = User::factory()->create();
        $group = Group::factory()->create();
        $student->groups()->attach($group);

        $courses = [];
        foreach ([
            ['title' => 'Запись для просмотра', 'format' => 'recorded', 'is_completed' => false],
            ['title' => 'Завершённый курс', 'format' => 'live', 'is_completed' => true],
            ['title' => 'Курс пока не начат', 'format' => 'recorded', 'is_completed' => false],
        ] as $attrs) {
            $course = Course::factory()->create($attrs + ['is_active' => true, 'description' => str_repeat('Синтетическое описание. ', 200)]);
            $course->groups()->attach($group);
            $lessons = Lesson::factory()->count(4)->create([
                'course_id' => $course->id, 'group_id' => $group->id, 'is_free' => true,
                'homework_enabled' => false, 'homework_prompt' => null,
            ]);
            $courses[] = [$course, $lessons];
        }
        $student->completedLessons()->attach($courses[0][1]->first()->id);
        $student->completedLessons()->attach($courses[1][1]->pluck('id')->all());

        DB::enableQueryLog();
        try {
            $response = $this->actingAs($student)->get(route('student.library'))->assertOk();
            $queries = collect(DB::getQueryLog())->pluck('query')->map(
                fn (string $sql) => strtolower(str_replace(['"', '`'], '', $sql))
            )->filter(
                fn (string $sql) => str_contains($sql, 'from courses') && str_contains($sql, 'order by title')
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('select id, title, slug, format, is_completed from courses', $queries->first());

        $shelves = $response->viewData('shelves');
        foreach (['watching', 'completed', 'owned'] as $i => $key) {
            [$course] = $courses[$i];
            $card = $shelves[$key]->sole();
            $this->assertSame($course->id, $card->course->id);
            $this->assertSame(['id', 'title', 'slug', 'format', 'is_completed'], array_keys($card->course->getAttributes()));
            $this->assertSame([25, 100, 0][$i], $card->percent);
            $this->assertTrue($card->show_rail);
            $this->assertSame(route('student.course', $course->slug), $card->cta_url);
            $response->assertSee($course->title)->assertSee($card->cta_url, false);
        }
        $this->assertCount(0, $shelves['lapsed']);
        $this->assertSame($courses[0][0]->id, $response->viewData('ownershipOffer')->course->id);
        $this->assertSame(25, $response->viewData('ownershipOffer')->progress);
    }

    public function test_incomplete_library_progress_never_rounds_to_complete(): void
    {
        config(['features.cabinet_hybrid' => true]);
        $student = User::factory()->create();
        $group = Group::factory()->create();
        $student->groups()->attach($group);

        $course = Course::factory()->create([
            'title' => 'Синтетическая запись с 200 уроками',
            'format' => 'recorded',
            'is_completed' => false,
            'is_active' => true,
        ]);
        $course->groups()->attach($group);
        $lessons = Lesson::factory()->count(200)->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'is_free' => true,
            'homework_enabled' => false,
            'homework_prompt' => null,
        ]);
        $student->completedLessons()->attach($lessons->take(199)->pluck('id')->all());

        $response = $this->actingAs($student)->get(route('student.library'))->assertOk();
        $shelves = $response->viewData('shelves');
        $card = $shelves['watching']->sole();

        $this->assertSame($course->id, $card->course->id);
        $this->assertSame(199, $card->completed_lessons);
        $this->assertSame(200, $card->total_lessons);
        $this->assertSame(99, $card->percent);
        $this->assertTrue($card->show_rail);
        $this->assertSame(route('student.course', $course->slug), $card->cta_url);
        $this->assertCount(0, $shelves['completed']);

        $offer = $response->viewData('ownershipOffer');
        $this->assertSame($course->id, $offer->course->id);
        $this->assertSame(99, $offer->progress);
        $this->assertStringContainsString('99%', $offer->body);
        $response->assertSee('199 из 200 уроков')
            ->assertSee('style="width: 99%"', false);

        $student->completedLessons()->attach($lessons->last()->id);

        $completed = $this->actingAs($student)->get(route('student.library'))->assertOk();
        $shelves = $completed->viewData('shelves');
        $card = $shelves['completed']->sole();

        $this->assertSame($course->id, $card->course->id);
        $this->assertSame(200, $card->completed_lessons);
        $this->assertSame(200, $card->total_lessons);
        $this->assertSame(100, $card->percent);
        $this->assertCount(0, $shelves['watching']);
        $this->assertNull($completed->viewData('ownershipOffer'));
        $completed->assertSee('200 из 200 уроков')
            ->assertSee('style="width: 100%"', false);
    }
}
