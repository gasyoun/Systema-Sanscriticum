<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Services\Srs\Fsrs;
use App\Services\Srs\MegaDeckSegmenter;
use App\Services\Srs\Rating;
use App\Services\Srs\ReviewService;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SrsMegaDeckStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        putenv('SRS_ENABLED=true');
        $_ENV['SRS_ENABLED'] = 'true';
        $_SERVER['SRS_ENABLED'] = 'true';
        parent::setUp();
        config(['srs.enabled' => true]);
    }

    protected function tearDown(): void
    {
        putenv('SRS_ENABLED');
        unset($_ENV['SRS_ENABLED'], $_SERVER['SRS_ENABLED']);
        parent::tearDown();
    }

    public function test_stats_keep_review_history_after_mega_deck_segmentation(): void
    {
        $noteType = SrsNoteType::create([
            'key' => 'stats_segment_fixture',
            'name' => 'Fixture',
            'language' => 'sa',
            'fields' => ['devanagari', 'translation'],
        ]);
        $parent = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Sanskrit Core',
            'slug' => 'stats-segment-fixture',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        $card = SrsCard::create([
            'deck_id' => $parent->id,
            'direction' => 'front_back',
            'fields' => ['devanagari' => 'सत्य', 'translation' => 'истина'],
        ]);
        $user = User::factory()->create();
        $service = new ReviewService(new Fsrs(enableFuzzing: false));
        $service->grade($user, $card, Rating::Good, null, new DateTimeImmutable('2026-07-07 10:00:00'));
        $service->grade($user, $card, Rating::Good, null, new DateTimeImmutable('2026-07-08 10:00:00'));
        (new MegaDeckSegmenter)->segment($parent, []);
        $child = $parent->children()->whereHas('cards')->sole();

        $response = $this->actingAs($user)->get(route('student.srs.stats'))->assertOk();
        $row = collect($response->viewData('stats'))->first(fn (array $row): bool => $row['deck']->id === $child->id);

        $this->assertNotNull($row);
        $this->assertSame(2, $row['total_reviews']);
        $this->assertSame(2, $row['correct']);
    }
}
