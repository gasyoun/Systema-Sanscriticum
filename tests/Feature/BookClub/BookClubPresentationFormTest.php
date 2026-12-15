<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Регистрация на презентацию книги 18.12.2026 для тех, кого нет в Telegram:
 * страница только показывает форму, заявку пишет общий LeadController@store
 * (utm_source=zaliznyak_18dec, дедуп по source_article_slug).
 */
class BookClubPresentationFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Анна',
            'contact' => 'anna@example.test',
            'pd_consent' => '1',
            'utm_source' => 'zaliznyak_18dec',
            'form_name' => 'zaliznyak_presentation',
            'source_article_slug' => 'zaliznyak-18-12',
        ], $overrides);
    }

    public function test_old_long_url_is_gone_no_redirect(): void
    {
        // Правило MG (15-12-2026): URL создан и переименован в тот же день —
        // редирект не нужен, старый адрес просто мёртв.
        $this->get('/prezentaciya-zaliznyaka-18-12')->assertNotFound();
    }

    public function test_form_page_renders_registration_fields(): void
    {
        $this->get(route('presentation.zaliznyak.show'))
            ->assertOk()
            ->assertSee('name="contact"', false)
            ->assertSee('name="pd_consent"', false)
            ->assertSee('zaliznyak_18dec', false)
            ->assertSee('14:50', false);
    }

    public function test_submit_creates_lead_tagged_for_presentation(): void
    {
        $this->post(route('leads.store'), $this->payload())
            ->assertRedirect(route('thank.you'));

        $this->assertDatabaseHas('leads', [
            'name' => 'Анна',
            'email' => 'anna@example.test',
            'contact' => 'anna@example.test',
            'utm_source' => 'zaliznyak_18dec',
            'source_article_slug' => 'zaliznyak-18-12',
        ]);
    }

    public function test_duplicate_submit_does_not_create_second_lead(): void
    {
        $this->post(route('leads.store'), $this->payload())->assertRedirect(route('thank.you'));

        RateLimiter::clear('lead-submit:127.0.0.1');

        $this->post(route('leads.store'), $this->payload())->assertRedirect(route('thank.you'));

        $this->assertDatabaseCount('leads', 1);
    }
}
