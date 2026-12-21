<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
