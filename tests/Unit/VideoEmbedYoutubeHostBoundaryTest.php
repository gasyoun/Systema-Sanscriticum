<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\VideoEmbed;
use PHPUnit\Framework\TestCase;

final class VideoEmbedYoutubeHostBoundaryTest extends TestCase
{
    public function test_legacy_youtube_parser_requires_an_actual_youtube_host(): void
    {
        foreach ([
            'https://notyoutube.com/watch?v=abc12345678',
            'https://notyoutu.be/abc12345678',
            'https://example.test/redirect/youtu.be/abc12345678',
            'https://example.test/path/youtube.com/shorts/abc12345678',
            'https://example.test/?next=https://youtube.com/watch?v=abc12345678',
            'https://youtube.com@example.test/youtu.be/abc12345678',
            'example.test/youtu.be/abc12345678',
            '//example.test/youtube.com/embed/abc12345678',
            'https://youtube.com.example.test/watch?v=abc12345678',
        ] as $url) {
            $this->assertNull(VideoEmbed::embed($url), $url);
            $this->assertNull(VideoEmbed::poster($url), $url);
        }

        foreach ([
            'https://www.youtube.com/watch?v=abc12345678',
            'https://music.youtube.com/watch?v=abc12345678',
            'https://YOUTUBE.COM/watch?v=abc12345678',
            'https://youtu.be/abc12345678',
            '//www.youtube.com/watch?v=abc12345678',
            'youtu.be/abc12345678',
            'www.youtube.com/watch?v=abc12345678',
            '  www.youtube.com/watch?v=abc12345678  ',
            ' https://youtu.be/abc12345678 ',
            'https://youtube.com/live/abc12345678?si=share',
            'https://youtube-nocookie.com/embed/abc12345678/?start=37',
        ] as $url) {
            $this->assertSame('https://www.youtube-nocookie.com/embed/abc12345678?autoplay=1', VideoEmbed::embed($url), $url);
            $this->assertSame('/video-thumb/abc12345678.jpg', VideoEmbed::poster($url), $url);
        }
    }
}
