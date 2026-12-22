<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PromoReviewTextResizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_promo_review_updates_the_text_disclosure_after_layout_changes(): void
    {
        $text = 'Синтетический отзыв: отмечал знакомые формы в тексте и сверял разбор по своим записям.';
        $landing = LandingPage::create([
            'title' => 'Проверка текстового отзыва',
            'slug' => 'promo-review-text-resize',
            'is_active' => true,
            'content' => [[
                'type' => 'reviews_block',
                'data' => [
                    'title' => 'Отзывы о занятиях',
                    'reviews' => [['name' => 'Синтетический читатель', 'text' => $text]],
                ],
            ]],
        ]);

        $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSeeInOrder(['Отзывы о занятиях', 'Синтетический читатель', $text])
            ->assertSee('if (this.expanded) return;', false)
            ->assertSee('if (document.fonts) document.fonts.ready.then(() => syncDisclosure());', false)
            ->assertSee('@resize.window.debounce.350ms="syncDisclosure()"', false)
            ->assertSee('@click="expanded = !expanded; $nextTick(() => syncDisclosure())"', false);
    }

    public function test_guest_review_player_preserves_all_source_options_and_handles_malformed_preference(): void
    {
        Http::preventStrayRequests();
        $landing = LandingPage::create([
            'title' => 'Проверка видеовыбора',
            'slug' => 'promo-review-player-preference',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'reviews_block',
                'data' => [
                    'title' => 'Синтетические отзывы',
                    'reviews' => [[
                        'name' => 'Синтетический читатель',
                        'text' => 'Синтетический отзыв',
                        'youtube_link' => 'https://youtu.be/abc12345678',
                        'rutube_link' => 'https://rutube.ru/video/deadbeef0000/',
                        'vk_link' => 'https://vk.com/video-12345_67890',
                    ]],
                ],
            ]],
        ]);

        $response = $this->get('/'.$landing->slug)->assertOk()
            ->assertSee('Синтетический читатель')
            ->assertSee('try { return decodeURIComponent(pair.substring(prefix.length)); }', false)
            ->assertSee('catch (e) { return null; }', false)
            ->assertSee('@click="open(JSON.parse(', false);
        preg_match('/@click="open\([^\n]*"/', $response->getContent(), $opener);
        $this->assertNotEmpty($opener);
        $this->assertStringContainsString('abc12345678', $opener[0]);
        $this->assertStringContainsString('deadbeef0000', $opener[0]);
        $this->assertStringContainsString('video_ext.php?oid=-12345', $opener[0]);
    }
}
