<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\VideoEmbed;
use PHPUnit\Framework\TestCase;

final class VimeoEmbedRoundTripTest extends TestCase
{
    public function test_generated_public_vimeo_player_url_is_a_recognized_input(): void
    {
        $id = '9876543210123';
        $canonical = "https://player.vimeo.com/video/{$id}?autoplay=1";
        $this->assertSame($canonical, VideoEmbed::embed("https://vimeo.com/{$id}"));
        $this->assertSame($canonical, VideoEmbed::embed($canonical));
        $this->assertSame($canonical, VideoEmbed::embed("https://player.vimeo.com/video/{$id}"));
        $this->assertNull(VideoEmbed::poster($canonical));
    }

    public function test_non_public_or_malformed_player_urls_do_not_become_plain_public_embeds(): void
    {
        $id = '9876543210123';
        foreach ([
            "https://player.vimeo.com/video/{$id}?h=synthetic",
            "https://player.vimeo.com/video/{$id}?other=1",
            "https://player.vimeo.com/video/{$id}?autoplay=0",
            "https://player.vimeo.com.example.test/video/{$id}",
            "https://player.vimeo.com/video/{$id}extra",
            "https://player.vimeo.com/video/{$id}/extra",
            "https://example.test/player.vimeo.com/video/{$id}",
            'https://player.vimeo.com/video/not-an-id',
        ] as $invalid) {
            $this->assertNull(VideoEmbed::embed($invalid));
        }
    }
}
