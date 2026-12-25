<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InactiveCourseOpenLessonListTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_course_free_lesson_leaves_public_and_cabinet_lists(): void
    {
        $archived = Course::factory()->create([
            'is_active' => false,
            'is_visible' => true,
            'title' => 'Архивный курс списка',
        ]);
        $active = Course::factory()->create([
            'is_active' => true,
            'is_visible' => true,
            'title' => 'Живой курс списка',
        ]);

        Lesson::factory()->for($archived)->create([
            'title' => 'Архивный открытый урок',
            'is_published' => true,
            'is_free' => true,
            'show_on_main' => true,
            'youtube_url' => 'https://www.youtube.com/watch?v=A0000000091',
        ]);
        Lesson::factory()->for($archived)->create([
            'title' => 'Архивный пробный урок',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => true,
        ]);
        Lesson::factory()->for($active)->create([
            'title' => 'Живой открытый урок',
            'is_published' => true,
            'is_free' => true,
            'show_on_main' => true,
            'youtube_url' => 'https://www.youtube.com/watch?v=A0000000092',
        ]);
        Lesson::factory()->for($active)->create([
            'title' => 'Живой пробный урок',
            'is_published' => true,
            'is_free' => false,
            'is_preview' => true,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Живой открытый урок', false)
            ->assertDontSee('Архивный открытый урок', false)
            ->assertDontSee('A0000000091', false)
            ->assertSee('A0000000092', false);

        $this->get('/online/materialy')
            ->assertOk()
            ->assertSee('Живой открытый урок', false)
            ->assertSee('Живой пробный урок', false)
            ->assertDontSee('Архивный открытый урок', false)
            ->assertDontSee('Архивный пробный урок', false)
            ->assertDontSee('A0000000091', false);

        $student = User::factory()->create();
        $this->actingAs($student)
            ->get('/open-lessons')
            ->assertOk()
            ->assertSee('Живой открытый урок', false)
            ->assertDontSee('Архивный открытый урок', false);
    }

    public function test_hidden_but_active_course_free_lesson_stays_on_the_homepage(): void
    {
        $course = Course::factory()->create([
            'is_active' => true,
            'is_visible' => false,
        ]);
        Lesson::factory()->for($course)->create([
            'title' => 'Скрытый но активный открытый урок',
            'is_published' => true,
            'is_free' => true,
            'show_on_main' => true,
            'youtube_url' => 'https://www.youtube.com/watch?v=A0000000093',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Скрытый но активный открытый урок', false)
            ->assertSee('A0000000093', false);
    }
}
