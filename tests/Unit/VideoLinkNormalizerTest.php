<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\VideoLinkNormalizer;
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
            'bare video ID' => [$id, $canonical],
            'empty' => ['', null],
            'null' => [null, null],
        ];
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
