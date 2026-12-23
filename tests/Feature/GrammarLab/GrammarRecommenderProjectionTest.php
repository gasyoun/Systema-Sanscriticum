<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarMastery;
use App\Models\GrammarTopic;
use App\Models\SrsReviewState;
use App\Services\GrammarLab\GrammarRecommender;
use App\Support\GrammarLabSrsDeck;
use Illuminate\Support\Facades\DB;

final class GrammarRecommenderProjectionTest extends GrammarLabTestCase
{
    public function test_catalog_recommendation_projects_only_fields_used_by_the_rules(): void
    {
        $this->enableLab();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create([
            'user_id' => $student->id,
            'grant_kind' => 'pilot',
        ]);
        $this->actingAs($student);

        $expected = app(GrammarRecommender::class)->next($student);
        $this->assertNotNull($expected);
        $this->assertSame('next_band', $expected['rule']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->get(route('student.grammar-lab.index'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame($expected, $response->viewData('recommendation'));
        $response->assertSeeText($expected['title_ru'])
            ->assertSeeText($expected['reason']);

        $projections = [];
        foreach ($queries as $entry) {
            $sql = strtolower(str_replace(['`', '"'], '', (string) $entry['query']));
            if (preg_match('/select\s+(.+?)\s+from\s+grammar_topics\b.*order by\s+topic_id\s+asc/', $sql, $match)) {
                $projections[] = array_map('trim', explode(',', $match[1]));
            }
        }

        $this->assertSame([['topic_id', 'slug', 'title_ru', 'difficulty', 'prerequisites']], $projections);
    }

    public function test_retired_topic_does_not_hide_due_recommendations_for_published_topics(): void
    {
        $this->enableLab();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create(['user_id' => $student->id, 'grant_kind' => 'pilot']);

        $retired = GrammarTopic::query()->where('slug', 'ablaut-grades')->sole();
        $active = GrammarTopic::query()->where('slug', 'set-anit-vet')->sole();
        $other = GrammarTopic::create([
            'topic_id' => 'fixture:other-intro', 'slug' => 'fixture-other-intro',
            'status' => 'published', 'title_ru' => 'Новая тема', 'difficulty' => 'intro',
            'summary_ru' => 'Тестовая тема',
            'prerequisites' => [], 'payload' => [], 'content_hash' => hash('sha256', 'fixture-other-intro'),
        ]);

        $deck = GrammarLabSrsDeck::deckFor($student);
        foreach ([[$retired, 7], [$active, 3], [$other, 1]] as [$topic, $daysAgo]) {
            $card = $deck->cards()->create([
                'direction' => 'front_back',
                'fields' => ['topic_id' => $topic->topic_id, 'exercise_id' => 'fixture-'.$daysAgo],
            ]);
            SrsReviewState::create([
                'user_id' => $student->id, 'card_id' => $card->id,
                'due' => now()->subDays($daysAgo), 'state' => 2,
            ]);
        }
        $retired->update(['status' => 'retired', 'retired_at' => now()]);

        $page = $this->actingAs($student)->get(route('student.grammar-lab.index'))->assertOk();
        $recommendation = $page->viewData('recommendation');
        $this->assertSame([$active->topic_id, 'overdue'], [$recommendation['topic_id'], $recommendation['rule']]);
        $page->assertSeeText('Карточка просрочена — пора повторить');

        // Incorrect attempts remain a higher-priority recommendation than overdue cards.
        GrammarMastery::create([
            'user_id' => $student->id, 'topic_id' => $other->topic_id,
            'state' => GrammarMastery::LEARNING, 'attempt_count' => 1,
            'correct_count' => 0, 'correct_streak' => 0,
        ]);
        $this->get(route('student.grammar-lab.index'))
            ->assertOk()
            ->assertViewHas('recommendation', fn (array $row): bool => $row['topic_id'] === $other->topic_id && $row['rule'] === 'weakness');

        $active->update(['status' => 'retired', 'retired_at' => now()]);
        $other->update(['status' => 'retired', 'retired_at' => now()]);
        $this->get(route('student.grammar-lab.index'))->assertOk()
            ->assertViewHas('recommendation', fn ($row): bool => $row === null);
        $this->assertDatabaseCount('srs_review_states', 3);
    }
}
