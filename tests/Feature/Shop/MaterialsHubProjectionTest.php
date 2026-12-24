<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MaterialsHubProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_cards_project_only_the_fields_used_by_the_view(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create(['title' => 'Учебный курс', 'is_visible' => true]);
        Lesson::factory()->for($course)->create([
            'title' => 'Первое открытое занятие',
            'is_preview' => true,
            'is_published' => true,
            'sort_order' => 1,
            'duration_seconds' => 465,
        ]);
        Lesson::factory()->for($course)->create([
            'title' => 'Второе открытое занятие',
            'is_preview' => true,
            'is_published' => true,
            'sort_order' => 2,
        ]);
        Lesson::factory()->for($course)->create([
            'title' => 'Учебная видеобеседа',
            'is_free' => true,
            'is_published' => true,
            'show_on_main' => true,
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'duration_seconds' => 125,
        ]);

        DB::enableQueryLog();
        $this->get('/online/materialy')->assertOk()
            ->assertSee('Первое открытое занятие')
            ->assertDontSee('Второе открытое занятие')
            ->assertSee('Учебная видеобеседа')
            ->assertSee('7:45')
            ->assertSee('2:05')
            ->assertSee(route('shop.course.preview', $course->slug), false)
            ->assertSee('https://www.youtube.com/watch?v=dQw4w9WgXcQ', false);

        $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($sql) => strtolower(str_replace(['"', '\x60'], '', $sql)));
        DB::disableQueryLog();
        $this->assertTrue($queries->contains(fn ($sql) => str_starts_with($sql, 'select id, course_id, title, youtube_url, rutube_url, video_url, duration_seconds, lesson_date from lessons')), $queries->implode("\n"));
        $this->assertTrue($queries->contains(fn ($sql) => str_starts_with($sql, 'select id, course_id, title, duration_seconds, lesson_date from lessons')));
        $this->assertTrue($queries->contains(fn ($sql) => str_starts_with($sql, 'select id, slug, title, image_path, created_at from courses')));
    }
}
