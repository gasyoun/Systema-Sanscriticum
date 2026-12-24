<?php

namespace Tests\Unit;

use App\Services\VideoLinkNormalizer;
use App\Support\VideoEmbed;
use PHPUnit\Framework\TestCase;

class VideoEmbedRutubePrivatePathTest extends TestCase
{
    public function test_private_rutube_paths_preserve_the_hash_and_supplied_token(): void
    {
        $hash = str_repeat('a', 32);
        $token = 'synthetic-token';
        $canonical = 'https://rutube.ru/play/embed/'.$hash.'?p='.$token;
        $normalized = (new VideoLinkNormalizer)->rutube('https://rutube.ru/play/embed/'.$hash.'/?p='.$token);
        $this->assertSame('https://rutube.ru/video/private/'.$hash.'/?p='.$token, $normalized);
        $this->assertSame($canonical, VideoEmbed::embed($normalized));
        $this->assertSame($canonical, VideoEmbed::embed('https://rutube.ru/play/embed/private/'.$hash.'/?p='.$token));
        $this->assertSame($canonical, VideoEmbed::embed($canonical));
        $this->assertSame('https://rutube.ru/play/embed/'.$hash, VideoEmbed::embed('https://rutube.ru/video/private/'.$hash.'/'));
        $this->assertNull(VideoEmbed::poster($normalized));
    }

    public function test_malformed_private_paths_do_not_use_private_as_a_video_id(): void
    {
        foreach ([
            'https://rutube.ru/video/private',
            'https://rutube.ru/video/private/?p=synthetic-token',
            'https://rutube.ru/video/private/short/?p=synthetic-token',
            'https://rutube.ru/video/private/'.str_repeat('z', 32).'/',
            'https://rutube.ru/play/embed/private/'.str_repeat('a', 33).'/',
        ] as $url) {
            $this->assertNull(VideoEmbed::embed($url));
        }
    }

    public function test_public_rutube_paths_remain_supported(): void
    {
        foreach (['video', 'shorts', 'play/embed'] as $path) {
            $id = str_repeat('b', 32);
            $url = 'https://rutube.ru/'.$path.'/'.$id.'/';
            $this->assertSame('https://rutube.ru/play/embed/'.$id, VideoEmbed::embed($url));
            $this->assertNull(VideoEmbed::poster($url));
        }
        $this->assertSame('https://rutube.ru/play/embed/deadbeef0000', VideoEmbed::embed('https://rutube.ru/video/deadbeef0000/'));
        $this->assertSame('https://rutube.ru/play/embed/'.str_repeat('b', 32).'?p=synthetic-token', VideoEmbed::embed('https://rutube.ru/play/embed/'.str_repeat('b', 32).'?p=synthetic-token'));
    }
}
