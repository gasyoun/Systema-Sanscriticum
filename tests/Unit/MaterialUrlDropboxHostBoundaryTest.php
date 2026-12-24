<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\MaterialUrl;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MaterialUrlDropboxHostBoundaryTest extends TestCase
{
    #[Test]
    public function dropbox_query_rewrite_requires_the_exact_host_or_its_subdomain(): void
    {
        foreach (['notdropbox.com', 'dropbox.com.example.test'] as $host) {
            $this->assertSame(
                'https://'.$host.'/book.pdf?dl=0&raw=1&rlkey=fixture#page=5',
                MaterialUrl::downloadUrl('https://'.$host.'/book.pdf?dl=0&raw=1&rlkey=fixture&utm_source=tg#page=5'),
            );
        }

        $this->assertSame(
            'https://example.test/dropbox.com/file.pdf?dl=0&raw=1',
            MaterialUrl::downloadUrl('https://example.test/dropbox.com/file.pdf?dl=0&raw=1&utm_source=tg'),
        );

        foreach (['www.dropbox.com', 'DROPBOX.COM', 'files.dropbox.com', 'www.dropbox.com.'] as $host) {
            $this->assertSame(
                'https://'.$host.'/scl/fi/fixture.pdf?dl=1&rlkey=fixture#page=5',
                MaterialUrl::downloadUrl('https://'.$host.'/scl/fi/fixture.pdf?dl=0&raw=1&rlkey=fixture&st=temp#page=5'),
            );
        }

        $this->assertSame(
            'https://drive.google.com/uc?export=download&id=FakeId',
            MaterialUrl::downloadUrl('https://drive.google.com/file/d/FakeId/view?usp=sharing'),
        );
        $this->assertSame(
            'https://example.test/book.pdf?page=7',
            MaterialUrl::downloadUrl('https://example.test/book.pdf?utm_source=tg&page=7'),
        );
    }
}
