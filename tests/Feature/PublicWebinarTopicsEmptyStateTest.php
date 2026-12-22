<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PublicWebinarTopicsEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_heading_alone_does_not_render_a_topics_section(): void
    {
        $this->renderLanding('fixture-webinar-no-topics', ['topics' => []])
            ->assertOk()
            ->assertSee('Синтетический вводный вебинар')
            ->assertDontSee('Что разберем на вебинарах');

        $this->renderLanding('fixture-webinar-title-only', ['title' => 'Темы вводного эфира', 'topics' => []])
            ->assertOk()
            ->assertSee('Синтетический вводный вебинар')
            ->assertDontSee('Темы вводного эфира');
    }

    public function test_topics_still_appear_in_editor_order(): void
    {
        $this->renderLanding('fixture-webinar-with-topics', ['topics' => [
            ['title' => 'Первая синтетическая тема', 'description' => 'Синтетическое описание.'],
            ['title' => 'Вторая синтетическая тема'],
        ]])
            ->assertOk()
            ->assertSeeInOrder([
                'Что разберем на вебинарах',
                'Первая синтетическая тема',
                'Синтетическое описание.',
                'Вторая синтетическая тема',
            ]);
    }

    public function test_description_or_cta_is_enough_to_keep_the_section(): void
    {
        $this->renderLanding('fixture-webinar-description', ['subtitle' => 'Материалы к вводному эфиру.'])
            ->assertOk()
            ->assertSee('Что разберем на вебинарах')
            ->assertSee('Материалы к вводному эфиру.');

        $this->renderLanding('fixture-webinar-cta', ['button_text' => 'Узнать об эфире'])
            ->assertOk()
            ->assertSee('Что разберем на вебинарах')
            ->assertSee('Узнать об эфире')
            ->assertSee('@click.prevent="$dispatch(\'open-order-form\')"', false);
    }

    private function renderLanding(string $slug, array $data): TestResponse
    {
        LandingPage::create([
            'title' => 'Синтетический вебинар',
            'slug' => $slug,
            'is_active' => true,
            'content' => [
                ['type' => 'audience_block', 'data' => [
                    'title' => 'Синтетический вводный вебинар',
                    'items' => [['title' => 'Синтетическая аудитория']],
                ]],
                ['type' => 'webinar_topics_block', 'data' => $data],
            ],
        ]);

        return $this->get('/'.$slug);
    }
}
