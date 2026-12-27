<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Rq4Participant;
use App\Models\Rq4Response;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Rq4RetentionCompletionTest extends TestCase
{
    use RefreshDatabase;

    private function participant(): Rq4Participant
    {
        config(['features.rq4_study' => true]);
        $user = User::factory()->create();
        $this->actingAs($user);

        return Rq4Participant::create([
            'user_id' => $user->id, 'arm' => Rq4Participant::ARM_ON_RAMP, 'prior_exposure' => 'none',
            'consented_at' => now()->subDays(32), 'pre_test_completed_at' => now()->subDays(31),
            'post_test_completed_at' => now()->subDays(30), 'retention_due_at' => now()->subDays(2),
        ]);
    }

    private function items(string $phase): array
    {
        return json_decode(file_get_contents(resource_path('data/rq4_item_bank.json')), true, flags: JSON_THROW_ON_ERROR)['sets'][$phase];
    }

    private function response(array $item): array
    {
        return [
            'item_slp1' => $item['slp1'], 'answered_ryad' => $item['ryad'],
            'answered_tip' => $item['tip'], 'answered_set' => $item['set'],
        ];
    }

    public function test_only_the_last_required_retention_answer_records_completion_and_stops_reminder_eligibility(): void
    {
        $this->travelTo(now()->startOfSecond());
        $participant = $this->participant();
        $phase = ['phase' => Rq4Response::PHASE_RETENTION_TEST];
        $items = $this->items($phase['phase']);
        $last = array_pop($items);
        $submit = route('rq4.diagnostic.submit', $phase);
        $page = route('rq4.diagnostic', $phase);
        $due = fn () => Rq4Participant::query()->retentionReminderDue()->whereKey($participant->id)->exists();

        foreach ($items as $item) {
            $this->post($submit, $this->response($item))->assertRedirect($page);
        }
        $this->get($page)->assertOk()->assertViewHas('item', fn ($item) => $item['slp1'] === $last['slp1']);
        $this->assertNull($participant->fresh()->retention_test_completed_at);
        $this->assertTrue($due());

        $finishedAt = now()->toDateTimeString();
        $this->post($submit, $this->response($last))->assertRedirect($page);
        $this->assertSame($finishedAt, $participant->fresh()->retention_test_completed_at?->toDateTimeString());
        $this->assertFalse($due());

        $this->travel(2)->hours();
        $this->post($submit, $this->response($last))->assertRedirect($page);
        $this->get($page)->assertOk()->assertViewIs('rq4.complete-retention');
        $this->assertSame($finishedAt, $participant->fresh()->retention_test_completed_at?->toDateTimeString());
    }

    public function test_an_existing_finished_round_uses_its_last_required_answer_time_on_revisit(): void
    {
        $participant = $this->participant();
        $phase = Rq4Response::PHASE_RETENTION_TEST;
        $first = now()->subDay()->startOfSecond();
        $items = $this->items($phase);
        foreach ($items as $index => $item) {
            $last = $first->copy()->addMinutes($index);
            $participant->responses()->create($this->response($item) + ['phase' => $phase, 'correct' => true, 'answered_at' => $last]);
        }
        $participant->responses()->create(['item_slp1' => 'retired-item'] + $this->response($items[0]) + [
            'phase' => $phase, 'correct' => true, 'answered_at' => now(),
        ]);

        $this->get(route('rq4.diagnostic', ['phase' => $phase]))->assertOk()->assertViewIs('rq4.complete-retention');
        $this->assertSame($last->toDateTimeString(), $participant->fresh()->retention_test_completed_at?->toDateTimeString());
    }

    public function test_finishing_a_different_phase_does_not_complete_retention(): void
    {
        $participant = $this->participant();
        foreach ([Rq4Response::PHASE_PRE_TEST, Rq4Response::PHASE_POST_TEST] as $phase) {
            $page = route('rq4.diagnostic', ['phase' => $phase]);
            foreach ($this->items($phase) as $item) {
                $this->post(route('rq4.diagnostic.submit', ['phase' => $phase]), $this->response($item))->assertRedirect($page);
            }
            $this->get($page)->assertOk();
            $this->assertNull($participant->fresh()->retention_test_completed_at);
        }
    }
}
