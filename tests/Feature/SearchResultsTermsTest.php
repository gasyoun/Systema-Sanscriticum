<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class SearchResultsTermsTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_search_combines_topic_and_teacher_without_changing_index_visibility(): void
    {
        $teacher = Teacher::factory()->create(['name' => 'Эдгар Лейтан']);
        $other = Teacher::factory()->create(['name' => 'Другой преподаватель']);

        foreach ([
            ['A. Синтаксис Лейтан', 'terms-exact-first', $teacher->id, true],
            ['B. Синтаксис: учебная карточка', 'terms-split', $teacher->id, true],
            ['C. Синтаксис Лейтан', 'terms-exact-later', $teacher->id, true],
            ['D. Синтаксис: другой автор', 'terms-topic-only', $other->id, true],
            ['E. История языка', 'terms-teacher-only', $teacher->id, true],
            ['F. Синтаксис Лейтан', 'terms-unlisted', $teacher->id, false],
        ] as [$title, $slug, $teacherId, $visible]) {
            Course::factory()->create([
                'title' => $title,
                'slug' => $slug,
                'teacher_id' => $teacherId,
                'is_visible' => $visible,
            ]);
        }

        $expected = ['/k/terms-exact-first', '/k/terms-split', '/k/terms-exact-later'];
        foreach (['синтаксис Лейтан', 'Лейтан синтаксис'] as $query) {
            $this->get('/poisk/'.rawurlencode($query))
                ->assertOk()
                ->assertViewHas('courses', static fn (Collection $courses): bool => $courses->pluck('url')->all() === $expected
                );
        }

        $this->get('/poisk/'.rawurlencode('синтаксис Лейтан несуществующееслово'))
            ->assertOk()
            ->assertViewHas('courses', static fn (Collection $courses): bool => $courses->isEmpty());
    }
}
