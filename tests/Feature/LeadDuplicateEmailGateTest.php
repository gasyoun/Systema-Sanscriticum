<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LeadDuplicateEmailGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_only_duplicate_does_not_show_the_stored_email(): void
    {
        $landing = $this->landing();
        Lead::query()->create([
            'name' => 'Жертва',
            'contact' => '@victim_handle',
            'email' => 'victim-secret@example.test',
            'landing_page_id' => $landing->id,
        ]);

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->post('/leads/store', [
            'contact' => '@victim_handle',
            'landing_page_id' => $landing->id,
        ])->assertRedirect(route('thank.you'));

        $this->assertNull(session('duplicate_email'));

        $page = $this->get(route('thank.you'));
        $page->assertOk();
        $page->assertDontSee('victim-secret@example.test');
        $page->assertSee('Заявка с этими контактами на этот курс уже принята.');
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_duplicate_that_typed_the_same_email_still_sees_that_address(): void
    {
        $landing = $this->landing();
        Lead::query()->create([
            'name' => 'Свой',
            'contact' => 'owner@example.test',
            'email' => 'owner@example.test',
            'landing_page_id' => $landing->id,
        ]);

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->post('/leads/store', [
            'contact' => 'owner@example.test',
            'email' => 'owner@example.test',
            'landing_page_id' => $landing->id,
        ])->assertRedirect(route('thank.you'));

        $page = $this->get(route('thank.you'));
        $page->assertOk();
        $page->assertSee('owner@example.test');
        $page->assertSee('Заявка уже зарегистрирована');
    }

    public function test_a_new_contact_only_lead_is_still_accepted(): void
    {
        $landing = $this->landing();

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->post('/leads/store', [
            'contact' => '@fresh_handle',
            'landing_page_id' => $landing->id,
        ])->assertRedirect(route('thank.you'));

        $lead = Lead::query()->first();
        $this->assertNotNull($lead);
        $this->assertSame('@fresh_handle', $lead->contact);
        $this->assertNull($lead->email);

        $page = $this->get(route('thank.you'));
        $page->assertOk();
        $page->assertDontSee('Заявка уже зарегистрирована');
    }

    private function landing(): LandingPage
    {
        return LandingPage::create([
            'title' => 'Duplicate email landing',
            'slug' => 'duplicate-email-'.uniqid(),
            'is_active' => true,
        ]);
    }
}
