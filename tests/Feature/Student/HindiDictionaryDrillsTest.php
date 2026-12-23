<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\HindiDictionaryDrills;
use App\Services\HindiKostinaDictionary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H3206 — Kostina module dictionaries: flag, access, M1 glossary + check.
 */
class HindiDictionaryDrillsTest extends TestCase
{
    use RefreshDatabase;

    public function test_flag_off_returns_404_for_student(): void
    {
        config(['features.hindi_dictionary_drills' => false]);
        [$user] = $this->seedHindiStudent();

        $this->actingAs($user)
            ->get(route('student.programme.hindi.vocab'))
            ->assertNotFound();
    }

    public function test_guest_is_redirected(): void
    {
        config(['features.hindi_dictionary_drills' => true]);

        $this->get(route('student.programme.hindi.vocab'))
            ->assertRedirect();
    }

    public function test_entitled_student_sees_m1_glossary_and_checks_translate(): void
    {
        config([
            'features.hindi_dictionary_drills' => true,
            'features.hindi_programme_playlist' => true,
            'features.cabinet_hybrid' => false,
        ]);
        [$user] = $this->seedHindiStudent();

        $this->actingAs($user)
            ->get(route('student.programme.hindi.vocab'))
            ->assertOk()
            ->assertSee('data-testid="hindi-kostina-dict-index"', false)
            ->assertSee('data-module="M1"', false);

        $html = $this->actingAs($user)
            ->get(route('student.programme.hindi.vocab.show', 'M1'))
            ->assertOk()
            ->assertSee('data-testid="hindi-kostina-dict"', false)
            ->assertSee('आदाब', false)
            ->assertSee('здравствуйте (мус.)', false)
            ->assertSee('Как по-русски: आदाब', false)
            ->getContent();

        $this->assertStringContainsString('data-testid="hindi-drill-item"', $html);

        $this->assertSame(app(HindiKostinaDictionary::class)->version(), Cache::get('hindi-kostina:drills:v4:M1')['version']);

        $this->actingAs($user)
            ->postJson(route('student.programme.hindi.vocab.check', 'M1'), [
                'item_id' => 'M1-0004-tr',
                'answer' => 'здравствуйте',
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'item_id' => 'M1-0004-tr']);

        $this->postJson(route('student.programme.hindi.vocab.check', 'M2'), [
            'item_id' => 'M1-0004-tr',
            'answer' => 'здравствуйте',
        ])->assertNotFound();

        Cache::put('hindi-kostina:drills:v4:M1', ['version' => 'old', 'index' => ['items' => [], 'positions' => []]], 60);
        $this->postJson(route('student.programme.hindi.vocab.check', 'M1'), [
            'item_id' => 'M1-0004-tr',
            'answer' => 'здравствуйте',
        ])->assertOk()->assertJson(['ok' => true, 'item_id' => 'M1-0004-tr']);
    }

    public function test_translate_inputs_are_named_by_their_own_question(): void
    {
        config([
            'features.hindi_dictionary_drills' => true,
            'features.hindi_programme_playlist' => true,
            'features.cabinet_hybrid' => false,
        ]);
        [$user] = $this->seedHindiStudent();

        $html = $this->actingAs($user)
            ->get(route('student.programme.hindi.vocab.show', 'M1'))
            ->assertOk()->getContent();

        $crawler = new Crawler($html);
        $answers = $crawler->filter('[data-testid="hindi-drill-answer"]');
        $this->assertGreaterThan(1, $answers->count());
        foreach ($answers as $answer) {
            $labelId = $answer->getAttribute('aria-labelledby');
            $this->assertNotSame('', $labelId);
            $prompt = $crawler->filterXPath('//*[@id="'.$labelId.'"]');
            $this->assertCount(1, $prompt);
            $this->assertSame(
                $answer->parentNode->parentNode,
                $prompt->getNode(0)->parentNode,
            );
            $this->assertStringStartsWith('Как по-', $prompt->text());
        }
    }

    public function test_reverse_drills_distinguish_entries_with_the_same_short_gloss(): void
    {
        config([
            'features.hindi_dictionary_drills' => true,
            'features.hindi_programme_playlist' => true,
            'features.cabinet_hybrid' => false,
        ]);
        [$user] = $this->seedHindiStudent();

        $this->actingAs($user)
            ->get(route('student.programme.hindi.vocab.show', 'M3'))
            ->assertOk()
            ->assertSeeText('Как по-хинди: его, ее, этого, этой')
            ->assertSeeText('Как по-хинди: его, ее, того')
            ->assertSeeText('Как по-хинди: шкаф');

        foreach (['M3-0040-rv' => 'इसका', 'M3-0043-rv' => 'उसका'] as $id => $answer) {
            $this->postJson(route('student.programme.hindi.vocab.check', 'M3'), [
                'item_id' => $id,
                'answer' => $answer,
            ])->assertOk()->assertJson(['ok' => true, 'item_id' => $id]);
        }
    }

    public function test_reverse_drills_accept_explicit_alternatives_from_the_same_module_only(): void
    {
        config([
            'features.hindi_dictionary_drills' => true,
            'features.hindi_programme_playlist' => true,
            'features.cabinet_hybrid' => false,
        ]);
        [$user] = $this->seedHindiStudent();

        // A pre-upgrade cache may contain the same feed but no reverse alternatives.
        $oldKey = 'hindi-kostina:drills:v3:M5';
        $oldItems = array_map(
            static fn (array $item): array => array_diff_key($item, ['alternative_answers' => true]),
            app(HindiDictionaryDrills::class)->itemsFor('M5'),
        );
        $old = [
            'version' => app(HindiKostinaDictionary::class)->version(),
            'index' => [
                'items' => $oldItems,
                'positions' => array_flip(array_column($oldItems, 'id')),
            ],
        ];
        Cache::put($oldKey, $old, 3600);
        Cache::forget('hindi-kostina:drills:v4:M5');

        $this->actingAs($user)->get(route('student.programme.hindi.vocab.show', 'M5'))
            ->assertOk()->assertSeeText('Как по-хинди: мама')->assertSeeText('माँ')->assertSeeText('माता');
        $this->get(route('student.programme.hindi.vocab.show', 'M6'))
            ->assertOk()->assertSeeText('Как по-хинди: смысл')->assertSeeText('मतलब');

        foreach ([
            ['M5', 'M5-0120-rv', 'अम्मा', true],
            ['M5', 'M5-0120-rv', 'माँ', true],
            ['M5', 'M5-0120-rv', 'माता', true],
            ['M6', 'M6-0172-rv', 'अर्थ', true],
            ['M6', 'M6-0172-rv', 'मतलब', true],
            ['M5', 'M5-0120-rv', 'किताब', false],
            // तुम्हारा is in M3, not M1's «Ваш» exercise.
            ['M1', 'M1-0006-rv', 'आपका', true],
            ['M1', 'M1-0006-rv', 'तुम्हारा', false],
            // The complete Russian prompts distinguish these two forms.
            ['M3', 'M3-0040-rv', 'इसका', true],
            ['M3', 'M3-0040-rv', 'उसका', false],
            ['M3', 'M3-0043-rv', 'उसका', true],
            ['M3', 'M3-0043-rv', 'इसका', false],
            // Forward drills still check the translation, not Hindi synonyms.
            ['M5', 'M5-0120-tr', 'мама', true],
            ['M5', 'M5-0120-tr', 'माँ', false],
        ] as [$module, $id, $answer, $correct]) {
            $this->postJson(route('student.programme.hindi.vocab.check', $module), [
                'item_id' => $id,
                'answer' => $answer,
            ])->assertOk()->assertJson(['ok' => $correct, 'item_id' => $id]);
        }

        $this->assertSame($old, Cache::get($oldKey));
    }

    public function test_store_has_all_twelve_modules(): void
    {
        $dict = app(HindiKostinaDictionary::class);
        $this->assertCount(12, $dict->modules());
        $this->assertGreaterThanOrEqual(15, count($dict->entriesFor('M1')));
        $probe = app(HindiDictionaryDrills::class)->probe();
        $this->assertGreaterThanOrEqual(900, $probe['entry_total']);
    }

    /**
     * @return array{0: User, 1: Course, 2: Lesson}
     */
    private function seedHindiStudent(): array
    {
        $hindi = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $course = Course::factory()->create(['title' => 'Хинди гр. 3', 'slug' => 'hindi-gr3-dict']);
        $course->categories()->attach($hindi->id);
        $group = Group::create(['name' => 'Hindi-3-dict']);
        $course->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($course)->create([
            'title' => '1-е занятие',
            'sort_order' => 1,
            'block_number' => 1,
            'is_published' => true,
            'is_free' => false,
            'is_preview' => false,
        ]);
        $user = User::factory()->create();
        $user->groups()->attach($group->id);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        return [$user, $course, $lesson];
    }
}
