<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\FollowUpTask;
use App\Models\User;
use App\Support\Telephony\CallEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H2747 — Phase 0/1 consented callback request. Flag default OFF, no
 * provider HTTP. See docs/PACKET_JIVO_TELEPHONY_PROVIDER_ROUTING_GATE_2026.md.
 */
class CallbackRequestTest extends TestCase
{
    use RefreshDatabase;

    private function enable(): void
    {
        config()->set('features.telephony_callback_request', true);
    }

    /** @test */
    public function show_page_404_when_flag_off(): void
    {
        config()->set('features.telephony_callback_request', false);
        $student = User::factory()->create();

        $this->actingAs($student)
            ->get(route('student.support.callback'))
            ->assertNotFound();
    }

    /** @test */
    public function store_404_when_flag_off(): void
    {
        config()->set('features.telephony_callback_request', false);
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.support.callback.store'), [
                'phone' => '+79001234567',
                'consent' => '1',
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('follow_up_tasks', ['type' => FollowUpTask::TYPE_CALL]);
    }

    /** @test */
    public function guest_cannot_reach_the_form(): void
    {
        $this->enable();

        $this->get(route('student.support.callback'))->assertRedirect(route('login'));
        $this->post(route('student.support.callback.store'), [
            'phone' => '+79001234567',
            'consent' => '1',
        ])->assertRedirect(route('login'));
    }

    public function test_callback_page_associates_validation_errors_and_announces_status(): void
    {
        $this->enable();
        $student = User::factory()->create(['phone' => null]);
        $errors = (new ViewErrorBag)->put('default', new MessageBag([
            'phone' => ['Синтетическая ошибка телефона'],
        ]));
        $response = $this->actingAs($student)->withSession(['errors' => $errors])
            ->get(route('student.support.callback'))->assertOk();
        $page = new Crawler($response->getContent());
        $summary = $page->filter('#callback-errors[role="alert"]');
        $this->assertCount(1, $summary);
        $this->assertStringContainsString('Синтетическая ошибка телефона', $summary->text());
        $phone = $page->filter('#callback-phone');
        $this->assertSame('true', $phone->attr('aria-invalid'));
        $this->assertSame('callback-errors', $phone->attr('aria-describedby'));
        $this->assertCount(0, $page->filter('#callback-note[aria-invalid], input[name="consent"][aria-invalid]'));
        $this->assertCount(1, $page->filter('input[name="consent"][required]:not([checked])'));

        $response = $this->withSession(['errors' => new ViewErrorBag, 'callback_request_status' => 'Синтетическое подтверждение'])
            ->get(route('student.support.callback'))->assertOk();
        $page = new Crawler($response->getContent());
        $this->assertCount(1, $page->filter('[role="status"]')->reduce(fn ($node) => $node->text() === 'Синтетическое подтверждение'));
        $this->assertCount(0, $page->filter('#callback-errors, #callback-phone[aria-invalid]'));
        $this->assertDatabaseMissing('follow_up_tasks', ['type' => FollowUpTask::TYPE_CALL]);
    }

    /** @test */
    public function consent_checkbox_is_required(): void
    {
        $this->enable();
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.support.callback.store'), [
                'phone' => '+79001234567',
            ])
            ->assertSessionHasErrors('consent');

        $this->assertDatabaseMissing('follow_up_tasks', ['type' => FollowUpTask::TYPE_CALL]);
    }

    /** @test */
    public function consented_submit_writes_follow_up_task_and_call_event(): void
    {
        $this->enable();
        $student = User::factory()->create(['phone' => null]);

        $this->actingAs($student)
            ->post(route('student.support.callback.store'), [
                'phone' => '+79001234567',
                'note' => 'Удобно после 18:00',
                'consent' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('follow_up_tasks', [
            'type' => FollowUpTask::TYPE_CALL,
            'note' => 'Удобно после 18:00',
        ]);

        $task = FollowUpTask::where('type', FollowUpTask::TYPE_CALL)->firstOrFail();
        $this->assertNotNull($task->support_conversation_id);
        $this->assertNull($task->done_at);

        $this->assertDatabaseHas('activity_events', [
            'user_id' => $student->id,
            'event_type' => CallEvent::REQUESTED,
        ]);

        $this->assertSame('+79001234567', $student->fresh()->phone);
    }

    /** @test */
    public function no_pstn_or_provider_side_effects(): void
    {
        $this->enable();
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.support.callback.store'), [
                'phone' => '+79001234567',
                'consent' => '1',
            ])
            ->assertRedirect();

        // The flag family for the gated PSTN/recording/department phases stays OFF —
        // this pass never touches them.
        $this->assertFalse((bool) config('features.telephony_pstn'));
        $this->assertFalse((bool) config('features.telephony_recording'));
    }
}
