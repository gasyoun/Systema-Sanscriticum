<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicWebinarTranscriptReadingControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_text_only_transcript_keeps_readable_timestamps_and_search_without_playback_controls(): void
    {
        $html = $this->renderWebinar(false);
        $block = $this->transcriptBlock($html);

        self::assertCount(0, $block->filter(
            'iframe, button.chapter-link, button.transcript-line, button[title^="Автопрокрутка"]',
        ));
        self::assertCount(2, $block->filter('div.chapter-link'));
        self::assertCount(2, $block->filter('div.transcript-line'));
        self::assertSame(['0:00 Начало', '1:15 Вторая глава'], $block->filter('.chapter-link')->each(
            fn (Crawler $entry): string => $entry->text(),
        ));
        self::assertSame(['00:00', '01:15'], $block->filter('.ts-badge')->each(
            fn (Crawler $entry): string => $entry->text(),
        ));
        self::assertSame(['Вводный текст.', 'Глава вторая.'], $block->filter('.ts-text')->each(
            fn (Crawler $entry): string => $entry->text(),
        ));
        self::assertCount(1, $block->filter('input[type="text"][x-model="searchQuery"]:not([disabled]):not([tabindex="-1"])'));
        self::assertStringNotContainsString('@click="onLineClick($event)"', $html);
    }

    public function test_transcript_with_an_iframe_keeps_its_playback_controls(): void
    {
        $html = $this->renderWebinar(true);
        $block = $this->transcriptBlock($html);

        self::assertCount(1, $block->filter('iframe[x-ref="ytPlayer"]'));
        self::assertCount(2, $block->filter('button.chapter-link'));
        self::assertCount(2, $block->filter('button.transcript-line'));
        self::assertCount(1, $block->filter('button[title^="Автопрокрутка"]'));
        self::assertStringContainsString('@click="seekTo(75)"', $html);
        self::assertStringContainsString('@click="onLineClick($event)"', $html);
    }

    private function transcriptBlock(string $html): Crawler
    {
        return (new Crawler($html))->filter('[x-data^="webinarTranscript("]');
    }

    private function renderWebinar(bool $withVideo): string
    {
        Storage::fake('local');
        Storage::fake('public');

        $slug = $withVideo ? 'fixture-playable-webinar' : 'fixture-reading-webinar';
        $path = 'transcripts/'.$slug.'.json';
        $words = [
            ['punctuated_word' => 'Вводный', 'start' => 0, 'end' => 1],
            ['punctuated_word' => 'текст.', 'start' => 1, 'end' => 2],
            ['punctuated_word' => 'Глава', 'start' => 75, 'end' => 76],
            ['punctuated_word' => 'вторая.', 'start' => 76, 'end' => 77],
        ];
        Storage::disk('local')->put($path, json_encode([
            'results' => ['channels' => [['alternatives' => [['words' => $words]]]]],
        ], JSON_THROW_ON_ERROR));

        $data = [
            'title' => 'Синтетическая стенограмма',
            'chapters_text' => "0:00 Начало\n1:15 Вторая глава",
            'transcript_file' => $path,
        ];
        if ($withVideo) {
            $data['youtube_url'] = 'FixtureA123';
        }

        LandingPage::create([
            'title' => 'Синтетический вебинар',
            'slug' => $slug,
            'is_active' => true,
            'content' => [['type' => 'webinar_transcript_block', 'data' => $data]],
        ]);

        return (string) $this->get('/'.$slug)->assertOk()->getContent();
    }
}
