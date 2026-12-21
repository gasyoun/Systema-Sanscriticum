<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\TeachingGlossaryCourse;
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

class TeachingGlossaryReadQueriesTest extends TestCase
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
        Redis::shouldReceive('set')->andReturn(false); // Suppress unrelated activity writes on the GET.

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
    }

    public function test_unfiltered_list_reuses_the_complete_term_and_course_collections(): void
    {
        $this->seedTerms(3);
        TeachingGlossaryCourse::query()->create(['course' => 'Fixture small course', 'n_headwords' => 1]);
        TeachingGlossaryCourse::query()->create(['course' => 'Fixture large course', 'n_headwords' => 3]);

        $this->readGlossary('/dvaram/teaching-glossary', termQueries: 1)
            ->assertSeeText('3 терминов')
            ->assertSeeText('профиль по 2 курсам')
            ->assertSeeTextInOrder(['Fixture term 3', 'Fixture term 2', 'Fixture term 1'])
            ->assertSeeTextInOrder(['Fixture large course', 'Fixture small course']);
    }

    public function test_filtered_list_preserves_the_global_term_total(): void
    {
        $this->seedTerms(3);

        $this->readGlossary('/dvaram/teaching-glossary?q=fixture-key-2', termQueries: 2)
            ->assertSeeText('3 терминов')
            ->assertSeeText('Fixture term 2')
            ->assertDontSeeText('Fixture term 1')
            ->assertDontSeeText('Fixture term 3');
    }

    public function test_capped_list_preserves_the_global_term_total_and_order(): void
    {
        $this->seedTerms(1501);

        $response = $this->readGlossary('/dvaram/teaching-glossary', termQueries: 2)
            ->assertSeeText('1501 терминов')
            ->assertSeeTextInOrder(['Fixture term 1501', 'Fixture term 1500', 'Fixture term 2'])
            ->assertDontSeeText('Fixture key 1 end');
        $this->assertCount(1500, $response->viewData('terms'));
    }

    private function seedTerms(int $count): void
    {
        $rows = [];
        for ($number = 1; $number <= $count; $number++) {
            $rows[] = [
                'cyrillic_form' => "fixture-key-{$number}",
                'lemma_slp1' => "Fixture term {$number}",
                'ru_gloss' => "Fixture key {$number} end",
                'corpus_freq' => $number + 20,
                'n_files' => 1,
                'n_courses' => 1,
            ];
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            TeachingGlossaryTerm::query()->insert($chunk);
        }
    }

    private function readGlossary(string $url, int $termQueries): TestResponse
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get($url)->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $reads = ['terms' => 0, 'courses' => 0];
        foreach ($queries as $query) {
            $sql = str_replace(['`', '"'], '', $query['query']);
            $this->assertDoesNotMatchRegularExpression('/\A\s*(?:insert|update|delete|replace)\b/i', $sql);
            if (preg_match('/\Aselect\b.*\bfrom\s+teaching_glossary_(terms|courses)\b/is', $sql, $match)) {
                $reads[$match[1]]++;
            }
        }

        $this->assertSame(['terms' => $termQueries, 'courses' => 1], $reads);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();

        return $response;
    }
}
