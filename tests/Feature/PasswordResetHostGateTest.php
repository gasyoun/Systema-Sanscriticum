<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Jobs\SendMessengerAlerts;
use App\Jobs\SendTelegramMessageJob;
use App\Mail\CertificateIssuedMail;
use App\Mail\GiftCertificateIssuedMail;
use App\Mail\NewsletterMagnetsMail;
use App\Mail\PasswordResetMail;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseAccessWindow;
use App\Models\GiftCertificate;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Tariff;
use App\Models\User;
use App\Services\ConditionalAccessGranter;
use App\Services\RevocationNotifier;
use App\Support\CanonicalUrl;
use App\Support\Roles;
use App\Support\Unsubscribe;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

class PasswordResetHostGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_mail_keeps_the_configured_host_when_the_request_host_is_foreign(): void
    {
        Mail::fake();

        $user = User::create([
            'name' => 'Host Gate',
            'email' => 'host-gate@example.com',
            'password' => Hash::make('oldpassword'),
        ]);

        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->post('http://evil.example/forgot-password', [
            'email' => $user->email,
        ])->assertRedirect();

        $configuredHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        Mail::assertQueued(PasswordResetMail::class, function (PasswordResetMail $mail) use ($user, $configuredHost): bool {
            $parts = parse_url($mail->resetUrl);

            return $mail->user->is($user)
                && ($parts['host'] ?? null) === $configuredHost
                && str_starts_with((string) ($parts['path'] ?? ''), '/reset-password/');
        });
    }

    public function test_newsletter_magic_link_keeps_the_configured_host_when_the_request_host_is_foreign(): void
    {
        Mail::fake();
        config(['features.newsletter_subscribe' => true]);

        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->post('http://evil.example/subscribe', [
            'email' => 'magic-host@example.com',
            'is_promo_agreed' => '1',
            'website' => '',
            'ff_ts' => encrypt((string) (now()->timestamp - 5)),
        ])->assertRedirect();

        $configuredHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        Mail::assertQueued(NewsletterMagnetsMail::class, function (NewsletterMagnetsMail $mail) use ($configuredHost): bool {
            $parts = parse_url($mail->magicUrl);

            return ($parts['host'] ?? null) === $configuredHost
                && str_starts_with((string) ($parts['path'] ?? ''), '/magic/');
        });
    }

    public function test_gift_mail_keeps_the_configured_host_when_the_request_host_is_foreign(): void
    {
        Mail::fake();
        config(['features.gift_certificates' => true]);

        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create(['price' => 6000]);
        $buyer = User::factory()->create(['email' => 'gift-host@example.com']);

        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->get('http://evil.example/login')->assertOk();

        $payment = Payment::create([
            'user_id' => $buyer->id,
            'course_id' => $tariff->course_id,
            'amount' => (float) $tariff->price,
            'deposit_credit_applied' => 0.0,
            'tariff' => 'gift',
            'status' => 'pending',
            'claim_meta' => [
                'gift_tariff_key' => $tariff->accessKey(),
                'gift_tariff_title' => (string) $tariff->title,
                'gift_start_block' => null,
                'gift_end_block' => null,
            ],
        ]);
        $payment->update(['status' => 'paid']);

        $certificate = GiftCertificate::query()->where('payment_id', $payment->id)->firstOrFail();
        $content = (new GiftCertificateIssuedMail($buyer, $certificate, 'PROBE'))->content();
        $html = view($content->view, $content->with)->render();
        $configuredHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        preg_match_all('/href="([^"]+)"/', $html, $matches);
        $hosts = [];
        foreach ($matches[1] as $href) {
            $host = parse_url(html_entity_decode($href), PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = $host;
            }
        }

        $this->assertNotSame([], $hosts);
        $this->assertSame([$configuredHost], array_values(array_unique($hosts)));
        $this->assertStringNotContainsString('evil.example', $html);
    }

    public function test_canonical_links_do_not_leave_the_request_root_forced(): void
    {
        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->get('http://evil.example/login')->assertOk();

        $configuredHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $canonical = CanonicalUrl::route('login');
        $after = route('login');
        $unsubscribe = Unsubscribe::url('host-gate@example.com');

        $this->assertSame($configuredHost, parse_url($canonical, PHP_URL_HOST));
        $this->assertSame('evil.example', parse_url($after, PHP_URL_HOST));
        $this->assertSame($configuredHost, parse_url($unsubscribe, PHP_URL_HOST));

        $this->get($unsubscribe)->assertOk();

        $tampered = $unsubscribe.'x';
        $this->get($tampered)->assertForbidden();
    }

    public function test_canonical_origin_keeps_https_port_and_subpath_and_restores_a_previous_root(): void
    {
        config(['app.url' => 'https://school.example:8443/campus']);

        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->get('http://evil.example/login')->assertOk();

        URL::forceRootUrl('https://previous.example');

        $link = CanonicalUrl::to('/login');
        $this->assertSame('https://school.example:8443/campus/login', $link);
        $this->assertSame('previous.example', parse_url(route('login'), PHP_URL_HOST));
        $this->assertSame('http', parse_url(route('login'), PHP_URL_SCHEME));

        URL::forceRootUrl(null);
    }

    public function test_access_window_renewal_link_keeps_the_configured_host(): void
    {
        Queue::fake();
        Mail::fake();
        config()->set('features.membership_renewal_reminders', true);
        config()->set('access_window.enabled_course_ids', [327]);

        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->get('http://evil.example/login')->assertOk();

        $student = User::factory()->create([
            'telegram_id' => 424242,
            'email' => 'window-host@example.com',
        ]);
        $course = Course::factory()->create(['id' => 327, 'slug' => 'window-host-course']);
        CourseAccessWindow::setUntil($student->id, $course->id, now()->addDays(2), 'host gate');

        $this->artisan('membership:renewal-reminders', ['--send' => true])->assertSuccessful();

        $configuredHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        Queue::assertPushed(SendMessengerAlerts::class, function (SendMessengerAlerts $job) use ($configuredHost): bool {
            return str_contains((string) $job->text, $configuredHost)
                && ! str_contains((string) $job->text, 'evil.example');
        });
    }

    public function test_bulk_access_mail_keeps_the_configured_login_host(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'role' => Roles::ADMIN]);
        $student = User::factory()->create([
            'email' => 'bulk-host@example.com',
            'role' => null,
            'is_admin' => false,
        ]);

        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->get('http://evil.example/login')->assertOk();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListUsers::class)
            ->callTableBulkAction('send_bulk_access', [$student]);

        $messages = Mail::getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $body = $messages[0]->getOriginalMessage()->getBody()->toString();
        $configuredHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        $this->assertStringContainsString($configuredHost, $body);
        $this->assertStringNotContainsString('evil.example', $body);
    }

    public function test_remaining_cabinet_notices_keep_the_configured_login_host(): void
    {
        Queue::fake();
        Mail::fake();
        Http::fake();

        $this->withServerVariables([
            'HTTP_HOST' => 'evil.example',
            'SERVER_NAME' => 'evil.example',
        ])->get('http://evil.example/login')->assertOk();

        $course = Course::factory()->create(['title' => 'Курс хоста']);
        $student = User::factory()->create([
            'email' => 'notice-host@example.com',
            'telegram_id' => '1001',
            'role' => null,
            'is_admin' => false,
        ]);
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Урок хоста']);

        $promise = PaymentPromise::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'promised_at' => now()->addDay()->toDateString(),
            'amount' => 4800,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);

        $this->artisan('promises:remind-tomorrow')->assertSuccessful();

        app(ConditionalAccessGranter::class)->grantLesson($student, $lesson);
        app(ConditionalAccessGranter::class)->grantForPromise($promise, ConditionalAccessGranter::MODE_FULL);
        app(ConditionalAccessGranter::class)->revokeForPromise($promise);
        app(RevocationNotifier::class)->notify($student, $course);

        $certificate = Certificate::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'student_name' => $student->name,
            'course_title' => $course->title,
            'template' => 'gasuns',
        ]);
        $dashboard = (new CertificateIssuedMail($certificate))->content()->with['dashboardUrl'];

        $configuredHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $this->assertSame($configuredHost, parse_url($dashboard, PHP_URL_HOST));

        Queue::assertPushed(SendTelegramMessageJob::class, function (SendTelegramMessageJob $job) use ($student, $configuredHost): bool {
            return $job->userId === $student->id
                && str_contains($job->text, $configuredHost)
                && ! str_contains($job->text, 'evil.example');
        });

        $originalUrl = (string) config('app.url');
        config(['app.url' => '']);
        $this->assertNotSame('', CanonicalUrl::to('/login'));
        config(['app.url' => $originalUrl]);
    }
}
