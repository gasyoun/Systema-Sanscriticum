<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\TeachingGlossaryTerm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TeachingGlossarySlp1CaseSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'features.club_membership' => true,
            'features.membership_advanced_features' => true,
            'features.membership_tiered' => true,
            'features.membership_top' => true,
            'features.teaching_glossary' => true,
        ]);
        Http::fake();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        $student = User::factory()->create(['role' => null]);
        ClubMembership::query()->create([
            'user_id' => $student->id,
            'tier_code' => MembershipTier::Top,
            'term_months' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'grace_until' => now()->addMonth()->addDays(3),
            'grace_days' => 3,
            'source' => ClubMembership::SOURCE_MANUAL,
        ]);
        $this->actingAs($student);

        foreach ([
            ['Исходная фикстура', 'siva', 'Значение один'],
            ['Фикстура с другой согласной', 'Siva', 'Значение два'],
            ['Фикстура с другой гласной', 'sIva', 'Значение три'],
            ['ALPHA форма', 'loka', 'Учебное значение'],
            ['Вторичная фикстура', 'ga', 'ALPHA глосса'],
            ['fixture-key-2', 'kala', 'условие 100% и знак_подчёркивания'],
        ] as $index => [$form, $lemma, $gloss]) {
            TeachingGlossaryTerm::query()->create([
                'cyrillic_form' => $form,
                'lemma_slp1' => $lemma,
                'ru_gloss' => $gloss,
                'corpus_freq' => 100 - $index,
                'n_files' => 1,
                'n_courses' => 1,
            ]);
        }
    }

    public function test_ascii_slp1_search_distinguishes_phonemes_in_both_exact_and_partial_keys(): void
    {
        // SLP1 uses case as a phoneme distinction, not capitalization.
        foreach (['siva' => 'siva', 'Siv' => 'Siva', 'sIva' => 'sIva', '  SIv  ' => null] as $query => $expected) {
            $page = $this->search($query);
            $this->assertSame($expected === null ? [] : [$expected], $page->viewData('terms')->pluck('lemma_slp1')->all());
            if ($expected === null) {
                $page->assertSeeText('Ничего не найдено');
            }
        }
    }

    public function test_cyrillic_and_gloss_searches_keep_their_existing_matching_and_result_order(): void
    {
        $this->assertSame(['loka', 'ga'], $this->search('alpha')->viewData('terms')->pluck('lemma_slp1')->all());
        $this->assertSame(['Siva'], $this->search('Значение два')->viewData('terms')->pluck('lemma_slp1')->all());
    }

    public function test_non_slp1_query_formats_keep_the_existing_like_pattern_behavior(): void
    {
        foreach (['%', '_', 's%va', 's_va', 'fixture-key-2', 'siva Siva', '[s]iva'] as $query) {
            // Different engines have different default LIKE-escape behavior.
            // Non-SLP1 inputs must still use the original pattern on all fields.
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $query).'%';
            $expected = TeachingGlossaryTerm::query()->where(function ($inner) use ($like): void {
                $inner->where('cyrillic_form', 'like', $like)
                    ->orWhere('ru_gloss', 'like', $like)
                    ->orWhere('lemma_slp1', 'like', $like);
            })->orderByDesc('corpus_freq')->pluck('lemma_slp1')->all();

            $this->assertSame($expected, $this->search($query)->viewData('terms')->pluck('lemma_slp1')->all());
        }
    }

    private function search(string $query): TestResponse
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('cabinet.teaching-glossary', ['q' => $query]))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        foreach ($queries as $entry) {
            $this->assertDoesNotMatchRegularExpression('/\A\s*(?:insert|update|delete|replace)\b/i', $entry['query']);
        }

        $this->assertSame(6, $response->viewData('stats')['total']);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();

        return $response;
    }
}
