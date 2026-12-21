<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PromoFaqKeyboardFocusTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_faq_buttons_have_an_explicit_keyboard_focus_indicator(): void
    {
        Http::preventStrayRequests();
        LandingPage::create([
            'title' => 'Проверка клавиатуры',
            'slug' => 'faq-keyboard-fixture',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'faq_block',
                'data' => [
                    'title' => 'Проверка вопросов',
                    'items' => [
                        ['question' => 'Первый тестовый вопрос?', 'answer' => '<p>Первый ответ.</p>'],
                        ['question' => 'Второй тестовый вопрос?', 'answer' => '<p>Второй ответ.</p>'],
                    ],
                ],
            ]],
        ]);

        $this->get('/faq-keyboard-fixture')->assertOk()->assertViewIs('promo.show')
            ->assertSee('Первый тестовый вопрос?')
            ->assertSee('Второй тестовый вопрос?')
            ->assertSee('focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-orange-700', false)
            ->assertSee('aria-controls="faq-answer-0"', false)
            ->assertSee('aria-controls="faq-answer-1"', false);
    }
}
