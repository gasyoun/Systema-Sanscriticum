<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class OpenLessonsTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function guest_is_redirected_to_login(): void
    {
        $this->get('/open-lessons')
            ->assertRedirect('/login');
    }

    /** @test */
    public function authenticated_user_gets_ok(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/open-lessons')
            ->assertOk();
    }

    /** @test */
    public function only_free_and_published_lessons_are_listed(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();

        $visible = Lesson::factory()->for($course)->free()->create(['title' => 'Открытый и опубликован']);
        $unpublished = Lesson::factory()->for($course)->free()->unpublished()->create(['title' => 'Открытый но скрытый']);
        $paid = Lesson::factory()->for($course)->create(['title' => 'Платный']);

        $html = $this->actingAs($user)->get('/open-lessons')->getContent();

        $this->assertStringContainsString('Открытый и опубликован', $html);
        $this->assertStringNotContainsString('Открытый но скрытый', $html);
        $this->assertStringNotContainsString('Платный', $html);
    }

    public function test_both_text_and_video_lessons_have_a_suitable_open_link(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $text = Lesson::factory()->for($course)->free()->create([
            'title' => 'Синтетический текстовый урок',
            'content_html' => '<p>Текст</p>',
            'video_url' => null,
            'youtube_url' => null,
            'rutube_url' => null,
        ]);
        $video = Lesson::factory()->for($course)->free()->create([
            'title' => 'Синтетический урок с видео',
            'video_url' => 'https://example.invalid/video.mp4',
        ]);

        $html = $this->actingAs($user)->get('/open-lessons')->assertOk()->getContent();
        $crawler = new Crawler($html);
        foreach ([$text, $video] as $lesson) {
            $href = route('student.lesson', ['slug' => $course->slug, 'lessonId' => $lesson->id]);
            $link = $crawler->filterXPath('//a[@href="'.$href.'"]');
            $this->assertCount(1, $link);
            $this->assertStringContainsString($lesson->title, $link->text());
            $this->assertStringContainsString('Открыть', $link->text());
            $this->assertStringNotContainsString('Смотреть', $link->text());
        }
    }

    /** @test */
    public function empty_state_shown_when_no_free_lessons_exist(): void
    {
        $user = User::factory()->create();

        $html = $this->actingAs($user)->get('/open-lessons')->getContent();

        $this->assertStringContainsString('Пока нет открытых уроков', $html);
    }
}
