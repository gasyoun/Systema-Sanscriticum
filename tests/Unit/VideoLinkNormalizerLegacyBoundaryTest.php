<?php

namespace Tests\Unit;

use App\Services\VideoLinkNormalizer;
use PHPUnit\Framework\TestCase;

class VideoLinkNormalizerLegacyBoundaryTest extends TestCase
{
    public function test_legacy_youtube_urls_do_not_truncate_invalid_ids(): void
    {
        $normalizer = new VideoLinkNormalizer;
        foreach ([
            'https://www.youtube.com/watch?v=abc123456789',
            'https://youtu.be/abc123456789',
            'https://youtube.com/embed/abc123456789?start=37',
            'https://youtube.com/v/abc123456789',
            'https://youtube.com/e/abc123456789',
            'https://youtu.be/abc12345678%20',
            'https://youtu.be/abc12345678x',
            'https://youtu.be/abc12345678!',
            'https://youtu.be/short#extra',
        ] as $url) {
            $this->assertNull($normalizer->youtube($url), $url);
        }
    }

    public function test_complete_legacy_youtube_ids_keep_their_canonical_links(): void
    {
        $normalizer = new VideoLinkNormalizer;
        foreach ([
            'https://www.youtube.com/watch?v=abc12345678&feature=share',
            'https://youtu.be/abc12345678#t=20',
            'https://youtube.com/embed/abc12345678?start=37',
            'https://youtube.com/v/abc12345678',
            'https://youtube.com/e/abc12345678',
            'https://m.youtube.com/watch?x=1&v=abc12345678&t=5',
            'https://youtu.be/abc12345678/',
            ' https://youtu.be/abc12345678 ',
            'https://youtu.be/abc12345678"',
            'abc12345678',
        ] as $url) {
            $this->assertSame('https://youtu.be/abc12345678', $normalizer->youtube($url), $url);
        }
        $this->assertSame('https://youtu.be/_bc1234567-', $normalizer->youtube('https://youtu.be/_bc1234567-'));
    }
}
