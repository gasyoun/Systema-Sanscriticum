<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicNoCookieVideoLinksTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'https://www.youtube-nocookie.com/embed/A0000000001?start=37';

    private const WATCH = 'https://www.youtube.com/watch?v=A0000000001&t=37s';

    private const POSTER = '/video-thumb/A0000000001.jpg';

    private const TITLE = 'Synthetic privacy-enhanced recording';

    private function seedPublicRecording(): Course
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create();

        Lesson::factory()->for($course)->free()->create([
            'title' => self::TITLE,
            'lesson_date' => now()->subDay(),
            'is_published' => true,
            'show_on_main' => true,
            'youtube_url' => self::SOURCE,
        ]);

        return $course;
    }

    public function test_materials_card_opens_watch_page_with_offset_and_proxy_poster(): void
    {
        $course = $this->seedPublicRecording();

        foreach ([
            ['title' => 'Synthetic private recording', 'is_free' => false],
            ['title' => 'Synthetic unpublished recording', 'is_published' => false],
            ['title' => 'Synthetic unlisted recording', 'show_on_main' => false],
        ] as $overrides) {
            Lesson::factory()->for($course)->create(array_merge([
                'is_free' => true,
                'is_published' => true,
                'show_on_main' => true,
                'youtube_url' => self::SOURCE,
            ], $overrides));
        }

        $response = $this->get('/online/materialy')->assertOk()
            ->assertDontSee('Synthetic private recording')
            ->assertDontSee('Synthetic unpublished recording')
            ->assertDontSee('Synthetic unlisted recording');

        $card = (new Crawler($response->getContent()))
            ->filterXPath('//div[@data-analytics="materials-card"][.//h2[normalize-space(.)="'.self::TITLE.'"]]');

        $this->assertCount(1, $card);
        $links = $card->filter('a[target="_blank"]');
        $this->assertCount(3, $links);
        foreach ($links as $link) {
            $this->assertSame(self::WATCH, $link->getAttribute('href'));
            $this->assertStringContainsString('noopener', $link->getAttribute('rel'));
            $this->assertStringContainsString('noreferrer', $link->getAttribute('rel'));
        }
        $this->assertSame(self::POSTER, $card->filter('img')->attr('src'));
        $this->assertCount(1, $card->filter('a[href="'.route('shop.start').'"]'));
    }

    public function test_home_public_archive_renders_the_privacy_enhanced_video_card(): void
    {
        $this->seedPublicRecording();

        $response = $this->get('/')->assertOk();
        $card = (new Crawler($response->getContent()))
            ->filterXPath('//button[.//h3[normalize-space(.)="'.self::TITLE.'"]]');

        $this->assertCount(1, $card);
        $this->assertSame(self::POSTER, $card->filter('img')->attr('src'));
        // Blade uses @js in the opener; avoid depending on escaped slash style.
        $this->assertMatchesRegularExpression(
            '/@click="open\\((?=[^"]*youtube)(?=[^"]*A0000000001)[^"]+\\)"/',
            $response->getContent(),
        );
    }
}
