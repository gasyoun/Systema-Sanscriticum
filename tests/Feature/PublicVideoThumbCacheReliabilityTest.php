<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

final class PublicVideoThumbCacheReliabilityTest extends TestCase
{
    private const URL = '/video-thumb/abc12345678.jpg';

    private const PATH = 'video-thumbs/abc12345678.jpg';

    private const UPSTREAM = 'https://img.youtube.com/vi/abc12345678/hqdefault.jpg';

    private const BYTES = 'synthetic-image-bytes';

    public function test_failed_cache_write_still_serves_successful_fetched_bytes(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::UPSTREAM => Http::response(self::BYTES, 200, ['Content-Type' => 'image/jpeg'])]);

        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->once()->with(self::PATH)->andReturnFalse();
        $disk->shouldReceive('put')->once()->with(self::PATH, self::BYTES)->andReturnFalse();
        $disk->shouldNotReceive('get');
        Storage::shouldReceive('disk')->once()->with('public')->andReturn($disk);

        $response = $this->get(self::URL)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(self::BYTES, $response->getContent());
        $this->assertStringContainsString('immutable', $response->headers->get('Cache-Control'));
        Http::assertSentCount(1);
    }

    public function test_empty_cache_recovers_and_valid_cache_avoids_fetch(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::UPSTREAM => Http::response(self::BYTES, 200, ['Content-Type' => 'image/jpeg'])]);
        $disk = Storage::fake('public');
        $disk->put(self::PATH, '');

        $first = $this->get(self::URL)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(self::BYTES, $first->getContent());
        $this->assertSame(self::BYTES, $disk->get(self::PATH));
        Http::assertSentCount(1);

        $second = $this->get(self::URL)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(self::BYTES, $second->getContent());
        $this->assertSame($first->headers->get('Cache-Control'), $second->headers->get('Cache-Control'));
        Http::assertSentCount(1);
    }

    public function test_empty_upstream_body_is_not_cached_as_a_successful_image(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::UPSTREAM => Http::response('', 200, ['Content-Type' => 'image/jpeg'])]);
        $disk = Storage::fake('public');

        $this->get(self::URL)->assertNotFound();
        $disk->assertMissing(self::PATH);
        Http::assertSentCount(1);
    }
}
