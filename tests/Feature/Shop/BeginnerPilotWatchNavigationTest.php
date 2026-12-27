<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class BeginnerPilotWatchNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const VIDEO_ID = 'AbCdEf12345';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function lesson(?string $youtube, ?string $rutube = null): Lesson
    {
        $lesson = Lesson::factory()->for(Course::factory())->free()->create([
            'title' => 'Учебное открытое занятие',
            'youtube_url' => $youtube,
            'rutube_url' => $rutube,
        ]);
        config([
            'beginner_pilot.preview_lesson_id' => $lesson->id,
            'beginner_pilot.preview_youtube_id' => self::VIDEO_ID,
            'beginner_pilot.preview_start_seconds' => 5337,
            'beginner_pilot.preview_end_seconds' => 5440,
        ]);

        return $lesson;
    }

    private function preview(): Crawler
    {
        return (new Crawler($this->get(route('beginner-pilot.show'))->assertOk()->getContent()))
            ->filter('section[aria-labelledby="preview-title"]');
    }

    private function assertPinnedExcerpt(Crawler $section): void
    {
        $this->assertSame('https://www.youtube-nocookie.com/embed/'.self::VIDEO_ID.'?start=5337&end=5440&rel=0', $section->filter('iframe')->attr('src'));
        $this->assertSame('https://www.youtube.com/watch?v='.self::VIDEO_ID.'&t=5337s', $section->selectLink('Открыть фрагмент на YouTube')->attr('href'));
    }

    private function assertFullRecording(Crawler $section, string $url, string $platform): void
    {
        $links = $section->filter('a');
        $this->assertCount(2, $links);
        $fullRecording = $links->last();
        $this->assertSame($url, $fullRecording->attr('href'));
        $this->assertStringContainsString('Полная запись на '.$platform, $fullRecording->text());
    }

    public function test_a_nonvideo_rutube_url_does_not_displace_the_lessons_watch_page(): void
    {
        $watch = 'https://www.youtube.com/watch?v='.self::VIDEO_ID;
        $lesson = $this->lesson($watch);
        foreach (['https://rutube.ru/', 'https://rutube.ru/playlist/12345/'] as $nonVideo) {
            $lesson->update(['rutube_url' => $nonVideo]);
            $section = $this->preview();
            $this->assertPinnedExcerpt($section);
            $this->assertFullRecording($section, $watch, 'YouTube');
            $this->assertNotContains($nonVideo, $section->filter('a')->extract(['href']));
            $this->assertStringNotContainsString('другом плеере', $section->text());
        }
    }

    public function test_the_pinned_youtube_embed_has_a_separate_watch_page_for_the_full_recording(): void
    {
        $this->lesson('https://www.youtube.com/embed/'.self::VIDEO_ID);
        $section = $this->preview();
        $this->assertPinnedExcerpt($section);
        $this->assertFullRecording($section, 'https://www.youtube.com/watch?v='.self::VIDEO_ID, 'YouTube');
        $this->assertStringNotContainsString('другом плеере', $section->text());
    }

    public function test_an_existing_rutube_recording_is_still_the_preferred_alternative(): void
    {
        $lesson = $this->lesson('https://www.youtube.com/watch?v='.self::VIDEO_ID);
        foreach (['https://rutube.ru/video/synthetic-recording/', 'https://rutube.ru/play/embed/example/'] as $url) {
            $lesson->update(['rutube_url' => $url]);
            $section = $this->preview();
            $this->assertPinnedExcerpt($section);
            $this->assertFullRecording($section, $url, 'RuTube');
        }
    }

    public function test_a_playlist_without_a_single_recording_uses_the_existing_catalogue_link(): void
    {
        $lesson = $this->lesson('https://www.youtube.com/playlist?list=PL-example', 'https://rutube.ru/');
        foreach (['https://www.youtube.com/playlist?list=PL-example', 'https://www.youtube.com/playlist?v='.self::VIDEO_ID] as $url) {
            $lesson->update(['youtube_url' => $url]);
            $section = $this->preview();
            $this->assertCount(0, $section->filter('iframe'));
            $this->assertCount(1, $section->filter('a'));
            $this->assertSame([route('shop.index')], $section->filter('a')->extract(['href']));
            $this->assertStringNotContainsString('Полная запись', $section->text());
        }
        $this->get(route('shop.index'))->assertOk();
    }

    public function test_full_recording_without_the_pinned_excerpt_preserves_valid_video_links_and_offset(): void
    {
        $lesson = $this->lesson(null);
        foreach ([
            ['https://www.youtube.com/watch?v=OtherVid123&t=7s', 'https://www.youtube.com/watch?v=OtherVid123&t=7s'],
            ['https://youtu.be/OtherVid123?t=11', 'https://youtu.be/OtherVid123?t=11'],
            ['https://www.youtube.com/embed/OtherVid123?start=90', 'https://www.youtube.com/watch?v=OtherVid123&t=90s'],
            ['https://www.youtube.com/e/OtherVid123', 'https://www.youtube.com/watch?v=OtherVid123'],
            ['https://www.youtube.com/live/OtherVid123', 'https://www.youtube.com/live/OtherVid123'],
            ['https://www.youtube.com/shorts/OtherVid123', 'https://www.youtube.com/shorts/OtherVid123'],
        ] as [$source, $watch]) {
            $lesson->update(['youtube_url' => $source]);
            $section = $this->preview();
            $this->assertCount(0, $section->filter('iframe'));
            $this->assertStringContainsString('Учебное открытое занятие', $section->text());
            $this->assertSame($watch, $section->selectLink('Смотреть видео')->attr('href'));
        }
    }
}
