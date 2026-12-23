<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicWebinarTopicsEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('variants')]
    public function test_heading_alone_does_not_render_a_topics_section(string $type, string $heading): void
    {
        $this->renderLanding($type, 'fixture-webinar-no-topics', ['topics' => []])
            ->assertOk()
            ->assertSee('Синтетический вводный вебинар')
            ->assertDontSee($heading);

        $this->renderLanding($type, 'fixture-webinar-title-only', ['title' => 'Темы вводного эфира', 'badge' => 'Значок без тем', 'topics' => []])
            ->assertOk()
            ->assertSee('Синтетический вводный вебинар')
            ->assertDontSee('Темы вводного эфира')
            ->assertDontSee('Значок без тем');
    }

    #[DataProvider('variants')]
    public function test_topics_still_appear_in_editor_order(string $type, string $heading): void
    {
        $this->renderLanding($type, 'fixture-webinar-with-topics', ['topics' => [
            ['title' => 'Первая синтетическая тема', 'description' => 'Синтетическое описание.'],
            ['title' => 'Вторая синтетическая тема'],
        ]])
            ->assertOk()
            ->assertSeeInOrder([
                $heading,
                'Первая синтетическая тема',
                'Синтетическое описание.',
                'Вторая синтетическая тема',
            ]);
    }

    #[DataProvider('variants')]
    public function test_description_or_cta_is_enough_to_keep_the_section(string $type, string $heading): void
    {
        $this->renderLanding($type, 'fixture-webinar-description', ['subtitle' => 'Материалы к вводному эфиру.'])
            ->assertOk()
            ->assertSee($heading)
            ->assertSee('Материалы к вводному эфиру.');

        $this->renderLanding($type, 'fixture-webinar-cta', ['button_text' => 'Узнать об эфире'])
            ->assertOk()
            ->assertSee($heading)
            ->assertSee('Узнать об эфире')
            ->assertSee('@click.prevent="$dispatch(\'open-order-form\')"', false);
    }

    public static function variants(): array
    {
        return [
            'standard' => ['webinar_topics_block', 'Что разберем на вебинарах'],
            'spotlight' => ['webinar_topics_spotlight_block', 'О чем будем говорить'],
        ];
    }

    private function renderLanding(string $type, string $slug, array $data): TestResponse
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
                ['type' => $type, 'data' => $data],
            ],
        ]);

        return $this->get('/'.$slug);
    }
}
