<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicPreviewVkRenderingTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('embeddedProviders')]
    public function test_published_preview_names_the_existing_embedded_player(string $provider, string $field, string $url): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create(['is_visible' => true]);
        $lesson = Lesson::factory()->for($course)->create(array_replace([
            'title' => 'Синтетический пробный урок',
            'is_preview' => true,
            'is_published' => true,
            'youtube_url' => null,
            'rutube_url' => null,
            'video_url' => null,
        ], [$field => $url]));

        $response = $this->get(route('shop.course.preview', $course->slug))
            ->assertOk()
            ->assertDontSee('<video src=', false)
            ->assertDontSee($url, false);
        $expectedSrc = route('student.recording.gate', [$course->slug, $lesson->id, $provider]);
        $player = (new Crawler($response->getContent()))->filter('iframe[src="'.$expectedSrc.'"]');
        $this->assertCount(1, $player);
        $this->assertSame('Видео пробного урока: '.$lesson->title, $player->attr('title'));
    }

    public static function embeddedProviders(): array
    {
        return [
            'YouTube' => ['youtube', 'youtube_url', 'https://www.youtube.com/watch?v=FixtureA123'],
            'Rutube' => ['rutube', 'rutube_url', 'https://rutube.ru/video/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/'],
            'VK' => ['vk', 'video_url', 'https://vkvideo.ru/video-1000001_2000001'],
        ];
    }

    public function test_direct_video_preview_keeps_native_controls(): void
    {
        Http::preventStrayRequests();
        $url = 'https://example.test/preview.mp4';
        $course = Course::factory()->create(['is_visible' => true]);
        Lesson::factory()->for($course)->create([
            'is_preview' => true,
            'is_published' => true,
            'youtube_url' => null,
            'rutube_url' => null,
            'video_url' => $url,
        ]);

        $this->get(route('shop.course.preview', $course->slug))
            ->assertOk()
            ->assertSee('<video src="'.$url.'" controls', false);
    }
}
