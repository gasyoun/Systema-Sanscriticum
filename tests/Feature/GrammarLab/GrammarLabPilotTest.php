<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\Course;
use App\Models\GrammarLabEntitlement;
use App\Models\GrammarLabPilotEvent;
use App\Models\GrammarLabPilotParticipant;
use App\Models\Payment;
use App\Models\User;
use App\Services\GrammarLab\GrammarLabPilot;
use App\Support\GrammarLabAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;

class GrammarLabPilotTest extends GrammarLabTestCase
{
    private function enablePilot(): void
    {
        $this->enableLab();
        config([
            'features.grammar_lab_pilot' => true,
            'grammar_lab.entitlement_course_slugs' => ['lab-course'],
            'grammar_lab.pilot.eligibility_course_slugs' => ['lab-course'],
        ]);
    }

    private function eligibleStudent(): User
    {
        $course = Course::factory()->create(['slug' => 'lab-course']);
        $user = $this->student();
        Payment::query()->create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 10000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);
        GrammarLabEntitlement::query()->create([
            'user_id' => $user->id,
            'grant_kind' => 'pilot',
            'starts_at' => now()->subHour(),
        ]);

        return $user;
    }

    public function test_pilot_routes_404_when_flag_off(): void
    {
        $this->enableLab();
        config(['features.grammar_lab_pilot' => false]);
        $this->actingAs($this->student())
            ->get('/dvaram/grammar-lab/pilot')
            ->assertNotFound();
    }

    public function test_ineligible_student_cannot_enroll(): void
    {
        $this->enablePilot();
        $this->actingAs($this->student())
            ->get('/dvaram/grammar-lab/pilot')
            ->assertOk()
            ->assertSee('только для текущих студентов');

        $this->actingAs($this->student())
            ->post('/dvaram/grammar-lab/pilot', [
                'prior_exposure' => 'kochergina',
                'consent' => '1',
            ])
            ->assertForbidden();
        $this->assertSame(0, GrammarLabPilotParticipant::query()->count());
    }

    public function test_consent_enrolls_and_instrumentation_has_denominators(): void
    {
        $this->enablePilot();
        $this->importFixture();
        $user = $this->eligibleStudent();
        $this->assertTrue(GrammarLabAccess::canUse($user));

        $this->actingAs($user)
            ->post('/dvaram/grammar-lab/pilot', [
                'prior_exposure' => 'kochergina',
                'consent' => '1',
            ])
            ->assertRedirect(route('student.grammar-lab.index'));

        $this->assertSame(1, GrammarLabPilotParticipant::query()->where('user_id', $user->id)->count());
        $this->assertNotNull(GrammarLabPilotParticipant::query()->where('user_id', $user->id)->value('consented_at'));

        $this->actingAs($user)
            ->get('/dvaram/grammar-lab/t/ablaut-grades/compare')
            ->assertOk();
        $this->actingAs($user)
            ->post('/dvaram/grammar-lab/t/ablaut-grades/practice', ['answer' => 'wrong-on-purpose'])
            ->assertOk();
        $this->actingAs($user)
            ->post('/dvaram/grammar-lab/pilot/confusion', [
                'code' => 'search_miss',
                'topic_id' => 'subject:grammar-lab:ablaut-grades',
            ])
            ->assertRedirect();

        $this->assertGreaterThanOrEqual(1, GrammarLabPilotEvent::query()->where('event_type', GrammarLabPilot::EVENT_TASK)->count());
        $this->assertGreaterThanOrEqual(1, GrammarLabPilotEvent::query()->where('event_type', GrammarLabPilot::EVENT_QUIZ)->count());
        $this->assertSame(1, GrammarLabPilotEvent::query()->where('event_type', GrammarLabPilot::EVENT_CONFUSION)->count());

        $report = app(GrammarLabPilot::class)->report();
        $this->assertFalse($report['pilot_authorized']);
        $this->assertSame(1, $report['n_consented']);
        $this->assertSame(1, $report['task_completion']['numerator']);
        $this->assertSame(1, $report['task_completion']['denominator']);
        $this->assertSame(1, $report['quiz_accuracy']['denominator']);
        $this->assertArrayHasKey('search_miss', $report['confusion']['coded']);
        $this->assertStringNotContainsString($user->email, json_encode($report));
    }

    #[DataProvider('returnUseDates')]
    public function test_return_use_counts_distinct_utc_dates(string $first, string $second, array $utcDates, int $expected): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->travelTo(Carbon::parse($first, 'Europe/Moscow'));
        $this->enablePilot();
        $this->importFixture();
        $user = $this->eligibleStudent();
        $this->actingAs($user)->post('/dvaram/grammar-lab/pilot', [
            'prior_exposure' => 'kochergina',
            'consent' => '1',
        ])->assertRedirect(route('student.grammar-lab.index'));

        foreach ([$first, $second] as $at) {
            $this->travelTo(Carbon::parse($at, 'Europe/Moscow'));
            $this->actingAs($user)->get('/dvaram/grammar-lab/t/ablaut-grades/compare')->assertOk();
        }
        $events = GrammarLabPilotEvent::query()->where('event_type', GrammarLabPilot::EVENT_TASK)->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($utcDates, $events->map(fn (GrammarLabPilotEvent $event) => $event->created_at->copy()->utc()->toDateString())->all());
        $storedEvents = $events->map(fn (GrammarLabPilotEvent $event) => $event->getAttributes())->all();

        $this->assertSame(0, Artisan::call('grammar-lab:pilot-report'));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['pilot_authorized']);
        $this->assertSame([
            'numerator' => $expected,
            'denominator' => 1,
            'missing' => 1 - $expected,
        ], $report['return_use']);
        $this->assertSame($storedEvents, GrammarLabPilotEvent::query()->orderBy('id')->get()->map(fn (GrammarLabPilotEvent $event) => $event->getAttributes())->all());
    }

    public static function returnUseDates(): array
    {
        return [
            'Moscow midnight, same UTC date' => ['2026-12-24 23:59:00', '2026-12-25 00:01:00', ['2026-12-24', '2026-12-24'], 0],
            'UTC midnight, same Moscow date' => ['2026-12-24 02:59:00', '2026-12-24 03:01:00', ['2026-12-23', '2026-12-24'], 1],
            'ordinary same day' => ['2026-12-24 10:00:00', '2026-12-24 12:00:00', ['2026-12-24', '2026-12-24'], 0],
            'ordinary next day' => ['2026-12-24 10:00:00', '2026-12-25 10:00:00', ['2026-12-24', '2026-12-25'], 1],
        ];
    }

    public function test_report_command_has_no_email(): void
    {
        $this->enablePilot();
        $user = $this->eligibleStudent();
        app(GrammarLabPilot::class)->enroll($user, 'none');
        Artisan::call('grammar-lab:pilot-report');
        $out = Artisan::output();
        $this->assertStringContainsString('n_consented', $out);
        $this->assertStringNotContainsString($user->email, $out);
    }

    public function test_eligibility_command_is_count_only(): void
    {
        $this->enablePilot();
        $user = $this->eligibleStudent();
        Artisan::call('grammar-lab:pilot-eligibility', ['--json' => true]);
        $out = Artisan::output();
        $this->assertStringContainsString('"n_eligible":1', $out);
        $this->assertStringNotContainsString($user->email, $out);
    }
}
