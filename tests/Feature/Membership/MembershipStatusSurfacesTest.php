<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Mail\MembershipRenewalMail;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\ClubMembershipService;
use App\Services\Membership\MembershipLabels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Студент видит, какая подписка у него активна (решение Ивана 08-12-2026).
 *
 * До этого на проде (CABINET_HYBRID) карточки не было вовсе, классический
 * кабинет называл любой платный уровень «Клуб», страница «Оплата получена» —
 * название курса членства без уровня и срока, письма о продлении уходили со
 * старыми именами, а «Записи» обещали подписчику «скоро · осень 2026». Здесь
 * закреплено, что все эти поверхности называют план теми же именами, что
 * витрина /klub, и молчат о бесплатном уровне.
 */
final class MembershipStatusSurfacesTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Лестница включена — как на проде с 01-12-2026. В phpunit.xml она
        // выключена: чужие тесты писались под контракт «до лестницы».
        config()->set('membership.ladder_v2.override', true);
        config()->set('features.membership_tiered', true);
    }

    /** Как в MembershipLadderLibraryGateTest: обычный купленный курс записей на полке. */
    private function studentWithRecordingCourse(): User
    {
        $user = User::factory()->create();
        $group = Group::create(['name' => 'G-membership-status']);
        $user->groups()->attach($group);

        $course = Course::factory()->create(['is_active' => true, 'format' => 'recorded']);
        $course->groups()->attach($group->id);

        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Лекция 1',
            'sort_order' => 1,
            'is_free' => true,
        ]);

        return $user;
    }

    private function period(User $user, array $overrides = []): ClubMembership
    {
        return ClubMembership::create(array_merge([
            'user_id' => $user->id,
            'payment_id' => null,
            'tier_code' => MembershipTier::Club,
            'term_months' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
            'grace_until' => now()->addDays(32),
            'grace_days' => 3,
            'source' => ClubMembership::SOURCE_MANUAL,
        ], $overrides));
    }

    public function test_hybrid_home_names_the_plan_and_what_it_includes(): void
    {
        config()->set('features.cabinet_hybrid', true);
        // Лестница обещает «ИИ-ответы» — это строка включённой функции (H8803).
        config()->set('features.lesson_ai', true);
        $user = User::factory()->create();
        $this->payClub($user, 3, MembershipTier::Club);
        $paidUntil = Carbon::parse(ClubMembership::query()->where('user_id', $user->id)->value('ends_at'));

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('data-membership-status', false)
            ->assertSee('>Подписка</p>', false)
            ->assertSee('>«Максимальный»</h3>', false)
            ->assertSee('Активна', false)
            ->assertSee('Оплачена до '.$paidUntil->translatedFormat('d F Y'), false)
            ->assertSee('Напоминания, когда платить', false)
            ->assertSee('ИИ-ответы на основе оцифрованных грамматик — по пройденным курсам', false)
            ->assertDontSee('по любым курсам', false)
            ->assertSee(route('membership.landing'), false)
            ->assertSee('Не продлевать', false);
    }

    public function test_plan_names_follow_the_ladder(): void
    {
        config()->set('features.cabinet_hybrid', true);
        // Строки лестницы про ИИ — обещание включённой функции (H8803).
        config()->set('features.lesson_ai', true);

        // «Оптимальный»: напоминания и библиотека, ИИ-ответов в нём нет.
        $basic = User::factory()->create();
        $this->payClub($basic, 1, MembershipTier::Basic);

        $this->actingAs($basic)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Оптимальный»</h3>', false)
            ->assertSee('Напоминания, когда платить', false)
            ->assertDontSee('оцифрованных грамматик', false);

        // «Премиум»: ИИ по любым курсам и запросы по стенограммам.
        $top = User::factory()->create();
        $this->payClub($top, 12, MembershipTier::Top);

        $this->actingAs($top)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Премиум»</h3>', false)
            ->assertSee('ИИ-ответы на основе оцифрованных грамматик — по любым курсам', false)
            ->assertSee('Запросы по стенограммам, презентациям и видео', false);
    }

    public function test_basic_card_renew_button_links_to_the_basic_checkout(): void
    {
        // H8973 (S-F1): «Оптимальный» (basic) снят с витрины трёхплановым
        // предложением H8790 — на включённой /klub карточки basic нет, и кнопка
        // «Продлить» вела туда, где его план не купить. Теперь она ведёт сразу
        // на штатный чекаут месячного базового тарифа.
        config()->set('features.cabinet_hybrid', true);
        $tariff = $this->clubTariff(1, MembershipTier::Basic);
        $user = User::factory()->create();
        $this->period($user, ['tier_code' => MembershipTier::Basic]);

        $response = $this->actingAs($user)->get(route('student.dashboard'));
        $response->assertOk();

        // Сверяем внутри секции карточки: в остальной странице /klub законно
        // ссылается баннер лестницы, его deep-link не касается.
        $html = (string) $response->getContent();
        $cardStart = strpos($html, 'data-membership-status');
        $this->assertNotFalse($cardStart, 'Карточки статуса нет на главной кабинета.');
        $cardEnd = strpos($html, '</section>', $cardStart);
        $this->assertNotFalse($cardEnd, 'Карточка статуса не закрыта </section>.');
        $card = (string) substr($html, $cardStart, $cardEnd - $cardStart);

        $this->assertStringContainsString('>«Оптимальный»</h3>', $card);
        $this->assertStringContainsString('href="'.route('checkout.show', $tariff).'"', $card, '«Продлить» не ведёт на чекаут базового тарифа.');
        $this->assertMatchesRegularExpression('/>\s*Продлить\s*<\/a>/u', $card);
        $this->assertStringNotContainsString(route('membership.landing'), $card, 'Карточка «Оптимального» всё ещё зовёт на витрину без его плана.');
    }

    public function test_vitrine_tiers_keep_the_klub_renew_link(): void
    {
        // Уровни витрины («Максимальный»/club) продаются на /klub — их кнопка
        // не переезжает: deep-link только у снятого с витрины basic.
        config()->set('features.cabinet_hybrid', true);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('href="'.route('membership.landing').'"', false);
    }

    public function test_basic_card_has_no_renew_button_while_the_contour_is_off(): void
    {
        // Ноль изменений при ВЫКЛ контура (пин #4715): карточки нет вовсе —
        // контроллер не передаёт период, ни «Продлить», ни чекаут-ссылки.
        config()->set('features.cabinet_hybrid', true);
        config()->set('features.club_membership', false);
        $this->clubTariff(1, MembershipTier::Basic);
        $user = User::factory()->create();
        $this->period($user, ['tier_code' => MembershipTier::Basic]);

        $response = $this->actingAs($user)
            ->get(route('student.dashboard'));
        $response->assertOk()
            ->assertDontSee('data-membership-status', false)
            ->assertDontSee('/checkout/', false);

        $this->assertDoesNotMatchRegularExpression(
            '/>\s*Продлить\s*<\/a>/u',
            (string) $response->getContent(),
        );
    }

    public function test_retired_basic_checkout_still_resolves_for_the_live_basic_case(): void
    {
        // Stop-условие H8973: план снят с витрины, но исторические тарифы
        // продаются как были (ThreeTierOffer::SOLD_TIERS = club/top, легаси и
        // архивные тиры guardCheckout не трогает). Чекаут basic — не 404/409.
        config()->set('features.membership_three_tier_offer', true);
        $tariff = $this->clubTariff(1, MembershipTier::Basic);

        $this->get(route('checkout.show', $tariff))
            ->assertOk()
            ->assertSee('Оформление заказа');
    }

    public function test_plan_names_follow_the_vitrine_while_the_ladder_is_off(): void
    {
        // Лестница ВЫКЛ: колонки /klub названы «Клуб» и «Базовый» — кабинет говорит то же.
        config()->set('membership.ladder_v2.override', false);
        config()->set('features.cabinet_hybrid', true);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Клуб»</h3>', false);
    }

    public function test_offer_names_are_used_on_the_card_when_the_offer_is_on(): void
    {
        // H8790: при включённом предложении клубный уровень на витрине — «Шикша».
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
        config()->set('features.cabinet_hybrid', true);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Шикша»</h3>', false);
    }

    public function test_card_lists_what_the_offer_page_promises(): void
    {
        // При включённом предложении H8790 /klub — «Чандала/Шикша/Арий», и его
        // обещания другие, чем у лестницы (у «Ария» нет «по любым курсам», зато
        // есть архив). Карточка повторяет живую витрину, а не снятую.
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
        config()->set('features.cabinet_hybrid', true);
        // H8803: строки про ИИ Сократа — обещание включённой функции.
        config()->set('features.lesson_ai', true);

        $shiksha = User::factory()->create();
        $this->payClub($shiksha, 1, MembershipTier::Club);

        $this->actingAs($shiksha)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Шикша»</h3>', false)
            ->assertSee('Все тренажёры и интерактивные упражнения', false)
            ->assertSee('Ответы ИИ Сократа по пройденным курсам', false)
            ->assertDontSee('оцифрованных грамматик', false);

        $arii = User::factory()->create();
        $this->payClub($arii, 1, MembershipTier::Top);

        $this->actingAs($arii)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Арий»</h3>', false)
            ->assertSee('Архив записей и библиотека курсов', false)
            ->assertSee('Запросы к ИИ Сократу по стенограммам и видео', false)
            ->assertDontSee('по любым курсам', false);
    }

    public function test_ai_promises_disappear_when_the_lesson_ai_release_is_off(): void
    {
        // H8803: «Ответы ИИ Сократа» — обещание ФУНКЦИИ под флагом. На проде
        // 09-12-2026 features.lesson_ai = OFF, а витрина и карточка обещали
        // вкладку, которой нет. Пока флаг выключен, строк нет ни там, ни там.
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
        config()->set('features.cabinet_hybrid', true);
        config()->set('features.lesson_ai', false);

        $this->get('/klub')->assertOk()
            ->assertDontSee('Ответы ИИ Сократа по пройденным курсам', false)
            ->assertDontSee('Запросы к ИИ Сократу по стенограммам и видео', false)
            ->assertDontSee('3 пробных запроса к ИИ Сократу', false)
            ->assertSee('Открытые уроки других курсов — 3 места в месяц', false);

        $shiksha = User::factory()->create();
        $this->payClub($shiksha, 1, MembershipTier::Club);

        $this->actingAs($shiksha)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Шикша»</h3>', false)
            ->assertSee('Все тренажёры и интерактивные упражнения', false)
            ->assertDontSee('Ответы ИИ Сократа по пройденным курсам', false);
    }

    /**
     * Страховка от дрейфа: обе витрины пишут списки прямо в Blade, в конфиге —
     * копия. Витрину переформулируют, конфиг забудут — и карточка обещает не
     * то, что страница. Здесь каждая строка ищется в HTML включённой витрины.
     *
     * @param  list<MembershipTier>  $tiers
     */
    #[DataProvider('vitrines')]
    public function test_card_includes_are_verbatim_on_the_vitrine_that_is_on(bool $offer, array $tiers): void
    {
        config()->set('features.membership_three_tier_offer', $offer);
        config()->set('features.membership_top', true);
        foreach ($tiers as $tier) {
            $this->clubTariff(1, $tier);
        }

        $html = $this->get('/klub')->assertOk()->getContent();

        foreach ($tiers as $tier) {
            foreach (app(MembershipLabels::class)->includesFor($tier) as $item) {
                // Строки предложения — дословно. Склеенную строку лестницы
                // («строка таблицы — ячейка») сверяем по строке таблицы: ячейка
                // стоит отдельно и в другом падеже.
                $needle = $offer ? $item : explode(' — ', $item)[0];

                $this->assertStringContainsString($needle, $html, "{$tier->value}: «{$item}»");
            }
        }
    }

    /** @return array<string, array{bool, list<MembershipTier>}> */
    public static function vitrines(): array
    {
        return [
            'лестница' => [false, [MembershipTier::Basic, MembershipTier::Club, MembershipTier::Top]],
            'предложение H8790' => [true, [MembershipTier::Club, MembershipTier::Top]],
        ];
    }

    public function test_free_tier_and_people_without_a_period_see_no_card(): void
    {
        config()->set('features.cabinet_hybrid', true);

        $plain = User::factory()->create();
        $this->actingAs($plain)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('data-membership-status', false);

        // Бесплатный уровень — грант, а не покупка: «оплачена до» о нём — неправда.
        $free = User::factory()->create();
        $this->period($free, ['tier_code' => MembershipTier::Free, 'grace_days' => 0]);

        $this->actingAs($free)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('data-membership-status', false);
    }

    public function test_a_period_without_a_stored_tier_does_not_break_the_cabinet(): void
    {
        // Failsafe H2744: колонки tier_code может не быть, а периоды до уровней
        // заведены без него. Статус — тот, что гейты реально дают; не 500.
        config()->set('features.membership_tiered', false);
        config()->set('features.cabinet_hybrid', true);
        $user = User::factory()->create();
        $this->period($user, ['tier_code' => null]);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('data-membership-status', false)
            ->assertSee('>«Максимальный»</h3>', false);

        $this->actingAs($user)
            ->get(route('student.library'))
            ->assertOk()
            ->assertSee('Подписка «Максимальный»', false)
            ->assertDontSee('скоро · осень 2026', false);
    }

    public function test_cancelled_renewal_is_shown_and_the_renew_button_is_not(): void
    {
        config()->set('features.cabinet_hybrid', true);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)->post(route('student.membership.cancel'));

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Продление отключено', false)
            ->assertSee('Мы не будем напоминать о продлении', false)
            ->assertSee('Включить продление обратно', false)
            ->assertDontSee('>Продлить</a>', false);
    }

    public function test_recovery_mode_keeps_the_status_but_hides_the_renew_button(): void
    {
        // R29: в recovery предложений о покупках нет; статус купленного остаётся.
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $html = view('student.partials.membership-status', [
            'clubMembership' => app(ClubMembershipService::class)->activeFor($user),
            'suppressOffers' => true,
        ])->render();

        $this->assertStringContainsString('data-membership-status', $html);
        $this->assertStringContainsString('«Максимальный»', $html);
        $this->assertStringNotContainsString('Продлить', $html);
    }

    public function test_classic_cabinet_names_the_plan_and_keeps_the_legal_wording(): void
    {
        config()->set('features.cabinet_hybrid', false);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>«Максимальный»</h3>', false)
            ->assertSee('право доступа', false)
            ->assertSee('мы у вас не отбираем', false)
            ->assertSee('Не продлевать', false);
    }

    public function test_records_page_shows_the_plan_status_instead_of_the_coming_soon_card(): void
    {
        config()->set('features.cabinet_hybrid', true);
        $user = $this->studentWithRecordingCourse();
        $this->payClub($user, 1, MembershipTier::Club);
        $paidUntil = Carbon::parse(ClubMembership::query()->where('user_id', $user->id)->value('ends_at'));

        $this->actingAs($user)
            ->get(route('student.library'))
            ->assertOk()
            ->assertSee('Подписка «Максимальный»', false)
            ->assertSee('активна до '.$paidUntil->translatedFormat('d F Y'), false)
            ->assertDontSee('скоро · осень 2026', false);
    }

    public function test_records_page_keeps_the_coming_soon_card_for_a_free_tier_person(): void
    {
        // Лестница ВЫКЛ: на «Записи» пускает купленный курс, слот R8/R24 — на месте.
        config()->set('features.cabinet_hybrid', true);
        config()->set('membership.ladder_v2.override', false);
        $user = $this->studentWithRecordingCourse();
        $this->period($user, ['tier_code' => MembershipTier::Free, 'grace_days' => 0]);

        $this->actingAs($user)
            ->get(route('student.library'))
            ->assertOk()
            ->assertDontSee('data-membership-status', false)
            ->assertSee('скоро · осень 2026', false);
    }

    public function test_payment_success_page_names_the_subscription_and_its_term(): void
    {
        $user = User::factory()->create();
        $this->payClub($user, 3, MembershipTier::Club);
        $paidUntil = Carbon::parse(ClubMembership::query()->where('user_id', $user->id)->value('ends_at'));

        $this->actingAs($user)
            ->get('/payment/success')
            ->assertOk()
            ->assertSee('Оплата получена')
            ->assertSee('Подписка «Максимальный» — на квартал', false)
            ->assertSee('Подписка активна до '.$paidUntil->translatedFormat('d F Y'), false);
    }

    public function test_payment_success_page_names_the_subscription_before_the_webhook_confirms(): void
    {
        // Вебхук ещё не пришёл: период не заведён, но что куплено — уже известно из ключа.
        $user = User::factory()->create();
        $tariff = $this->clubTariff(1, MembershipTier::Basic);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $this->clubCourse->id,
            'amount' => (float) $tariff->price,
            'tariff' => $tariff->accessKey(),
            'status' => 'pending',
        ]);

        $this->actingAs($user)
            ->get('/payment/success')
            ->assertOk()
            ->assertSee('Платеж принят')
            ->assertSee('Подписка «Оптимальный» — на месяц', false)
            ->assertDontSee('Подписка активна до', false);
    }

    public function test_payment_success_page_does_not_guess_a_levelless_club_payment(): void
    {
        // Ручной платёж на курсе членства ключом без уровня: какой это уровень и
        // срок — из платежа не следует (при включённых уровнях период и вовсе не
        // заводится). Страница называет покупку подпиской и не выдумывает остальное.
        $user = User::factory()->create();
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $this->clubCourse->id,
            'amount' => 2000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        $this->actingAs($user)
            ->get('/payment/success')
            ->assertOk()
            ->assertSee('Оплата получена')
            ->assertSee('>Подписка</span>', false)
            ->assertDontSee('«Максимальный»', false)
            ->assertDontSee('Подписка активна до', false);
    }

    public function test_payment_success_page_still_names_an_ordinary_course(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create(['title' => 'Санскрит с нуля']);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 5000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        $this->actingAs($user)
            ->get('/payment/success')
            ->assertOk()
            ->assertSee('Санскрит с нуля')
            ->assertDontSee('>Подписка</span>', false);
    }

    public function test_payment_success_page_is_unchanged_while_the_membership_contour_is_off(): void
    {
        // Флаг контура ВЫКЛ = ноль изменений поведения: страница оплаты как до релиза.
        config()->set('features.club_membership', false);
        $user = User::factory()->create();
        $tariff = $this->clubTariff(3, MembershipTier::Club);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $this->clubCourse->id,
            'amount' => (float) $tariff->price,
            'tariff' => $tariff->accessKey(),
            'status' => 'paid',
        ]);

        $this->actingAs($user)
            ->get('/payment/success')
            ->assertOk()
            ->assertSee('Оплата получена')
            ->assertSee($this->clubCourse->title, false)
            ->assertDontSee('>Подписка</span>', false);
    }

    public function test_renewal_reminder_names_the_plan_as_the_vitrine_does(): void
    {
        config()->set('features.membership_renewal_reminders', true);
        config()->set('access_window.enabled_course_ids', []);
        $user = User::factory()->create(['email' => 'member@example.com']);
        $this->period($user, [
            'source' => ClubMembership::SOURCE_PAYMENT,
            'starts_at' => now()->subDays(28),
            'ends_at' => now()->addDays(2),
            'grace_until' => now()->addDays(5),
        ]);

        $this->artisan('membership:renewal-reminders', ['--send' => true])->assertSuccessful();

        Mail::assertSent(MembershipRenewalMail::class, function (MembershipRenewalMail $mail): bool {
            return str_contains($mail->text, 'подписка «Максимальный»');
        });
    }
}
