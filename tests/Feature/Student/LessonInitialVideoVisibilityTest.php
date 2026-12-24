<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class LessonInitialVideoVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_player_is_uncovered_before_javascript_even_with_multiple_recordings(): void
    {
        $page = $this->lessonPage([
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'rutube_url' => 'https://rutube.ru/video/0123456789abcdef0123456789abcdef/',
        ]);

        $rutube = $page->filter('#rutube-player');
        $youtube = $page->filter('#youtube-player');
        $empty = $page->filterXPath('//div[@x-show="player === \'none\'"]');

        $this->assertCount(1, $rutube);
        $this->assertCount(1, $youtube);
        $this->assertCount(1, $empty);
        $this->assertStringNotContainsString('display: none', $rutube->attr('style') ?? '');
        $this->assertStringContainsString('display: none', $youtube->attr('style') ?? '');
        $this->assertStringContainsString('display: none', $empty->attr('style') ?? '');
        $this->assertSame("player === 'youtube'", $youtube->attr('x-show'));
    }

    public function test_a_lesson_without_usable_video_keeps_the_placeholder_visible(): void
    {
        $page = $this->lessonPage(['video_url' => 'https://example.test/unknown-player']);
        $empty = $page->filterXPath('//div[@x-show="player === \'none\'"]');

        $this->assertCount(1, $empty);
        $this->assertStringNotContainsString('display: none', $empty->attr('style') ?? '');
        $this->assertStringContainsString('Видео недоступно', $empty->text());
    }

    private function lessonPage(array $media): Crawler
    {
        $this->withoutVite();
        $lesson = Lesson::factory()->for(Course::factory())->free()->create(array_merge([
            'video_url' => null,
            'youtube_url' => null,
            'rutube_url' => null,
        ], $media));
        $response = $this->actingAs(User::factory()->create())
            ->get(route('student.lesson', [$lesson->course->slug, $lesson->id]))
            ->assertOk();

        return new Crawler($response->getContent());
    }
}
