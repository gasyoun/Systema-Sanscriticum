<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class TimezoneFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_travel_form_submits_the_selected_country_and_preserves_home_selection(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => false]);
        $user = User::factory()->create(['timezone' => 'Europe/Lisbon', 'tz_source' => 'manual']);
        $this->actingAs($user);
        $page = new Crawler((string) $this->view('components.timezone-settings'));
        $form = $page->filterXPath('//select[@id="tz-override-country"]/ancestor::form')->form();
        $form['tz_override']->select('Asia/Kolkata');
        $form['tz_override_until'] = now()->addWeek()->toDateString();
        $this->post($form->getUri(), $form->getPhpValues())->assertSessionHasNoErrors();
        $this->assertSame('Asia/Kolkata', $user->refresh()->effectiveTimezone());

        $page = new Crawler((string) $this->view('components.timezone-settings'));
        $home = $page->filterXPath('//select[@id="tz-select"]/ancestor::form')->form();
        $this->assertSame('Europe/Lisbon', $home->getPhpValues()['timezone']);
    }
}
