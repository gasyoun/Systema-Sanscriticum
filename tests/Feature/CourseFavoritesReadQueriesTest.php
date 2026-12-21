<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\CourseWaitlistItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class CourseFavoritesReadQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_my_list_resolves_waitlist_titles_in_one_query_and_preserves_links_and_order(): void
    {
        config(['features.course_favorites' => true]);
        Http::preventStrayRequests();
        $student = User::factory()->create(['role' => null]);
        $visible = Course::factory()->create(['title' => 'Синтетический курс', 'is_visible' => true]);
        $hidden = Course::factory()->create(['title' => 'Моя архивная карточка', 'is_visible' => false]);
        $expected = [];
        foreach ([$visible, $hidden] as $course) {
            CourseFavorite::query()->create(['user_id' => $student->id, 'course_id' => $course->id]);
            $expected[] = ['c:'.$course->id, $course->title, $course->is_visible
                ? route('shop.course.show', $course->slug)
                : null];
        }

        $announce = [
            'fixture-first' => 'Первый анонс',
            'fixture-second' => 'Второй анонс',
            'fixture-empty-title' => '',
            'fixture-bridged' => 'Заголовок анонса, не курса',
        ];
        foreach ($announce as $slug => $title) {
            $this->announcement($slug, $title, $slug === 'fixture-bridged' ? $visible->id : null);
        }
        $this->announcement('fixture-legacy-case', 'Название с точным сравнением БД');
        foreach (['fixture-missing-row', 'FIXTURE-LEGACY-CASE'] as $slug) {
            // Derive the original lookup result from this database's own collation.
            $announce[$slug] = CourseWaitlistItem::query()->where('slug', $slug)->value('course_title') ?? $slug;
        }
        foreach ($announce as $slug => $title) {
            CourseFavorite::query()->create(['user_id' => $student->id, 'waitlist_slug' => $slug]);
            $expected[] = ['w:'.$slug, $title, route('shop.waitlist')];
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->actingAs($student)->getJson('/favorites');
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $response->assertOk()->assertJsonPath('ok', true);
        $items = $response->json('data');
        self::assertSame(array_reverse($expected), array_map(
            static fn (array $row): array => [$row['key'], $row['title'], $row['url']],
            $items,
        ));
        self::assertNull(collect($items)->firstWhere('key', 'w:fixture-bridged')['course_id']);
        $this->assertDatabaseCount('course_favorites', count($expected));

        $waitlistReads = array_filter(
            $log,
            static fn (array $query): bool => preg_match('/\bcourse_waitlist_items\b/i', $query['query']) === 1,
        );
        self::assertCount(1, $waitlistReads, 'Read all favorite announcement titles together.');
    }

    private function announcement(string $slug, string $title, ?int $courseId = null): void
    {
        CourseWaitlistItem::query()->create([
            'slug' => $slug,
            'course_title' => $title,
            'course_id' => $courseId,
            'teacher_name' => 'Учебная фикстура',
        ]);
    }
}
