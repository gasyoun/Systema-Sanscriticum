<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class BeginnerPilotPreviewUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_pinned_public_excerpt_works_with_its_embed_and_watch_page(): void
    {
        Http::preventStrayRequests();
        $id = 'AbCdEf12345';
        $lesson = Lesson::factory()->for(Course::factory())->create(['is_free' => true, 'is_published' => true]);
        config([
            'beginner_pilot.preview_lesson_id' => $lesson->id,
            'beginner_pilot.preview_youtube_id' => $id,
            'beginner_pilot.preview_start_seconds' => 5337,
            'beginner_pilot.preview_end_seconds' => 5440,
        ]);
        $clip = 'https://www.youtube-nocookie.com/embed/'.$id.'?start=5337&end=5440&rel=0';

        foreach ([
            'https://www.youtube.com/embed/'.$id,
            'https://www.youtube.com/watch?v='.$id.'&t=90',
            'https://youtube.com/watch?v='.$id,
        ] as $url) {
            $lesson->update(['youtube_url' => $url]);
            $html = $this->get('/online/poprobovat')->assertOk()->getContent();

            $this->assertSame($clip, (new Crawler($html))->filter('iframe')->attr('src'), $url);
        }

        foreach ([
            'https://www.youtube.com/watch?v=OtherVid123',
            'https://www.youtube.com/watch?v='.$id.'x',
            'https://example.test/watch?v='.$id,
            'https://youtube.com/playlist?v='.$id,
            'http://www.youtube.com/watch?v='.$id,
        ] as $url) {
            $lesson->update(['youtube_url' => $url]);
            $this->get('/online/poprobovat')->assertOk()->assertDontSee('youtube-nocookie.com/embed/'.$id);
        }

        $lesson->update(['is_published' => false, 'youtube_url' => 'https://www.youtube.com/watch?v='.$id]);
        $this->get('/online/poprobovat')->assertOk()->assertDontSee('youtube-nocookie.com/embed/'.$id);
    }
}
