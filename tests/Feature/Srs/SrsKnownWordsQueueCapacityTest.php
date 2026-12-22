<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsReview;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\SrsReviewState;
use App\Models\User;
use App\Services\Srs\ReviewService;
use App\Services\Srs\State;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class SrsKnownWordsQueueCapacityTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private SrsDeck $history;

    private SrsDeck $active;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'srs.enabled' => true,
            'srs.new_per_day' => 2,
            'srs.known_words.enabled' => true,
            'srs.known_words.mature_days' => 21,
        ]);
        $this->travelTo(Carbon::parse('2026-12-19 10:00:00 Europe/Moscow'));
        $this->student = User::factory()->create();
        $type = SrsNoteType::create([
            'key' => 'synthetic_queue_capacity',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['front', 'back'],
        ]);
        $this->history = $this->makeDeck($type, 'synthetic-known-history');
        $this->active = $this->makeDeck($type, 'synthetic-known-active');
    }

    private function makeDeck(SrsNoteType $type, string $slug): SrsDeck
    {
        return SrsDeck::create([
            'note_type_id' => $type->id,
            'name' => $slug,
            'slug' => $slug,
            'language' => 'sa',
            'visibility' => 'system',
        ]);
    }

    private function makeCard(SrsDeck $deck, string $front): SrsCard
    {
        return $deck->cards()->create([
            'direction' => 'front_back',
            'fields' => ['front' => $front, 'back' => 'перевод'],
        ]);
    }

    private function studied(SrsCard $card, string $due, string $reviewedAt = '2026-11-25 10:00:00'): void
    {
        (new SrsReviewState)->forceFill([
            'user_id' => $this->student->id,
            'card_id' => $card->id,
            'stability' => 24.0,
            'difficulty' => 5.0,
            'due' => $due,
            'last_review' => $reviewedAt,
            'reps' => 1,
            'lapses' => 0,
            'state' => State::Review->value,
            'created_at' => $reviewedAt,
        ])->save();
    }

    private function knownCard(string $front): SrsCard
    {
        $this->studied($this->makeCard($this->history, $front), '2026-12-25 10:00:00');

        return $this->makeCard($this->active, $front);
    }

    /** @return list<int> */
    private function queuedIds(): array
    {
        return app(ReviewService::class)
            ->queueFor($this->student, $this->active, new DateTimeImmutable('2026-12-19 10:00:00 Europe/Moscow'))
            ->pluck('id')
            ->all();
    }

    public function test_known_twins_do_not_take_new_card_slots_and_due_cards_stay_first(): void
    {
        $knownOne = $this->knownCard('satya');
        $knownTwo = $this->knownCard('dharma');
        $freshOne = $this->makeCard($this->active, 'namas');
        $freshTwo = $this->makeCard($this->active, 'śānti');
        $this->makeCard($this->active, 'yoga');

        $this->assertSame([$freshOne->id, $freshTwo->id], $this->queuedIds());
        $this->actingAs($this->student);
        Livewire::test(SrsReview::class, ['slug' => $this->active->slug])->assertSee('namas');

        config(['srs.known_words.enabled' => false]);
        $this->assertSame([$knownOne->id, $knownTwo->id], $this->queuedIds());

        config(['srs.known_words.enabled' => true]);
        $laterDue = $this->makeCard($this->active, 'later-due');
        $earlierDue = $this->makeCard($this->active, 'earlier-due');
        $this->studied($laterDue, '2026-12-18 10:00:00');
        $this->studied($earlierDue, '2026-12-17 10:00:00');
        $this->studied($freshOne, '2026-12-21 08:00:00', '2026-12-19 08:00:00');

        $this->assertSame([$earlierDue->id, $laterDue->id, $freshTwo->id], $this->queuedIds());

        config(['srs.new_per_day' => 1]);
        $this->assertSame([$earlierDue->id, $laterDue->id], $this->queuedIds());
    }

    public function test_refill_stops_at_the_end_or_after_finding_enough_new_cards(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $this->knownCard("known-{$i}");
        }

        $due = $this->makeCard($this->active, 'due');
        $this->studied($due, '2026-12-18 10:00:00');
        $this->assertSame([$due->id], $this->queuedIds());

        $first = $this->makeCard($this->active, 'fresh-one');
        $second = $this->makeCard($this->active, 'fresh-two');
        $this->makeCard($this->active, 'fresh-three');

        $this->assertSame([$due->id, $first->id, $second->id], $this->queuedIds());
    }
}
