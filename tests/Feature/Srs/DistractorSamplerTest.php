<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Services\Srs\DistractorSampler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DistractorSamplerTest extends TestCase
{
    use RefreshDatabase;

    public function test_sampling_preserves_filtering_numeric_deduplication_and_stable_distance_order_in_one_query(): void
    {
        $type = SrsNoteType::create([
            'key' => 'sample',
            'name' => 'Sample',
            'language' => 'sa',
            'fields' => ['back'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $type->id,
            'name' => 'Sample',
            'visibility' => 'system',
        ]);
        $otherDeck = SrsDeck::create([
            'note_type_id' => $type->id,
            'name' => 'Other',
            'visibility' => 'system',
        ]);
        $otherDeck->cards()->create(['direction' => 'front_back', 'fields' => ['back' => 'other']]);

        $correct = $deck->cards()->create(['direction' => 'front_back', 'fields' => ['back' => 'Śakti']]);
        foreach (['śAKTI', '', 'dharma', 'yoga', 'Ṣaṭ', 'ṣAṭ', '01', '1e0', '1', '02', '2e0'] as $answer) {
            $deck->cards()->create(['direction' => 'front_back', 'fields' => ['back' => $answer]]);
        }

        $sampler = new DistractorSampler;
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $best = $sampler->sample($deck, $correct, 3);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(['dharma', 'yoga', 'Ṣaṭ'], $best);
        $this->assertCount(1, $queries);
        $this->assertSame(['dharma', 'yoga', 'Ṣaṭ', '01', '02'], $sampler->sample($deck, $correct, 10));
        $this->assertSame([], $sampler->sample($deck, $correct, 0));
        $choices = $sampler->choices($deck, $correct);
        $this->assertCount(4, $choices);
        $this->assertSame([['text' => 'Śakti', 'correct' => true]], array_values(array_filter($choices, fn (array $choice) => $choice['correct'])));
    }

    public function test_numerically_equal_but_not_identical_to_correct_answer_remains_a_candidate(): void
    {
        $type = SrsNoteType::create([
            'key' => 'numeric-sample', 'name' => 'Numeric', 'language' => 'sa', 'fields' => ['back'],
        ]);
        $deck = SrsDeck::create(['note_type_id' => $type->id, 'name' => 'Numeric', 'visibility' => 'system']);
        $correct = $deck->cards()->create(['direction' => 'front_back', 'fields' => ['back' => '1']]);
        foreach (['1', '1e0', '01', '1b'] as $answer) {
            $deck->cards()->create(['direction' => 'front_back', 'fields' => ['back' => $answer]]);
        }

        $this->assertSame(['1b', '1e0'], (new DistractorSampler)->sample($deck, $correct));
    }
}
