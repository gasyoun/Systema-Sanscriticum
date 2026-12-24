<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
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

    public function test_review_navigation_only_exists_with_a_slider_and_has_named_directions(): void
    {
        Http::preventStrayRequests();
        foreach ([
            'review-nav-missing' => [],
            'review-nav-empty' => ['reviews' => []],
            'review-nav-populated' => ['reviews' => [
                ['name' => 'Учебный автор А', 'text' => 'Синтетический отзыв А'],
                ['name' => 'Учебный автор Б', 'text' => 'Синтетический отзыв Б'],
            ]],
        ] as $slug => $data) {
            $landing = LandingPage::create([
                'title' => 'Синтетическая страница отзывов',
                'slug' => $slug,
                'is_active' => true,
                'is_listed' => false,
                'content' => [[
                    'type' => 'reviews_block',
                    'data' => ['title' => 'Синтетический блок отзывов'] + $data,
                ]],
            ]);
            $response = $this->get(route('promo.show', $landing->slug))
                ->assertOk()->assertSee('Синтетический блок отзывов');
            $html = $response->getContent();
            $page = new Crawler($html);
            preg_match_all('/<button\\b[^>]*\\$refs\\.slider\\.scrollBy[^>]*>/', $html, $navigation);
            $populated = ! empty($data['reviews']);
            $this->assertCount($populated ? 1 : 0, $page->filter('[x-ref="slider"]'));
            $this->assertCount($populated ? 2 : 0, $navigation[0]);
            if ($populated) {
                foreach ([
                    'Предыдущие отзывы' => -380,
                    'Следующие отзывы' => 380,
                ] as $name => $offset) {
                    $this->assertCount(1, $page->filter('button[type="button"][aria-label="'.$name.'"]'));
                    $this->assertStringContainsString(
                        '@click="$refs.slider.scrollBy({left: '.$offset.", behavior: 'smooth'})\"",
                        $html,
                    );
                }
                $response->assertSeeInOrder(['Учебный автор А', 'Учебный автор Б']);
            }
        }
    }

    public function test_review_video_triggers_name_the_authors_and_pass_the_focus_return_target(): void
    {
        Http::preventStrayRequests();
        $landing = LandingPage::create([
            'title' => 'Учебные видеоотзывы',
            'slug' => 'promo-review-video-focus',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'reviews_block',
                'data' => ['reviews' => [
                    ['name' => 'Учебный автор А', 'rutube_link' => 'https://rutube.ru/video/deadbeef0000/'],
                    ['name' => 'Учебный автор Б', 'vk_link' => 'https://vk.com/video-12345_67890'],
                    ['name' => 'Учебный автор В', 'youtube_link' => 'https://youtu.be/abc12345678'],
                    ['name' => 'Учебный автор без видео'],
                ]],
            ]],
        ]);
        $response = $this->get(route('promo.show', $landing->slug))->assertOk();
        $html = $response->getContent();
        $page = new Crawler($html);
        $buttons = $page->filter('button[aria-label^="Смотреть видеоотзыв"]');
        $this->assertSame([
            'Смотреть видеоотзыв Учебный автор А',
            'Смотреть видеоотзыв Учебный автор Б',
            'Смотреть видеоотзыв Учебный автор В',
        ], $buttons->each(fn (Crawler $button) => $button->attr('aria-label')));
        preg_match_all('/<button\\b[^>]*@click="open\\([^"\\n]*"[^>]*>/', $html, $openers);
        $this->assertCount(3, $openers[0]);
        foreach ($openers[0] as $opener) {
            $this->assertStringContainsString(', $el)"', $opener);
        }
        foreach (['deadbeef0000', 'video_ext.php?oid=-12345', 'abc12345678'] as $index => $expected) {
            $this->assertStringContainsString($expected, $openers[0][$index]);
        }
        $this->assertCount(1, $page->filter('button[type="button"][x-ref="videoClose"][aria-label="Закрыть"]'));
        $this->assertCount(1, $page->filter('iframe[title="Видеоотзыв"]'));
    }
}
