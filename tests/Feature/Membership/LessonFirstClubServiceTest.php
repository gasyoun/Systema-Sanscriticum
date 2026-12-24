<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\DomCrawler\Crawler;

/**
 * H8849: lesson-first разборы Бюлера как клубный сервис (денежный контур).
 *
 * Решения раунда 08-12-2026: D7 — capability `lesson_first_concordance`
 * (минимальный тир club); D8 — входит в клуб 2000 ₽/мес, отдельного чекаута
 * нет; D9 — не-клуб видит тизер с CTA на страницу членства, не 403-простыню.
 * Контент отдаётся из приватных файлов Systema; публичный сайт SanskritGrammar
 * сужается только после живого деплоя этого сервиса (порядок фаз H8849).
 */
final class LessonFirstClubServiceTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
    }

    public function test_capability_is_pinned_to_club_and_membership_prices_untouched(): void
    {
        $this->assertSame('club', config('membership.capabilities.lesson_first_concordance'));
        // D8: цены и тиры членства не менялись, отдельного чекаута нет.
        $this->assertSame(['monthly_price' => 2000], config('membership.tiers.club'));
        $this->assertSame(2000, config('membership.offer_2026_12.tiers.club.term_prices.1'));
    }

    public function test_guides_payload_carries_only_verbatim_sourced_lessons(): void
    {
        $path = resource_path('data/lesson_first_guides.json');
        $this->assertFileExists($path);

        $payload = json_decode((string) file_get_contents($path), true);
        $this->assertSame(['XXX', 'XXXI'], array_keys($payload['lessons'] ?? []));
        $this->assertSame(10, count($payload['lessons']['XXX']['route'] ?? []));
        $this->assertSame(10, count($payload['lessons']['XXXI']['route'] ?? []));
        $this->assertStringContainsString('topics.yml', (string) ($payload['source'] ?? ''));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/dvaram/lesson-first')->assertRedirect();
    }

    public function test_free_and_basic_members_see_teaser_not_403(): void
    {
        // Free = действующий вход без оплаченного членства (free-tier флаг
        // включён в обвязке); Basic = платный тир ниже club.
        $free = User::factory()->create();
        $this->actingAs($free)->get('/dvaram/lesson-first')
            ->assertOk()
            ->assertSee('Подключить клуб')
            ->assertSee('Урок I —')
            ->assertDontSee('Гид-маршрут по уроку');

        $basic = User::factory()->create();
        $this->payClub($basic, 1, MembershipTier::Basic);

        $this->actingAs($basic)->get('/dvaram/lesson-first')
            ->assertOk()
            ->assertSee('Подключить клуб')
            ->assertDontSee('Гид-маршрут по уроку');
    }

    public function test_club_and_top_members_see_all_lessons_and_guides(): void
    {
        foreach ([MembershipTier::Club, MembershipTier::Top] as $tier) {
            $member = User::factory()->create();
            $this->payClub($member, 1, $tier);

            $response = $this->actingAs($member)->get('/dvaram/lesson-first');
            $response->assertOk()
                ->assertSee('Гид-маршрут по уроку')
                ->assertSee('seṭ и aniṭ');

            // Считаем ровно заголовки секций уроков, не упоминания «Урок N.» в тексте.
            $this->assertSame(48, preg_match_all('/text-lg font-semibold text-gray-900\">Урок /u', (string) $response->getContent()));
        }
    }

    public function test_club_search_and_lesson_filter_still_work(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $this->actingAs($club)->get('/dvaram/lesson-first?lesson=XXX')
            ->assertOk()
            ->assertSee('Гид-маршрут по уроку');

        $response = $this->actingAs($club)->get('/dvaram/lesson-first?q=visarga&lesson=XXX')->assertOk();
        $page = new Crawler($response->getContent());
        $form = $page->filter('form[action="'.route('student.lesson-first').'"]');
        $this->assertSame('GET', $form->attr('method'));
        $this->assertSame('Поиск по теме, правилу, автору или локусу', $form->filter('label[for="lesson-first-search"]')->text());
        $this->assertSame('visarga', $form->filter('input#lesson-first-search[name="q"]')->attr('value'));
        $this->assertSame('Урок', $form->filter('label[for="lesson-first-lesson"]')->text());
        $this->assertSame('XXX', $form->filter('select#lesson-first-lesson[name="lesson"] option[selected]')->attr('value'));
    }

    public function test_service_grants_no_course_access_rows(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $this->actingAs($club)->get('/dvaram/lesson-first')->assertOk();

        // Сервис — статические письменные материалы: никаких новых платежей
        // и групп он не создаёт, доступ к чужим курсам не расширяет.
        $this->assertSame(1, Payment::query()->where('user_id', $club->id)->count());
        // Ровно одна группа — клубная от членства (grant при оплате); сервис
        // поверх неё ни групп, ни платежей не добавляет.
        $this->assertSame(1, DB::table('group_user')->where('user_id', $club->id)->count());
        $this->assertTrue(DB::table('group_user')->where('user_id', $club->id)->where('group_id', $this->clubGroup->id)->exists());
    }
}
