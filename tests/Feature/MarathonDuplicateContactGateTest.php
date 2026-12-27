<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\MarathonEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\WithStaffedIntroSession;
use Tests\TestCase;

class MarathonDuplicateContactGateTest extends TestCase
{
    use RefreshDatabase;
    use WithStaffedIntroSession;

    public function test_email_duplicate_does_not_put_the_stored_handle_on_the_pay_form(): void
    {
        $this->confirmIntroSession();
        $this->landing();
        $victim = $this->unpaidPaidEnrollment('@victim_marathon_handle', 'victim-marathon@example.test');

        RateLimiter::clear('marathon-register:127.0.0.1');
        $this->post('/online/konsultaciya', [
            'name' => 'Аноним Анонимов',
            'contact' => 'victim-marathon@example.test',
            'email' => 'victim-marathon@example.test',
            'track' => MarathonEnrollment::TRACK_FREE,
            'quiz_goal' => 'grammar',
        ])->assertRedirect(route('marathon.show'));

        $this->assertNull(session('marathon_contact'));

        $page = $this->get(route('marathon.show'));
        $page->assertOk();
        $page->assertDontSee('@victim_marathon_handle');
        $page->assertDontSee('Шаг 2 из 2');
        $this->assertSame('@victim_marathon_handle', $victim->fresh()->contact);
    }

    public function test_duplicate_that_typed_the_same_handle_can_still_open_payment(): void
    {
        $this->confirmIntroSession();
        $this->landing();
        $this->unpaidPaidEnrollment('@owner_marathon_handle', 'owner-marathon@example.test');

        RateLimiter::clear('marathon-register:127.0.0.1');
        $this->post('/online/konsultaciya', [
            'name' => 'Владелец Владельцев',
            'contact' => '@owner_marathon_handle',
            'track' => MarathonEnrollment::TRACK_PAID,
            'quiz_goal' => 'grammar',
        ])->assertRedirect(route('marathon.show'));

        $page = $this->get(route('marathon.show'));
        $page->assertOk();
        $page->assertSee('@owner_marathon_handle', false);
        $page->assertSee('Шаг 2 из 2');
    }

    public function test_a_new_paid_registration_still_opens_payment(): void
    {
        $this->confirmIntroSession();
        $this->landing();

        RateLimiter::clear('marathon-register:127.0.0.1');
        $this->post('/online/konsultaciya', [
            'name' => 'Новый Участник',
            'contact' => '@fresh_marathon_handle',
            'email' => 'fresh-marathon@example.test',
            'track' => MarathonEnrollment::TRACK_PAID,
            'quiz_goal' => 'grammar',
        ])->assertRedirect(route('marathon.show'));

        $page = $this->get(route('marathon.show'));
        $page->assertOk();
        $page->assertSee('@fresh_marathon_handle', false);
        $page->assertSee('Шаг 2 из 2');
    }

    private function landing(): LandingPage
    {
        return LandingPage::create([
            'title' => 'Консультация по онлайн-курсам ОРС',
            'slug' => config('marathon.landing_slug'),
            'is_active' => true,
        ]);
    }

    private function unpaidPaidEnrollment(string $contact, string $email): Lead
    {
        $lead = Lead::create([
            'name' => 'Участник марафона',
            'contact' => $contact,
            'email' => $email,
            'landing_page_id' => LandingPage::query()->value('id'),
        ]);

        MarathonEnrollment::create([
            'lead_id' => $lead->id,
            'track' => MarathonEnrollment::TRACK_PAID,
            'cohort' => MarathonEnrollment::COHORT_ZERO,
            'quiz_goal' => 'grammar',
            'ab_arm' => MarathonEnrollment::computeArm($lead->id),
            'day0_started_at' => now(),
        ]);

        return $lead;
    }
}
