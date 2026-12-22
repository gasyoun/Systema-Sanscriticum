<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\VideoEmbed;
use PHPUnit\Framework\TestCase;

class VideoEmbedTest extends TestCase
{
    /** @test */
    public function parses_youtube_forms_including_shorts(): void
    {
        foreach ([
            'https://www.youtube.com/watch?v=abc12345678',
            'https://youtu.be/abc12345678',
            'https://www.youtube.com/shorts/abc12345678',
        ] as $url) {
            $this->assertSame('https://www.youtube-nocookie.com/embed/abc12345678?autoplay=1', VideoEmbed::embed($url), $url);
            $this->assertSame('/video-thumb/abc12345678.jpg', VideoEmbed::poster($url), $url);
        }
    }

    public function test_recorded_youtube_livestream_can_be_embedded_and_has_a_poster(): void
    {
        foreach ([
            'https://youtube.com/live/StreamId123',
            'https://www.youtube.com/live/StreamId123?si=share',
        ] as $url) {
            $this->assertSame('https://www.youtube-nocookie.com/embed/StreamId123?autoplay=1', VideoEmbed::embed($url));
            $this->assertSame('/video-thumb/StreamId123.jpg', VideoEmbed::poster($url));
        }

        $this->assertNull(VideoEmbed::embed('https://www.youtube.com/@course/live'));
        $this->assertNull(VideoEmbed::embed('https://www.youtube.com/live/short-id'));
    }

    /** @test */
    public function parses_rutube_video_and_shorts(): void
    {
        $this->assertSame('https://rutube.ru/play/embed/deadbeef0000', VideoEmbed::embed('https://rutube.ru/video/deadbeef0000/'));
        $this->assertSame('https://rutube.ru/play/embed/8655e8b38e8677d177f6d377357d71b8', VideoEmbed::embed('https://rutube.ru/shorts/8655e8b38e8677d177f6d377357d71b8/'));
    }

    /** @test */
    public function parses_vk_video_and_clip(): void
    {
        $this->assertStringContainsString('oid=-12345&id=67890', VideoEmbed::embed('https://vk.com/video-12345_67890'));
        $this->assertStringContainsString('oid=-88831040&id=456240444', VideoEmbed::embed('https://vk.com/clip-88831040_456240444'));
    }

    /** @test */
    public function parses_kinescope_forms(): void
    {
        $id = 'aB12cd34ef';
        foreach ([
            "https://kinescope.io/{$id}",
            "https://kinescope.io/embed/{$id}",
            "https://kinescope.io/video/{$id}",
        ] as $url) {
            $this->assertSame("https://kinescope.io/embed/{$id}", VideoEmbed::embed($url), $url);
            $this->assertTrue(VideoEmbed::isKinescope($url), $url);
            $this->assertSame($id, VideoEmbed::kinescopeId($url), $url);
        }
    }

    /** @test */
    public function returns_null_for_unknown(): void
    {
        $this->assertNull(VideoEmbed::embed('https://example.com/foo'));
        $this->assertNull(VideoEmbed::poster('https://rutube.ru/shorts/8655e8b38e8677d177f6d377357d71b8/'));
        $this->assertFalse(VideoEmbed::isKinescope('https://youtube.com/watch?v=abc12345678'));
    }

    /** @test */
    public function kinescope_rejects_reserved_path_segments(): void
    {
        foreach (['login', 'settings', 'dashboard', 'pricing', 'embed'] as $seg) {
            $this->assertFalse(VideoEmbed::isKinescope("https://kinescope.io/{$seg}"), $seg);
            $this->assertNull(VideoEmbed::embed("https://kinescope.io/{$seg}"), $seg);
        }
    }

    /** @test */
    public function kinescope_strips_query_and_fragment(): void
    {
        $id = 'aB12cd34ef';
        $this->assertSame(
            "https://kinescope.io/embed/{$id}",
            VideoEmbed::embed("https://kinescope.io/{$id}?utm=1#t=10")
        );
    }

    public function test_generated_privacy_enhanced_youtube_embed_is_a_recognized_input(): void
    {
        $canonical = 'https://www.youtube-nocookie.com/embed/A0000000001?autoplay=1';
        $this->assertSame($canonical, VideoEmbed::embed('https://youtu.be/A0000000001'));

        foreach ([
            $canonical,
            'https://youtube-nocookie.com/embed/A0000000001/?start=37',
        ] as $url) {
            $this->assertSame($canonical, VideoEmbed::embed($url), $url);
            $this->assertSame('/video-thumb/A0000000001.jpg', VideoEmbed::poster($url), $url);
        }

        $this->assertNull(VideoEmbed::embed('https://www.youtube-nocookie.com/embed/short'));
        $this->assertNull(VideoEmbed::embed('https://www.youtube-nocookie.com/watch?v=A0000000001'));
    }
}
