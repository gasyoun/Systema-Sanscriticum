<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TeacherFacetTest extends TestCase
{
    use RefreshDatabase;

    public function test_hyphenated_two_word_teacher_name_resolves_in_prepodavatel_facet(): void
    {
        $teacher = Teacher::factory()->create(['name' => 'Анна-Мария']);
        $course = Course::factory()->create([
            'title' => 'Курс Анны-Марии',
            'teacher_id' => $teacher->id,
        ]);
        $otherCourse = Course::factory()->create([
            'title' => 'Контрольный курс другого преподавателя',
        ]);

        $this->get('/online/prepodavatel/'.rawurlencode('Анна-Мария'))
            ->assertOk()
            ->assertSee($course->title)
            ->assertDontSee($otherCourse->title);
    }

    public function test_hyphen_url_prefers_exact_spaced_name_when_both_names_exist(): void
    {
        $hyphenated = Teacher::factory()->create(['name' => 'Анна-Мария']);
        $spaced = Teacher::factory()->create(['name' => 'Анна Мария']);
        $hyphenatedCourse = Course::factory()->create([
            'title' => 'Курс дефисного преподавателя',
            'teacher_id' => $hyphenated->id,
        ]);
        $spacedCourse = Course::factory()->create([
            'title' => 'Курс пробельного преподавателя',
            'teacher_id' => $spaced->id,
        ]);

        $this->get('/online/prepodavatel/'.rawurlencode('Анна-Мария'))
            ->assertOk()
            ->assertSee($spacedCourse->title)
            ->assertDontSee($hyphenatedCourse->title);
    }
}
