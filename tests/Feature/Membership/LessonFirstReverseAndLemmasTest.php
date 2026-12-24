<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;

/**
 * H9063: клубная полировка lesson-first (гриль-раунд 15-12-2026).
 *
 * Q9: локусы — человекочитаемые цели, сырые коды не рендерятся, ссылок нет
 * (D6). Q12: порядок свидетелей русско-первый (порядок чтения, не силы).
 * Q10: лемма-слой из topics.yml рендерится таблицей. Q7+Q11: «ещё в уроках»
 * в карточке темы + страница «тема → уроки» (внутренние ссылки only).
 */
final class LessonFirstReverseAndLemmasTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
    }

    private function clubMember(): User
    {
        $member = User::factory()->create();
        $this->payClub($member, 1, MembershipTier::Club);

        return $member;
    }

    public function test_topics_page_gates_same_capability(): void
    {
        $this->get('/dvaram/lesson-first/topics')->assertRedirect();

        $free = User::factory()->create();
        $this->actingAs($free)->get('/dvaram/lesson-first/topics')
            ->assertRedirect(route('student.lesson-first'));
    }

    public function test_topics_page_lists_reverse_index_with_internal_links_only(): void
    {
        $club = $this->clubMember();

        $response = $this->actingAs($club)->get('/dvaram/lesson-first/topics');
        $response->assertOk()
            ->assertSee('visarga-sandhi', false)
            ->assertSee('Обратный указатель', false);

        $html = (string) $response->getContent();
        // Внутренние ссылки на разборы урока присутствуют…
        $this->assertStringContainsString('/dvaram/lesson-first?lesson=', $html);
        // …внешних ссылок на публичный GitHub Pages нет (D6).
        $this->assertStringNotContainsString('gasyoun.github.io', $html);
        $this->assertStringNotContainsString('github.com/gasyoun/SanskritGrammar', $html);
    }

    public function test_topics_page_search_filters_topics(): void
    {
        $club = $this->clubMember();

        $this->actingAs($club)->get('/dvaram/lesson-first/topics?q=visarga')
            ->assertOk()
            ->assertSee('visarga-sandhi', false)
            ->assertDontSee('present-class-i', false);
    }

    public function test_lemma_layer_renders_as_table(): void
    {
        $club = $this->clubMember();

        $this->actingAs($club)->get('/dvaram/lesson-first?lesson=I')
            ->assertOk()
            ->assertSee('Лемма-слой', false)
            ->assertSee('падать, лететь', false)
            ->assertSee('A₁', false);
    }

    public function test_loci_render_human_readable_without_raw_codes(): void
    {
        $club = $this->clubMember();

        $response = $this->actingAs($club)->get('/dvaram/lesson-first?lesson=I');
        $response->assertOk()
            ->assertSee('Кочергина 1998, занятие XV', false)
            ->assertSee('Кнауэр 1908, фраза Nr.1', false)
            ->assertSee('Зализняк 1978, §114-121', false)
            ->assertDontSee('kochergina-lesson:XV', false)
            ->assertDontSee('knauer-fraza:Nr.1', false);
    }

    public function test_ru_first_witness_order_beats_json_insertion_order(): void
    {
        // Урок XXXI, cardinal-numerals: в JSON Зализняк-1978 стоит ПЕРЕД
        // Кнауэром (порядок вставки); русско-первый рендер обязан поставить
        // Кнауэра (ранг 2) раньше Зализняка (ранг 4).
        $club = $this->clubMember();

        $html = (string) $this->actingAs($club)->get('/dvaram/lesson-first?lesson=XXXI')->getContent();
        $knauer = mb_strpos($html, 'Кнауэр 1908, фраза Nr.8');
        $z1978 = mb_strpos($html, 'Зализняк 1978, §108');
        $this->assertNotFalse($knauer);
        $this->assertNotFalse($z1978);
        $this->assertLessThan($z1978, $knauer, 'Кнауэр (ранг 2) должен рендериться раньше Зализняка-1978 (ранг 4)');
    }

    public function test_sibling_lessons_block_renders_inside_topic_cards(): void
    {
        // Тема visarga-sandhi встречается в нескольких уроках — карточка
        // урока I обязана показать «Ещё в уроках» с внутренними чипами.
        $club = $this->clubMember();

        $response = $this->actingAs($club)->get('/dvaram/lesson-first?lesson=I');
        $response->assertOk()
            ->assertSee('Ещё в уроках:', false);

        $html = (string) $response->getContent();
        $this->assertStringContainsString('/dvaram/lesson-first?lesson=', $html);
    }
}
