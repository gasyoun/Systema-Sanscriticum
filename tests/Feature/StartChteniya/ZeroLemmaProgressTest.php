<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Models\ActivityEvent;
use App\Models\User;
use App\Services\StartChteniyaProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ZeroLemmaProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_is_a_valid_lemma_in_reading_progress(): void
    {
        $user = User::factory()->create();
        DB::table('activity_events')->insert([
            'user_id' => $user->id,
            'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
            'event_data' => json_encode(['pack' => 'fixture', 'lemma_slp1' => '0'], JSON_THROW_ON_ERROR),
        ]);
        $pack = [
            'slug' => 'fixture',
            'sentences' => [['tokens' => [['lemma' => '0', 'slp1' => '0']]]],
        ];

        $this->assertSame(1, StartChteniyaProgress::lemmaBearingTokenCount($pack));
        $this->assertSame(['0'], StartChteniyaProgress::lookedUpLemmasFor($user, 'fixture')->all());
        $this->assertSame(100, StartChteniyaProgress::lookupPercentFor($user, $pack));
        $rows = StartChteniyaProgress::topStalledLemmas(10);
        $this->assertCount(1, $rows);
        $this->assertSame('0', $rows->first()['lemma_slp1']);
        $this->assertSame(1, $rows->first()['lookups']);
    }
}
