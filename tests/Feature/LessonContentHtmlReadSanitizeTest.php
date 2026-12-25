<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LessonContentHtmlReadSanitizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_eloquent_save_strips_script_from_the_lesson_page(): void
    {
        [$student, $course, $lesson] = $this->freeLesson(
            '<p>Безопасный абзац</p><script>alert(1)</script><img src="x" onerror="alert(2)">'
        );

        $this->assertStringNotContainsString('<script', (string) $lesson->fresh()->content_html);
        $this->assertStringNotContainsString('onerror', (string) $lesson->fresh()->content_html);

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('Безопасный абзац', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('onerror="alert(2)"', false);
    }

    public function test_lesson_page_sanitizes_html_stored_outside_the_model(): void
    {
        [$student, $course, $lesson] = $this->freeLesson('<p>Черновик</p>');

        DB::table('lessons')->where('id', $lesson->id)->update([
            'content_html' => '<p style="color: red">Сырой абзац</p><script>alert(9)</script><img src="x" onerror="alert(8)">',
        ]);

        $html = (string) $lesson->fresh()->content_html;
        $this->assertStringContainsString('Сырой абзац', $html);
        $this->assertStringContainsString('style="color: red"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror', $html);

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('Сырой абзац', false)
            ->assertDontSee('<script>alert(9)</script>', false)
            ->assertDontSee('onerror="alert(8)"', false);
    }

    /**
     * @return array{0: User, 1: Course, 2: Lesson}
     */
    private function freeLesson(string $contentHtml): array
    {
        $course = Course::factory()->create([
            'is_active' => true,
            'is_visible' => true,
        ]);
        $group = Group::create(['name' => 'Группа урока', 'status' => 'forming']);
        $course->groups()->attach($group->id);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        $lesson = Lesson::factory()->for($course)->create([
            'is_published' => true,
            'is_free' => true,
            'group_id' => null,
            'content_html' => $contentHtml,
        ]);

        return [$student, $course, $lesson];
    }
}
