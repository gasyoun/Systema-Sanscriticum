<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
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

        $response = $this->get('/faq-keyboard-fixture')->assertOk()->assertViewIs('promo.show')
            ->assertSee('Первый тестовый вопрос?')
            ->assertSee('Второй тестовый вопрос?')
            ->assertSee('focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-orange-700', false)
            ->assertSee('aria-controls="faq-answer-0-0"', false)
            ->assertSee('aria-controls="faq-answer-0-1"', false);

        // Without Alpine, answers remain readable and inert buttons are disabled.
        $page = new Crawler($response->getContent());
        $buttons = $page->filter('button[aria-controls^="faq-answer-"]');
        $this->assertCount(2, $buttons);
        foreach (['Первый ответ.', 'Второй ответ.'] as $index => $text) {
            $button = $buttons->eq($index);
            $panel = $page->filter('#faq-answer-0-'.$index);
            $this->assertNotNull($button->attr('disabled'));
            $this->assertSame('false', $button->attr('x-bind:disabled'));
            $this->assertCount(1, $panel);
            $this->assertNull($panel->attr('x-cloak'));
            $this->assertSame('activeFaq === '.$index, $panel->attr('x-show'));
            $this->assertSame($text, $panel->text());
        }
    }

    public function test_multiple_faq_blocks_have_unique_answer_targets(): void
    {
        Http::preventStrayRequests();
        $block = fn ($title) => [
            'type' => 'faq_block',
            'data' => [
                'title' => $title,
                'items' => [
                    ['question' => $title.' вопрос 1?', 'answer' => '<p>'.$title.' ответ 1.</p>'],
                    ['question' => $title.' вопрос 2?', 'answer' => '<p>'.$title.' ответ 2.</p>'],
                ],
            ],
        ];
        LandingPage::create([
            'title' => 'Два блока FAQ',
            'slug' => 'two-faq-fixture',
            'is_active' => true,
            'is_listed' => false,
            'content' => [$block('Первый'), $block('Второй')],
        ]);
        $response = $this->get('/two-faq-fixture')->assertOk();
        $page = new Crawler($response->getContent());
        $buttons = $page->filter('button[aria-controls^="faq-answer-"]');
        $this->assertCount(4, $buttons);
        $ids = [];
        foreach ($buttons as $button) {
            $id = $button->getAttribute('aria-controls');
            $this->assertNotContains($id, $ids);
            $ids[] = $id;
            $target = $page->filterXPath('//*[@id="'.$id.'"]');
            $this->assertCount(1, $target);
            $section = $button->parentNode;
            while ($section && $section->nodeName !== 'section') {
                $section = $section->parentNode;
            }
            $answerSection = $target->getNode(0)->parentNode;
            while ($answerSection && $answerSection->nodeName !== 'section') {
                $answerSection = $answerSection->parentNode;
            }
            $this->assertNotNull($section);
            $this->assertNotNull($answerSection);
            $this->assertTrue($section->isSameNode($answerSection));
        }
    }
}
