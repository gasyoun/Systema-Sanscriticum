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

    public function test_travel_date_picker_matches_the_first_allowed_date(): void
    {
        $this->actingAs(new User);
        $this->travelTo(today()->setTime(23, 59));
        $page = new Crawler((string) $this->view('components.timezone-settings'));
        $date = $page->filterXPath('//input[@name="tz_override_until"]');
        $this->assertNotNull($date->attr('required'));
        $this->assertSame(today()->addDay()->toDateString(), $date->attr('min'));
    }

    public function test_disclosure_announces_the_initial_and_validation_error_state(): void
    {
        $this->actingAs(new User);
        foreach ([false, true] as $hasError) {
            if ($hasError) {
                $this->withViewErrors(['tz_override_until' => 'Invalid date']);
            }
            $page = new Crawler((string) $this->view('components.timezone-settings'));
            $button = $page->filterXPath('//button[@aria-controls="tz-settings"]');
            $this->assertCount(1, $button);
            $this->assertSame('Изменить часовой пояс', $button->attr('aria-label'));
            $this->assertSame($hasError ? 'true' : 'false', $button->attr('aria-expanded'));
            $panel = $page->filterXPath('//div[@id="tz-settings"]');
            $this->assertSame(! $hasError, in_array('hidden', explode(' ', $panel->attr('class')), true));
        }
    }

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
        $this->post($form->getUri(), $form->getPhpValues())->assertSessionHasErrors('tz_override_until');
        $form['tz_override_until'] = today()->toDateString();
        $this->post($form->getUri(), $form->getPhpValues())->assertSessionHasErrors('tz_override_until');
        $this->assertNull($user->refresh()->tz_override);

        $this->withViewErrors(['tz_override_until' => 'Invalid date']);
        $retry = new Crawler((string) $this->view('components.timezone-settings'));
        $this->assertStringNotContainsString('hidden', $retry->filterXPath('//div[@id="tz-settings"]')->attr('class'));
        $this->assertStringContainsString(today()->addDay()->format('d.m.Y'), $retry->filterXPath('//p[@id="tz-date-error"]')->text());
        $this->assertSame('Asia/Kolkata', $retry->filterXPath('//select[@id="tz-override-country"]/option[@selected]')->attr('value'));

        $form['tz_override_until'] = today()->addDay()->toDateString();
        $this->post($form->getUri(), $form->getPhpValues())->assertSessionHasNoErrors();
        $this->assertSame('Asia/Kolkata', $user->refresh()->effectiveTimezone());

        $page = new Crawler((string) $this->view('components.timezone-settings'));
        $home = $page->filterXPath('//select[@id="tz-select"]/ancestor::form')->form();
        $this->assertSame('Europe/Lisbon', $home->getPhpValues()['timezone']);
    }
}
