<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarTopic;
use App\Models\GrammarTopicView;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class GrammarLabDictionaryEvidenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dictionary_evidence_pairs_readable_iast_with_the_unchanged_source_key(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        config([
            'features.grammar_lab' => true,
            'features.grammar_lab_semantic' => false,
            'features.grammar_lab_pilot' => false,
            'features.cabinet_hybrid' => false,
        ]);

        $topic = GrammarTopic::create([
            'topic_id' => 'fixture-dictionary-evidence',
            'slug' => 'fixture-dictionary-evidence',
            'status' => 'published',
            'title_ru' => 'Проверочная тема словарных форм',
            'cluster' => 'fixture',
            'difficulty' => 'intro',
            'summary_ru' => 'Синтетическое описание темы.',
            'dictionary_evidence' => [
                ['dict' => 'mw', 'root_slp1' => 'BU', 'gloss' => 'Синтетическая глосса один', 'entry_id' => 'fixture-mw-1'],
                ['dict' => 'pwg', 'root_slp1' => 'kf', 'gloss' => 'Синтетическая глосса два', 'entry_id' => 'fixture-pwg-2'],
                ['dict' => 'mw', 'root_slp1' => 'gaM', 'gloss' => 'Синтетическая глосса три', 'entry_id' => 'fixture-mw-3'],
                ['dict' => 'mw', 'root_slp1' => 'gam', 'gloss' => 'Синтетическая глосса четыре', 'entry_id' => 'fixture-mw-4'],
                ['dict' => 'pwg', 'root_slp1' => 'source-17', 'gloss' => 'Техническое обозначение', 'entry_id' => 'fixture-pwg-5'],
                ['dict' => 'mw', 'gloss' => 'Без ключа', 'entry_id' => 'fixture-mw-6'],
            ],
            'payload' => [],
            'content_hash' => str_repeat('a', 64),
        ]);

        $user = User::factory()->create(['role' => Roles::SUPER_ADMIN]);
        $response = $this->actingAs($user)
            ->get(route('student.grammar-lab.show', $topic->slug))->assertOk();
        $page = new Crawler($response->getContent());
        $cards = $page->filterXPath('//h2[normalize-space(.)="Свидетельства словарей"]/following-sibling::ul[1]/li');
        $this->assertCount(6, $cards);

        $readable = $cards->filter('[lang="sa-Latn"]')->each(fn (Crawler $span): string => $span->text());
        $keys = $cards->filter('code')->each(fn (Crawler $code): string => $code->text());
        $this->assertSame(
            ['fixture-mw-1', 'fixture-pwg-2', 'fixture-mw-3', 'fixture-mw-4', 'fixture-pwg-5', 'fixture-mw-6'],
            $cards->each(fn (Crawler $card): string => $card->filter('.text-gray-500')->last()->text()),
        );
        foreach (array_column($topic->dictionary_evidence, 'gloss') as $gloss) {
            $response->assertSeeText($gloss);
        }
        // The ordinary controller records one history row, only in this test's SQLite database.
        $this->assertSame(1, GrammarTopicView::query()->where('user_id', $user->id)->where('topic_id', $topic->topic_id)->count());
        Mail::assertNothingSent();
        Queue::assertNothingPushed();

        $this->assertSame(['bhū', 'kṛ', 'gaṃ', 'gam'], $readable);
        $this->assertSame(['BU', 'kf', 'gaM', 'gam', 'source-17'], $keys);
        foreach (['BU', 'kf', 'gaM', 'gam'] as $i => $key) {
            $this->assertStringContainsString('SLP1: '.$key, $cards->eq($i)->text());
        }
        $this->assertStringContainsString('Ключ источника: source-17', $cards->eq(4)->text());
        $this->assertCount(0, $cards->eq(5)->filter('code'));
    }
}
