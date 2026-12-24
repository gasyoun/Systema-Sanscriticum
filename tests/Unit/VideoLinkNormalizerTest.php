<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\VideoLinkNormalizer;
use App\Support\VideoEmbed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoLinkNormalizerTest extends TestCase
{
    #[DataProvider('youtubeLinks')]
    public function test_youtube_links_are_normalized_without_truncating_new_formats(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, (new VideoLinkNormalizer)->youtube($input));
    }

    public static function youtubeLinks(): array
    {
        $id = 'StreamId123';
        $short = 'abc12345678';
        $canonical = 'https://youtu.be/'.$id;
        $shortCanonical = 'https://youtu.be/'.$short;

        return [
            'live' => ['https://youtube.com/live/'.$id, $canonical],
            'live share' => ['https://www.youtube.com/live/'.$id.'?si=synthetic', $canonical],
            'live mobile' => ['https://m.youtube.com/live/'.$id.'/', $canonical],
            'shorts' => ['https://www.youtube.com/shorts/'.$short, $shortCanonical],
            'shorts fragment' => ['youtube.com/shorts/'.$short.'#synthetic', $shortCanonical],
            'short live ID' => ['https://www.youtube.com/live/short-id', null],
            'long live ID' => ['https://www.youtube.com/live/'.$id.'4', null],
            'channel live' => ['https://youtube.com/@synthetic/live', null],
            'long Shorts ID' => ['https://youtube.com/shorts/'.$short.'9', null],
            'watch' => ['https://www.youtube.com/watch?v='.$id, $canonical],
            'short link' => ['https://youtu.be/'.$id, $canonical],
            'embed' => ['https://youtube.com/embed/'.$id, $canonical],
            'generated privacy embed' => ['https://www.youtube-nocookie.com/embed/'.$id.'?autoplay=1', $canonical],
            'privacy embed with start' => ['https://youtube-nocookie.com/embed/'.$id.'/?start=37', $canonical],
            'privacy embed short ID' => ['https://youtube-nocookie.com/embed/short', null],
            'privacy embed long ID' => ['https://youtube-nocookie.com/embed/'.$id.'4', null],
            'privacy embed foreign host' => ['https://youtube-nocookie.com.example.invalid/embed/'.$id, null],
            'privacy embed foreign path' => ['https://example.invalid/path/youtube-nocookie.com/embed/'.$id, null],
            'privacy embed non-HTTPS' => ['http://youtube-nocookie.com/embed/'.$id, null],
            'privacy embed wrong path' => ['https://youtube-nocookie.com/watch?v='.$id, null],
            'bare video ID' => [$id, $canonical],
            'empty' => ['', null],
            'null' => [null, null],
        ];
    }

    public function test_generated_privacy_enhanced_embed_round_trips_to_the_canonical_youtube_link(): void
    {
        $canonical = 'https://youtu.be/Synthetic_1';
        $embed = VideoEmbed::embed($canonical);

        $this->assertSame('https://www.youtube-nocookie.com/embed/Synthetic_1?autoplay=1', $embed);
        $this->assertSame($canonical, (new VideoLinkNormalizer)->youtube($embed));
    }

    public function test_rutube_existing_formats_remain_unchanged(): void
    {
        $normalizer = new VideoLinkNormalizer;
        $id = str_repeat('a', 32);
        $public = 'https://rutube.ru/video/'.$id.'/';
        $private = 'https://rutube.ru/video/private/'.$id.'/?p=synthetic-token';

        $this->assertSame($public, $normalizer->rutube($id));
        $this->assertSame($public, $normalizer->rutube('https://rutube.ru/play/embed/'.$id.'/'));
        $this->assertSame($private, $normalizer->rutube('https://rutube.ru/play/embed/'.$id.'/?p=synthetic-token'));
        $this->assertNull($normalizer->rutube(null));
    }
}
