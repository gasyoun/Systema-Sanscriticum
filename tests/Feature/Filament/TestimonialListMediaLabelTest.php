<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\TestimonialResource;
use App\Models\Testimonial;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TestimonialListMediaLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_names_both_types_of_media_and_keeps_text_reviews_distinct(): void
    {
        Http::preventStrayRequests();
        foreach ([
            ['author_name' => 'Учебный автор аудио', 'media_url' => 'https://example.test/fixture-review.mp3'],
            ['author_name' => 'Учебный автор видео', 'video_path' => 'testimonials/videos/fixture-review.mp4'],
            ['author_name' => 'Учебный автор текста'],
        ] as $fixture) {
            Testimonial::query()->create($fixture + [
                'body' => 'Синтетический отзыв',
                'is_visible' => false,
                'show_on_login' => false,
            ]);
        }

        $response = $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get(TestimonialResource::getUrl('index'))
            ->assertOk();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        $this->assertSame(1, $xpath->query('//table//th[normalize-space(.) = "Аудио/видео"]')->length);
        $this->assertSame(0, $xpath->query('//table//th[normalize-space(.) = "Видео"]')->length);

        $icon = static fn (string $author): string => $xpath->evaluate(
            'string((//tr[td[contains(@class, "fi-table-cell-author-name") and normalize-space(.) = "'.$author.'"]]'
            .'/td[contains(@class, "fi-table-cell-video-path")]//*[local-name()="svg"]/*[local-name()="path"]/@d)[1])',
        );
        $audio = $icon('Учебный автор аудио');
        $video = $icon('Учебный автор видео');
        $text = $icon('Учебный автор текста');

        $this->assertNotSame('', $audio);
        $this->assertNotSame('', $text);
        $this->assertSame($audio, $video);
        $this->assertNotSame($audio, $text);
    }
}
