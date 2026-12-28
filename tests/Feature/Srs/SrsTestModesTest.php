<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsReview;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\SrsReviewState;
use App\Models\User;
use App\Services\Srs\AnswerMatcher;
use App\Services\Srs\CardFace;
use App\Services\Srs\DistractorSampler;
use App\Services\Srs\Rating;
use App\Services\Srs\ReviewService;
use App\Services\Srs\State;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Memrise P2 — multiple choice, typing, pairs, speed timeout, difficult queue.
 */
class SrsTestModesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['srs.enabled' => true]);
    }

    private function makeDeckWithCards(int $n = 5): SrsDeck
    {
        $noteType = SrsNoteType::create([
            'key' => 'sanskrit_basic',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['devanagari', 'iast', 'translation'],
        ]);

        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Test deck',
            'slug' => 'test-deck',
            'language' => 'sa',
            'visibility' => 'system',
        ]);

        $words = [
            ['देव', 'deva', 'бог'],
            ['सत्य', 'satya', 'истина'],
            ['ज्ञान', 'jñāna', 'знание'],
            ['कर्म', 'karma', 'действие'],
            ['धर्म', 'dharma', 'долг'],
            ['योग', 'yoga', 'йога'],
        ];

        for ($i = 0; $i < $n; $i++) {
            $w = $words[$i % count($words)];
            SrsCard::create([
                'deck_id' => $deck->id,
                'direction' => 'front_back',
                'fields' => [
                    'devanagari' => $w[0].($i >= count($words) ? (string) $i : ''),
                    'iast' => $w[1].($i >= count($words) ? (string) $i : ''),
                    'translation' => $w[2].($i >= count($words) ? " {$i}" : ''),
                ],
            ]);
        }

        return $deck->fresh();
    }

    public function test_mc_grade_builds_post_grade_queue_once_with_many_overdue_cards(): void
    {
        config(['srs.known_words.enabled' => false, 'srs.fuzz' => false]);
        $user = User::factory()->create();
        $deck = $this->makeDeckWithCards(1000);
        $ids = $deck->cards()->orderBy('id')->pluck('id');
        foreach ($ids->chunk(100) as $chunk) {
            SrsReviewState::insert($chunk->map(fn (int $id) => [
                'user_id' => $user->id,
                'card_id' => $id,
                'due' => now()->subDays(10)->addSeconds($id),
            ])->all());
        }

        $component = Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'mc'])
            ->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertViewHas('remaining', 1000);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $component->call('grade', Rating::Good->value)
                ->assertViewHas('remaining', 999)
                ->assertViewHas('card', fn (SrsCard $card) => $card->id === $ids[1]);
            $dueQueries = collect(DB::getQueryLog())
                ->filter(fn (array $query) => str_contains($query['query'], 'srs_review_states') && str_contains($query['query'], '"due" <='));
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(2, $dueQueries);
        $this->assertDatabaseHas('srs_review_logs', ['user_id' => $user->id, 'card_id' => $ids[0]]);
    }

    public function test_card_face_resolves_translation_ru(): void
    {
        $noteType = SrsNoteType::create([
            'key' => 't', 'name' => 't', 'language' => 'sa', 'fields' => ['iast', 'translation_ru'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id, 'name' => 'd', 'language' => 'sa', 'visibility' => 'system',
        ]);
        $card = SrsCard::create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['iast' => 'na', 'translation_ru' => 'не'],
        ]);

        $this->assertSame('na', CardFace::prompt($card));
        $this->assertSame('не', CardFace::answer($card));
    }

    public function test_distractor_sampler_excludes_correct_answer(): void
    {
        $deck = $this->makeDeckWithCards(5);
        $correct = $deck->cards()->first();
        $sampler = new DistractorSampler;
        $choices = $sampler->choices($deck, $correct, 3);

        $this->assertGreaterThanOrEqual(2, count($choices));
        $corrects = array_filter($choices, fn ($c) => $c['correct']);
        $this->assertCount(1, $corrects);
        $wrong = array_filter($choices, fn ($c) => ! $c['correct']);
        foreach ($wrong as $w) {
            $this->assertNotSame(CardFace::answer($correct), $w['text']);
        }
    }

    public function test_distractor_sampler_hides_unicode_normalization_variants_of_wrong_answers(): void
    {
        $noteType = SrsNoteType::create([
            'key' => 'nfc_distractor_fixture',
            'name' => 'Unicode fixture',
            'language' => 'sa',
            'fields' => ['translation'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Unicode deck',
            'slug' => 'unicode-fixture',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        $correct = SrsCard::create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['translation' => 'йога'],
        ]);
        SrsCard::create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['translation' => "и\u{0306}ога"],
        ]);
        SrsCard::create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['translation' => 'практика'],
        ]);

        $wrong = array_values(array_filter(
            (new DistractorSampler)->choices($deck, $correct, 3),
            static fn (array $choice): bool => ! $choice['correct'],
        ));

        $this->assertSame(['практика'], array_column($wrong, 'text'));
    }

    public function test_answer_matcher_exact_soft_miss(): void
    {
        $deck = $this->makeDeckWithCards(1);
        $card = $deck->cards()->first();
        $m = new AnswerMatcher;

        // First card in makeDeckWithCards is deva → «бог».
        $this->assertSame(AnswerMatcher::EXACT, $m->match($card, 'бог'));
        $this->assertSame(AnswerMatcher::EXACT, $m->match($card, '  БОГ  '));
        $this->assertSame(AnswerMatcher::SOFT, $m->match($card, 'бох'));
        $this->assertSame(AnswerMatcher::MISS, $m->match($card, 'собака'));
    }

    public function test_mc_mode_correct_choice_grades_good(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeckWithCards(5);

        $component = Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'mc'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);

        $component->assertSet('mode', 'mc');
        $choices = $component->get('mcChoices');
        $this->assertNotEmpty($choices);

        $correctIndex = null;
        foreach ($choices as $i => $c) {
            if ($c['correct']) {
                $correctIndex = $i;
                break;
            }
        }
        $this->assertNotNull($correctIndex);

        $component->call('chooseMc', $correctIndex);

        $this->assertDatabaseHas('srs_review_logs', [
            'user_id' => $user->id,
            'rating' => Rating::Good->value,
        ]);
    }

    public function test_zero_answer_grades_good_in_typing_and_multiple_choice(): void
    {
        $deck = $this->makeDeckWithCards(5);
        $card = $deck->cards()->oldest('id')->firstOrFail();
        $card->update(['fields' => ['iast' => 'śūnya', 'translation' => '0']]);

        foreach (['typing', 'mc'] as $mode) {
            $user = User::factory()->create();
            $review = Livewire::actingAs($user)->withQueryParams(['mode' => $mode])
                ->test(SrsReview::class, ['slug' => 'test-deck'])
                ->assertSet('mode', $mode)
                ->assertSee('śūnya');

            if ($mode === 'typing') {
                $review->set('typedAnswer', '0')->call('submitTyping');
            } else {
                $index = array_search('0', array_column($review->get('mcChoices'), 'text'), true);
                $this->assertNotFalse($index);
                $review->call('chooseMc', $index);
            }

            $this->assertDatabaseHas('srs_review_logs', [
                'user_id' => $user->id,
                'card_id' => $card->id,
                'rating' => Rating::Good->value,
            ]);
        }
    }

    public function test_typing_mode_exact_grades_good(): void
    {
        $user = User::factory()->create();
        $this->makeDeckWithCards(3);

        Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'typing'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->assertSet('mode', 'typing')
            ->set('typedAnswer', 'бог')
            ->call('submitTyping');

        $this->assertDatabaseHas('srs_review_logs', [
            'user_id' => $user->id,
            'rating' => Rating::Good->value,
        ]);
    }

    public function test_difficult_queue_only_lapsed_cards(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeckWithCards(3);
        $cards = $deck->cards()->orderBy('id')->get();

        // Mark first card as lapsed.
        SrsReviewState::create([
            'user_id' => $user->id,
            'card_id' => $cards[0]->id,
            'stability' => 1.0,
            'difficulty' => 5.0,
            'due' => now()->subDay(),
            'reps' => 3,
            'lapses' => 2,
            'state' => State::Review->value,
            'step' => null,
            'last_review' => now()->subDay(),
        ]);

        // Second card reviewed without lapses.
        SrsReviewState::create([
            'user_id' => $user->id,
            'card_id' => $cards[1]->id,
            'stability' => 2.0,
            'difficulty' => 4.0,
            'due' => now()->subHour(),
            'reps' => 2,
            'lapses' => 0,
            'state' => State::Review->value,
            'step' => null,
            'last_review' => now()->subHour(),
        ]);

        $queue = app(ReviewService::class)->queueDifficultFor($user, $deck);
        $this->assertCount(1, $queue);
        $this->assertSame($cards[0]->id, $queue->first()->id);
    }

    public function test_empty_difficult_queue_is_not_a_completed_round(): void
    {
        $deck = $this->makeDeckWithCards(2);

        Livewire::actingAs(User::factory()->create())
            ->withQueryParams(['mode' => 'difficult'])
            ->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertViewHas('remaining', 0)
            ->assertSee('Сложных пока нет')
            ->assertDontSee('Повторить раунд');
    }

    public function test_difficult_round_advances_after_good_and_again_then_can_be_repeated(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeckWithCards(3);
        $cards = $deck->cards()->orderBy('id')->get();

        foreach ([3, 1] as $index => $lapses) {
            SrsReviewState::create([
                'user_id' => $user->id,
                'card_id' => $cards[$index]->id,
                'stability' => 2.0,
                'difficulty' => 5.0,
                'due' => now()->addDay(), // On-demand practice, even before due.
                'reps' => 5,
                'lapses' => $lapses,
                'state' => State::Review->value,
                'last_review' => now()->subDay(),
            ]);
        }

        $round = Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'difficult'])
            ->test(SrsReview::class, ['slug' => $deck->slug]);

        $round->assertViewHas('remaining', 2)
            ->assertSee('देव')
            ->call('reveal')
            ->call('grade', Rating::Good->value)
            ->assertViewHas('remaining', 1)
            ->assertSee('सत्य')
            ->call('reveal')
            ->call('grade', Rating::Again->value)
            ->assertViewHas('remaining', 0)
            ->assertSee('Раунд завершен')
            ->assertDontSee('Сложных пока нет')
            ->assertSee('Повторить раунд')
            ->call('grade', Rating::Good->value)
            ->call('setMode', 'difficult')
            ->assertRedirect(url('/dvaram/koloda/'.$deck->slug.'?mode=difficult'));

        $this->assertDatabaseCount('srs_review_logs', 2);
        $this->assertDatabaseHas('srs_review_states', ['card_id' => $cards[0]->id, 'lapses' => 3, 'reps' => 6]);
        $this->assertDatabaseHas('srs_review_states', ['card_id' => $cards[1]->id, 'lapses' => 2, 'reps' => 6]);

        Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'difficult'])
            ->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertViewHas('remaining', 2)
            ->assertSee('देव');
    }

    public function test_difficult_queue_breaks_lapse_ties_by_earliest_due_then_card_id(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeckWithCards(3);
        $cards = $deck->cards()->orderBy('id')->get();
        $now = now();

        foreach ($cards as $index => $card) {
            SrsReviewState::create([
                'user_id' => $user->id,
                'card_id' => $card->id,
                'due' => $index === 0 ? $now : $now->copy()->subDay(),
                'lapses' => 1,
                'state' => State::Review->value,
            ]);
        }

        $this->assertSame(
            [$cards[1]->id, $cards[2]->id, $cards[0]->id],
            app(ReviewService::class)->queueDifficultFor($user, $deck)->pluck('id')->all(),
        );
    }

    public function test_pairs_does_not_grade_a_round_twice_across_tabs(): void
    {
        $this->freezeTime();
        $ids = $this->makeDeckWithCards(3)->cards()->orderBy('id')->pluck('id');
        $user = User::factory()->create();
        $first = Livewire::actingAs($user)->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $second = Livewire::actingAs($user)->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        foreach ([$first, $second] as $tab) {
            foreach ($ids as $id) {
                $tab->call('selectPairLeft', $id)->call('selectPairRight', $id);
            }
            $tab->assertSet('pairLeft', [])->assertSee('На сегодня все!');
            $this->assertDatabaseCount('srs_review_logs', 3);
        }
    }

    public function test_speed_pause_survives_another_tab_advancing_the_queue(): void
    {
        $this->freezeTime();
        $ids = $this->makeDeckWithCards(3)->cards()->orderBy('id')->pluck('id');
        $user = User::factory()->create();
        $first = Livewire::actingAs($user)->withQueryParams(['mode' => 'speed'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $second = Livewire::actingAs($user)->withQueryParams(['mode' => 'speed'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $first->call('speedTimeout', $ids[0])->call('$refresh')->assertSet('speedPaused', true);
        $second->call('speedTimeout', $ids[0])->assertSet('speedPaused', false);
        $this->assertDatabaseCount('srs_review_logs', 1);
        $this->assertDatabaseHas('srs_review_logs', ['card_id' => $ids[0], 'rating' => Rating::Again->value]);
        $second->call('grade', Rating::Good->value, $ids[1]);
        $first->call('$refresh')->assertViewHas('card', fn ($card) => $card?->id === $ids[2])
            ->assertSet('speedPaused', true)->assertSee('Продолжить')->assertDontSeeHtml('wire:key="speed-clock-')
            ->call('speedTimeout', $ids[2])->assertSet('speedPaused', true)
            ->call('resumeSpeed')->assertSet('speedPaused', false)->assertSeeHtml('wire:key="speed-clock-'.$ids[2].'"');
        $this->assertDatabaseCount('srs_review_logs', 2);
        $this->assertDatabaseHas('srs_review_logs', ['card_id' => $ids[1], 'rating' => Rating::Good->value]);
        $this->assertDatabaseMissing('srs_review_logs', ['card_id' => $ids[2]]);
        $first->call('speedTimeout', $ids[2]);
        $this->assertDatabaseCount('srs_review_logs', 3);
        $this->assertDatabaseHas('srs_review_logs', ['card_id' => $ids[2], 'rating' => Rating::Again->value]);
    }

    public function test_refresh_keeps_reveal_and_draft_only_for_the_same_card(): void
    {
        $ids = $this->makeDeckWithCards(2)->cards()->orderBy('id')->pluck('id');
        $user = User::factory()->create();
        $classic = Livewire::actingAs($user)->test(SrsReview::class, ['slug' => 'test-deck'])
            ->call('reveal')->call('$refresh')->assertSet('revealed', true);
        $typing = Livewire::actingAs($user)->withQueryParams(['mode' => 'typing'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->set('typedAnswer', 'бог')->call('$refresh')->assertSet('typedAnswer', 'бог');
        Livewire::actingAs($user)->test(SrsReview::class, ['slug' => 'test-deck'])
            ->call('grade', Rating::Good->value, $ids[0]);
        foreach ([$classic, $typing] as $tab) {
            $tab->call('$refresh')->assertViewHas('card', fn ($card) => $card?->id === $ids[1]);
        }
        $this->assertSame([false, ''], [$classic->get('revealed'), $typing->get('typedAnswer')]);
        $this->assertDatabaseCount('srs_review_logs', 1);
    }

    public function test_mc_refresh_replaces_choices_after_another_tab_advances(): void
    {
        $ids = $this->makeDeckWithCards(3)->cards()->orderBy('id')->pluck('id');
        $user = User::factory()->create();
        $tab = Livewire::actingAs($user)->withQueryParams(['mode' => 'mc'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $original = $tab->get('mcChoices');
        $tab->call('$refresh')->assertSet('mcChoices', $original);
        Livewire::actingAs($user)->test(SrsReview::class, ['slug' => 'test-deck'])
            ->call('grade', Rating::Good->value, $ids[0]);
        $tab->call('$refresh')->assertViewHas('card', fn ($card) => $card?->id === $ids[1]);
        $choices = $tab->get('mcChoices');
        $index = array_search('истина', array_column($choices, 'text'), true);
        $this->assertNotFalse($index);
        $this->assertTrue($choices[$index]['correct']);
        $tab->call('chooseMc', $index, $ids[1]);
        $this->assertDatabaseHas('srs_review_logs', ['card_id' => $ids[1], 'rating' => Rating::Good->value]);
    }

    public function test_empty_deck_does_not_claim_a_completed_review(): void
    {
        $deck = $this->makeDeckWithCards(0);
        Livewire::actingAs(User::factory()->create())
            ->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertViewHas('card', null)
            ->assertDontSee('Вы повторили все карточки')
            ->assertSee('Сейчас нет карточек для повторения.');
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_mc_samples_once_when_no_alternatives_exist_and_refresh_retries(): void
    {
        $deck = $this->makeDeckWithCards(2);
        $second = $deck->cards()->latest('id')->firstOrFail();
        $second->update(['fields' => ['iast' => 'sura', 'translation' => 'бог']]);
        $user = User::factory()->create();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $round = Livewire::actingAs($user)->withQueryParams(['mode' => 'mc'])
                ->test(SrsReview::class, ['slug' => 'test-deck'])->assertSet('mcChoices', []);
            $samples = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'srs_cards')
                && str_contains($query['query'], '"deck_id" = ? and "id" != ?'));
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(1, $samples);
        $second->update(['fields' => ['iast' => 'satya', 'translation' => 'истина']]);
        $round->call('$refresh')->assertSee('Выберите перевод')->assertSee('истина');
    }

    public function test_mc_offers_classic_when_only_the_correct_answer_remains(): void
    {
        $cards = $this->makeDeckWithCards(2)->cards()->orderBy('id')->get();
        $cards[0]->update(['fields' => ['iast' => 'deva', 'translation' => 'одно слово']]);
        $cards[1]->update(['fields' => ['iast' => 'sura', 'translation' => 'одно  слово']]);
        Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'mc'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->assertSet('mcChoices', [])->assertSee('Перейти в классику')
            ->assertDontSee('Выберите перевод')->assertDontSeeHtml('wire:click="chooseMc(')
            ->assertSee('Не удалось подобрать варианты ответа.')
            ->call('chooseMc', 0, $cards[0]->id)->call('setMode', 'classic')
            ->assertSet('mode', 'classic')->assertRedirect(url('/dvaram/koloda/test-deck'));
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_mc_choices_distinguish_numeric_strings_and_collapse_html_spaces(): void
    {
        $cards = $this->makeDeckWithCards(6)->cards()->orderBy('id')->get();
        foreach (['два слова', "два\t слова", 'для всех', 'для  всех', '0', '00'] as $i => $answer) {
            $cards[$i]->update(['fields' => ['front' => 'word'.$i, 'translation' => $answer]]);
        }
        $round = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'mc'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $round->assertSee('Выберите перевод')->assertDontSee('Не удалось подобрать варианты ответа.');
        $labels = array_column($round->get('mcChoices'), 'text');
        sort($labels, SORT_STRING);
        $this->assertSame(['0', '00', 'два слова', 'для всех'], $labels);
    }

    public function test_pairs_can_skip_a_conflicting_first_card(): void
    {
        $cards = $this->makeDeckWithCards(3)->cards()->orderBy('id')->get();
        $cards[1]->update(['fields' => ['iast' => 'sura', 'translation' => 'бог']]);
        $cards[2]->update(['fields' => ['devanagari' => 'देव', 'translation' => 'божество']]);
        $round = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $this->assertCount(2, $round->get('pairLeft'));
    }

    public function test_pairs_ignore_collapsed_spaces(): void
    {
        $cards = $this->makeDeckWithCards(2)->cards()->orderBy('id')->get();
        $cards[0]->update(['fields' => ['front' => '0', 'translation' => 'два слова']]);
        $cards[1]->update(['fields' => ['front' => '1', 'translation' => 'два  слова']]);
        $round = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $this->assertCount(0, $round->get('pairRight'));
    }

    public function test_pairs_keep_partners_for_three_identical_translations(): void
    {
        $cards = $this->makeDeckWithCards(6)->cards()->orderBy('id')->get();
        foreach (['sura', 'amara'] as $index => $word) {
            $cards[$index + 1]->update(['fields' => ['iast' => $word, 'translation' => 'бог']]);
        }
        $round = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        for ($i = 0; $i < 3; $i++) {
            $items = $round->get('pairLeft');
            $this->assertCount(2, $items);
            foreach ($items as $item) {
                $round->call('selectPairLeft', $item['id'])->call('selectPairRight', $item['id']);
            }
        }
        $this->assertDatabaseCount('srs_review_logs', 6);
    }

    public function test_pairs_offer_classic_without_grading_identical_prompts(): void
    {
        $cards = $this->makeDeckWithCards(2)->cards()->orderBy('id')->get();
        $cards[1]->update(['fields' => ['devanagari' => 'देव', 'translation' => 'божество']]);
        Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->assertSet('pairLeft', [])->assertSet('pairRight', [])
            ->assertSee('Перейти в классику');
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_pairs_separate_identical_answers_across_rounds(): void
    {
        $cards = $this->makeDeckWithCards(4)->cards()->orderBy('id')->get();
        $cards[1]->update(['fields' => ['iast' => 'sura', 'translation' => 'бог']]);
        $round = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        foreach ([0, 1] as $batch) {
            $this->assertSame(1, collect($round->get('pairRight'))->where('text', 'бог')->count());
            $items = $round->get('pairLeft');
            $this->assertCount(2, $items);
            foreach ($items as $item) {
                $round->call('selectPairLeft', $item['id'])->call('selectPairRight', $item['id']);
            }
            $this->assertDatabaseCount('srs_review_logs', ($batch + 1) * 2);
        }
        foreach ($cards as $card) {
            $this->assertDatabaseHas('srs_review_logs', ['card_id' => $card->id]);
        }
    }

    public function test_pairs_finish_two_rounds_with_repeated_prompts_and_a_shared_answer(): void
    {
        $cards = $this->makeDeckWithCards(4)->cards()->orderBy('id')->get();
        $faces = [['sura', 'Господь'], ['sura', 'бог'], ['deva', 'божество'], ['deva', 'бог']];
        foreach ($faces as $i => [$iast, $translation]) {
            $cards[$i]->update(['fields' => compact('iast', 'translation')]);
        }

        $round = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        foreach ([2, 4] as $graded) {
            $left = $round->get('pairLeft');
            $right = $round->get('pairRight');
            $this->assertEqualsCanonicalizing(['sura', 'deva'], array_column($left, 'text'));
            $this->assertSame(1, collect($right)->where('text', 'бог')->count());
            $ids = array_column($left, 'id');
            $this->assertEqualsCanonicalizing($ids, array_column($right, 'id'));
            foreach ($ids as $id) {
                $round->call('selectPairLeft', $id)->call('selectPairRight', $id);
            }
            $this->assertDatabaseCount('srs_review_logs', $graded);
        }

        $round->assertSee('На сегодня все!');
        $this->assertEqualsCanonicalizing($cards->modelKeys(), DB::table('srs_review_logs')->pluck('card_id')->all());
    }

    public function test_pairs_retry_clears_previous_error_without_grading(): void
    {
        $ids = $this->makeDeckWithCards(2)->cards()->orderBy('id')->pluck('id');
        Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->call('selectPairLeft', $ids[0])->call('selectPairRight', $ids[1])
            ->assertSee('Не пара')->assertSet('pairSelectedLeft', null)
            ->call('selectPairLeft', $ids[1])->assertDontSee('Не пара')
            ->assertSet('pairSelectedLeft', $ids[1])
            ->call('selectPairRight', $ids[1])->assertSet('pairMatched', [$ids[1]]);
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_stale_mc_choice_does_not_grade_next_card(): void
    {
        $ids = $this->makeDeckWithCards(5)->cards()->orderBy('id')->pluck('id');
        $review = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'mc'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);
        $index = array_search(true, array_column($review->get('mcChoices'), 'correct'), true);
        $this->assertNotFalse($index);
        $review->assertSeeHtml('wire:click="chooseMc('.$index.', '.$ids[0].')"')
            ->call('chooseMc', $index, $ids[0])->call('chooseMc', $index, $ids[0]);
        $this->assertDatabaseCount('srs_review_logs', 1);
        $review->assertViewHas('card', fn ($card) => $card?->id === $ids[1]);
    }

    public function test_stale_typing_does_not_grade_next_card(): void
    {
        $ids = $this->makeDeckWithCards(2)->cards()->orderBy('id')->pluck('id');
        $review = Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'typing'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->assertSeeHtml('wire:submit.prevent="submitTyping('.$ids[0].')"')
            ->set('typedAnswer', 'бог')->call('submitTyping', $ids[0])->call('submitTyping', $ids[0]);
        $this->assertDatabaseCount('srs_review_logs', 1);
        $review->assertViewHas('card', fn ($card) => $card?->id === $ids[1]);
    }

    public function test_typing_offers_classic_without_grading_when_the_translation_is_missing(): void
    {
        $card = $this->makeDeckWithCards(1)->cards()->sole();
        $card->update(['fields' => ['devanagari' => 'देव', 'iast' => 'deva', 'translation' => '']]);

        foreach (['front_back', 'back_front'] as $direction) {
            $card->update(['direction' => $direction]);
            Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'typing'])
                ->test(SrsReview::class, ['slug' => 'test-deck'])
                ->assertSee('Перейти в классику')->assertDontSeeHtml('id="srs-typed"')
                ->set('typedAnswer', 'deva')->call('submitTyping', $card->id)
                ->call('setMode', 'classic')->assertRedirect(url('/dvaram/koloda/test-deck'));
        }

        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_reverse_typing_asks_for_the_script_instead_of_showing_it(): void
    {
        $card = $this->makeDeckWithCards(1)->cards()->sole();
        $card->update(['direction' => 'back_front', 'fields' => [
            ...$card->fields, 'cyrillic' => 'дева', 'alt_answers' => ['devaḥ'], 'sentence' => 'deva atra',
        ]]);

        foreach ([
            'देव' => Rating::Good,
            'deva' => Rating::Good,
            'дева' => Rating::Good,
            'devaḥ' => Rating::Good,
            'бог' => Rating::Again,
        ] as $typed => $rating) {
            $user = User::factory()->create();
            Livewire::actingAs($user)->withQueryParams(['mode' => 'typing'])
                ->test(SrsReview::class, ['slug' => 'test-deck'])
                ->assertSeeText('бог')->assertDontSeeText('देव')->assertDontSeeText('deva')
                ->set('typedAnswer', $typed)->call('submitTyping', $card->id);

            $this->assertDatabaseHas('srs_review_logs', [
                'user_id' => $user->id,
                'card_id' => $card->id,
                'rating' => $rating->value,
            ]);
        }
    }

    public function test_typing_hint_does_not_promise_automatic_transliteration(): void
    {
        $card = $this->makeDeckWithCards(1)->cards()->sole();
        $card->update(['fields' => ['iast' => 'deva', 'translation' => 'бог']]);
        foreach (['дева' => Rating::Again, 'БОГ' => Rating::Good] as $answer => $rating) {
            $user = User::factory()->create();
            Livewire::actingAs($user)->withQueryParams(['mode' => 'typing'])
                ->test(SrsReview::class, ['slug' => 'test-deck'])
                ->assertSeeHtml('aria-describedby="srs-typing-hint"')
                ->assertSeeHtml('id="srs-typing-hint"')
                ->assertSee('Регистр букв не важен')
                ->assertDontSee('или IAST / кириллицу')
                ->assertDontSee('принимаем транслит и кириллицу')
                ->set('typedAnswer', $answer)->call('submitTyping');
            $this->assertDatabaseHas('srs_review_logs', ['user_id' => $user->id, 'rating' => $rating->value]);
        }
    }

    public function test_speed_switch_while_paused(): void
    {
        $deck = $this->makeDeckWithCards(3);
        $other = $deck->replicate();
        $other->slug = 'second-deck';
        $other->save();
        $ids = $deck->cards()->orderBy('id')->pluck('id');
        Livewire::actingAs(User::factory()->create())->withQueryParams(['mode' => 'speed'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->call('grade', 3, $ids[0])->call('speedTimeout', $ids[0])->assertSet('speedPaused', false)
            ->call('speedTimeout', $ids[1])->assertSet('speedPaused', true)
            ->assertSeeHtml('value="'.url('/dvaram/koloda/second-deck?mode=speed').'"')
            ->call('selectDeck', $other->id)->assertSet('speedPaused', false)
            ->assertRedirect(url('/dvaram/koloda/second-deck?mode=speed'));
        $this->assertDatabaseCount('srs_review_logs', 2);
    }

    public function test_guest_duplicate_grade_does_not_skip_the_next_card(): void
    {
        $ids = $this->makeDeckWithCards(2)->cards()->orderBy('id')->pluck('id');
        Livewire::test(SrsReview::class, ['slug' => 'test-deck'])
            ->assertSet('isGuest', true)
            ->call('reveal')
            ->call('grade', 3, $ids[0])
            ->call('grade', 3, $ids[0])
            ->assertSet('guestGraded', 1)
            ->assertViewHas('card', fn ($card) => $card?->id === $ids[1]);
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_speed_timeout_grades_again(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeckWithCards(2);
        $ids = $deck->cards()->orderBy('id')->pluck('id');

        $review = Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'speed'])
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->assertSet('mode', 'speed');

        foreach ($ids as $index => $id) {
            $review->assertSeeHtml('wire:key="speed-clock-'.$id.'"')->call('speedTimeout', $id);
            $review->assertDontSeeHtml('wire:key="speed-clock-');
            if ($index === 0) {
                $review->assertSee('Продолжить')->call('grade', 3)->call('speedTimeout', $ids[1])
                    ->call('resumeSpeed')->call('speedTimeout', $id)->call('grade', 3, $id);
            }
            $this->assertDatabaseCount('srs_review_logs', $index + 1);
            $this->assertDatabaseHas('srs_review_logs', [
                'user_id' => $user->id,
                'card_id' => $id,
                'rating' => Rating::Again->value,
            ]);
        }
        $review->assertDontSeeHtml('wire:key="speed-clock-');
    }

    public function test_pairs_mode_builds_columns(): void
    {
        $user = User::factory()->create();
        $this->makeDeckWithCards(4);

        $c = Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => 'test-deck']);

        $c->assertSet('mode', 'pairs');
        $this->assertGreaterThanOrEqual(2, count($c->get('pairLeft')));
        $this->assertSame(count($c->get('pairLeft')), count($c->get('pairRight')));
    }

    public function test_pairs_round_uses_all_five_ready_cards_once_and_finishes(): void
    {
        $deck = $this->makeDeckWithCards(5);
        $user = User::factory()->create();
        $round = Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => $deck->slug]);

        $first = array_column($round->get('pairLeft'), 'id');
        foreach ($first as $id) {
            $round->call('selectPairLeft', $id)->call('selectPairRight', $id);
        }

        $second = array_column($round->get('pairLeft'), 'id');
        $this->assertSame([], array_intersect($first, $second));
        $this->assertCount(3, $first);
        $this->assertCount(2, $second);
        $this->assertSame($deck->cards()->orderBy('id')->pluck('id')->all(), [...$first, ...$second]);
        foreach ($second as $id) {
            $round->call('selectPairLeft', $id)->call('selectPairRight', $id);
        }

        $round->assertSet('pairLeft', [])
            ->assertSet('pairRight', [])
            ->assertSee('На сегодня все!');
        $this->assertDatabaseCount('srs_review_logs', 5);
        $this->assertSame(5, SrsReviewState::where('user_id', $user->id)->where('reps', 1)->count());
    }

    public function test_pairs_never_fills_from_outside_the_daily_queue(): void
    {
        config(['srs.new_per_day' => 1]);
        $deck = $this->makeDeckWithCards(5);

        Livewire::actingAs(User::factory()->create())
            ->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertSet('pairLeft', [])
            ->assertSet('pairRight', [])
            ->assertSee('Недостаточно карточек')
            ->assertSee('Перейти в классику');
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_pairs_looks_past_incomplete_cards_before_forming_a_batch(): void
    {
        $deck = $this->makeDeckWithCards(6);
        $cards = $deck->cards()->orderBy('id')->get();
        foreach ($cards->take(4) as $card) {
            $card->update(['fields' => ['front' => 'missing answer']]);
        }

        $round = Livewire::actingAs(User::factory()->create())
            ->withQueryParams(['mode' => 'pairs'])
            ->test(SrsReview::class, ['slug' => $deck->slug]);

        $this->assertSame([$cards[4]->id, $cards[5]->id], array_column($round->get('pairLeft'), 'id'));
    }

    public function test_mode_tabs_visible_for_auth_user(): void
    {
        $user = User::factory()->create();
        $this->makeDeckWithCards(2);

        Livewire::actingAs($user)
            ->test(SrsReview::class, ['slug' => 'test-deck'])
            ->assertSee('Классика')
            ->assertSee('Выбор')
            ->assertSee('Ввод')
            ->assertSee('Пары')
            ->assertSee('Скорость')
            ->assertSee('Сложные');
    }
}
