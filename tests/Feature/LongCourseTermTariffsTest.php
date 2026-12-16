<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\TariffForeignPrice;
use App\Models\User;
use App\Services\Payments\PaypalForeignPriceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H8796 — квартальные (−5%) и годовые (−15%) тарифы на 5 длинных курсах,
 * гейт скидок по активной подписке (<2000 / ≥2000 / ≥5000), переключатель срока
 * на /k/{slug} и /checkout/{tariff}, округление вверх (ceil) для EUR-пейлистов.
 */
final class LongCourseTermTariffsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();

        Config::set('features.club_membership', true);
        Config::set('features.membership_tiered', true);
        Config::set('features.membership_top', true);
        Config::set('features.long_course_term_tariffs', true);
        Config::set('features.paypal_eur_ceil', true);
        Config::set('features.paypal_fixed_price_list', true);
        Config::set('services.exchangerate.key', 'test-key');
        Config::set('services.paypal.fixed_price_markup', 0.08);
        Config::set('services.paypal.enabled', true);

        Http::fake([
            'api.exchangerate.host/*' => Http::response([
                'success' => true,
                'source' => 'USD',
                'quotes' => ['USDRUB' => 100.0, 'USDEUR' => 1.0],
            ]),
            'enter.tochka.com/*' => Http::response([
                'Data' => [
                    'paymentLink' => 'https://pay.tochka.com/redirect/h8796',
                    'paymentLinkId' => 'tochka_h8796_001',
                ],
            ], 200),
        ]);
    }

    private function makeLongCourse(string $slug, string $title, int $blockPrice, int $currentBlock = 1): Course
    {
        $course = Course::factory()->create([
            'slug' => $slug,
            'title' => $title,
            'is_active' => true,
            'is_visible' => true,
            'is_completed' => false,
            'format' => 'live',
        ]);

        $group = Group::create(['name' => $title.' — группа']);
        $course->groups()->attach($group->id);

        foreach (range(1, max($currentBlock + 11, 12)) as $n) {
            $block = CourseBlock::create([
                'course_id' => $course->id,
                'number' => $n,
                'title' => 'Блок '.$n,
                'is_active' => true,
                'is_current' => $n === $currentBlock,
            ]);

            if ($n <= $currentBlock + 2) {
                Tariff::factory()->for($course)->create([
                    'title' => 'Блок '.$n,
                    'type' => 'block',
                    'block_number' => $n,
                    'course_block_id' => $block->id,
                    'price' => $blockPrice,
                    'is_active' => true,
                ]);
            }

            Lesson::factory()->for($course)->create([
                'title' => "Урок блока {$n}",
                'block_number' => $n,
                'sort_order' => $n,
                'is_published' => true,
            ]);
        }

        return $course;
    }

    private function grantMembership(User $user, MembershipTier $tier): ClubMembership
    {
        return ClubMembership::create([
            'user_id' => $user->id,
            'tier_code' => $tier,
            'term_months' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'grace_until' => now()->addMonth()->addDays(3),
            'grace_days' => 3,
            'source' => ClubMembership::SOURCE_MANUAL,
        ]);
    }

    public function test_ensure_command_dry_run_writes_nothing_and_apply_is_idempotent_across_all_five_courses(): void
    {
        $courses = [
            $this->makeLongCourse('grammatika-po-kocerginoi-gr61', 'Грамматика по Кочергиной гр.61', 8000, 5),
            $this->makeLongCourse('grammatika-po-biulleru-gr27', 'Грамматика по Бюллеру гр.27', 8000, 10),
            $this->makeLongCourse('sintaksis-sanskrita', 'Синтаксис санскрита', 4800, 69),
            $this->makeLongCourse('yoga-vasistha', 'Медленное чтение Йога-васиштхи', 4800, 14),
            $this->makeLongCourse('izbrannye-glavy-iz-bxagavadgity-4-cikl', 'Избранные главы из Бхагавадгиты 4 цикл', 3000, 13),
        ];

        $shortCourse = $this->makeLongCourse('letnii-intensiv-2026', 'Короткий интенсив', 6000, 1);

        $beforeCount = Tariff::query()->count();

        $this->artisan('courses:ensure-long-term-tariffs')
            ->assertSuccessful();

        $this->assertSame($beforeCount, Tariff::query()->count());
        $this->assertDatabaseCount('tariff_foreign_prices', 0);

        $this->artisan('courses:ensure-long-term-tariffs', ['--apply' => true])
            ->assertSuccessful();

        foreach ($courses as $course) {
            $bundles = Tariff::query()
                ->where('course_id', $course->id)
                ->where('type', 'bundle')
                ->where('is_active', true)
                ->get();

            $this->assertCount(2, $bundles, "Expected 3m and 12m bundles on {$course->slug}");

            $quarterly = $bundles->first(fn (Tariff $t) => ((int) $t->end_block - (int) $t->start_block + 1) === 3);
            $annual = $bundles->first(fn (Tariff $t) => ((int) $t->end_block - (int) $t->start_block + 1) === 12);

            $this->assertNotNull($quarterly);
            $this->assertNotNull($annual);

            $basePrice = (float) $course->tariffs()->where('type', 'block')->value('price');
            $this->assertEqualsWithDelta($basePrice * 3, (float) $quarterly->price, 0.01);
            $this->assertEqualsWithDelta($basePrice * 12, (float) $annual->price, 0.01);

            $this->assertDatabaseHas('tariff_foreign_prices', [
                'tariff_id' => $quarterly->id,
                'currency' => 'EUR',
            ]);
            $this->assertDatabaseHas('tariff_foreign_prices', [
                'tariff_id' => $annual->id,
                'currency' => 'EUR',
            ]);
        }

        // Краткий курс не затронут.
        $this->assertSame(0, Tariff::query()->where('course_id', $shortCourse->id)->where('type', 'bundle')->count());

        // Повторный прогон идемпотентен — дублей нет.
        $afterFirstApply = Tariff::query()->count();
        $this->artisan('courses:ensure-long-term-tariffs', ['--apply' => true])
            ->assertSuccessful();
        $this->assertSame($afterFirstApply, Tariff::query()->count());
    }

    public function test_eur_paylist_prices_use_plain_ceil_instead_of_nice_five_step(): void
    {
        // При fx=100 и markup=0.08:
        //  8 000 ₽  -> 86.40  -> ceil = 87 € (ранее roundUpToNice давал 90 €)
        //  24 000 ₽ -> 259.20 -> ceil = 260 €
        //  96 000 ₽ -> 1036.80 -> ceil = 1037 €
        //  22 800 ₽ (3м −5%) -> 246.24 -> ceil = 247 €
        //  81 600 ₽ (12м −15%) -> 881.28 -> ceil = 882 €
        $this->assertSame(87.0, PaypalForeignPriceService::roundUpEurCeil(86.40));
        $this->assertSame(87.0, PaypalForeignPriceService::roundUpEurCeil(87.00));
        $this->assertSame(260.0, PaypalForeignPriceService::roundUpEurCeil(259.20));
        $this->assertSame(1037.0, PaypalForeignPriceService::roundUpEurCeil(1036.80));

        $course = $this->makeLongCourse('grammatika-po-kocerginoi-gr61', 'Грамматика по Кочергиной гр.61', 8000, 1);
        $this->artisan('courses:ensure-long-term-tariffs', ['--apply' => true])->assertSuccessful();

        $oneMonth = Tariff::query()->where('course_id', $course->id)->where('type', 'block')->firstOrFail();
        $quarterly = Tariff::query()->where('course_id', $course->id)->where('type', 'bundle')->where('end_block', 3)->firstOrFail();
        $annual = Tariff::query()->where('course_id', $course->id)->where('type', 'bundle')->where('end_block', 12)->firstOrFail();

        $this->assertEqualsWithDelta(87.0, (float) TariffForeignPrice::where('tariff_id', $oneMonth->id)->where('currency', 'EUR')->value('price'), 0.01);
        $this->assertEqualsWithDelta(260.0, (float) TariffForeignPrice::where('tariff_id', $quarterly->id)->where('currency', 'EUR')->value('price'), 0.01);
        $this->assertEqualsWithDelta(1037.0, (float) TariffForeignPrice::where('tariff_id', $annual->id)->where('currency', 'EUR')->value('price'), 0.01);

        // Для обладателя «Арий» (≥5 000) PayPal EUR-цена годового тарифа считается от 81 600 ₽ с ceil = 882 €.
        $topUser = User::factory()->create();
        $this->grantMembership($topUser, MembershipTier::Top);
        $prices = app(PaypalForeignPriceService::class);
        $this->assertEqualsWithDelta(882.0, $prices->priceFor($annual, 'EUR', $topUser)['price'], 0.01);
        $this->assertEqualsWithDelta(247.0, $prices->priceFor($quarterly, 'EUR', $topUser)['price'], 0.01);

        // Форма /paypal/{tariff} показывает EUR цену даже если USD отсутствует (только EUR в пейлисте).
        Http::fake([
            'api.exchangerate.host/*' => Http::response(['success' => false], 500),
        ]);
        $this->get('/paypal/'.$quarterly->id)
            ->assertOk()
            ->assertSee('260 €');
    }

    public function test_membership_tier_gates_five_and_fifteen_percent_discounts_and_grants_bundle_blocks(): void
    {
        $course = $this->makeLongCourse('grammatika-po-kocerginoi-gr61', 'Грамматика по Кочергиной гр.61', 8000, 5);
        $this->artisan('courses:ensure-long-term-tariffs', ['--apply' => true])->assertSuccessful();

        $oneMonth = Tariff::query()->where('course_id', $course->id)->where('type', 'block')->where('block_number', 5)->firstOrFail();
        $quarterly = Tariff::query()->where('course_id', $course->id)->where('type', 'bundle')->where('start_block', 5)->where('end_block', 7)->firstOrFail();
        $annual = Tariff::query()->where('course_id', $course->id)->where('type', 'bundle')->where('start_block', 5)->where('end_block', 16)->firstOrFail();

        // 1) Нет подписки / Free (0 ₽) / Basic (1 000 ₽) -> полные цены (8 000 / 24 000 / 96 000).
        $noSubUser = User::factory()->create();
        $freeUser = User::factory()->create();
        $this->grantMembership($freeUser, MembershipTier::Free);
        $basicUser = User::factory()->create();
        $this->grantMembership($basicUser, MembershipTier::Basic);

        foreach ([null, $noSubUser, $freeUser, $basicUser] as $u) {
            $this->assertEqualsWithDelta(8000.0, $oneMonth->calculateFinalPriceForUser($u), 0.01);
            $this->assertEqualsWithDelta(24000.0, $quarterly->calculateFinalPriceForUser($u), 0.01);
            $this->assertEqualsWithDelta(96000.0, $annual->calculateFinalPriceForUser($u), 0.01);
        }

        // 2) Подписка ≥ 2 000 ₽/мес («Шикша» / club) -> −5% на 3 мес (22 800 ₽), но полная цена на 12 мес (96 000 ₽).
        $clubUser = User::factory()->create();
        $this->grantMembership($clubUser, MembershipTier::Club);

        $this->assertEqualsWithDelta(8000.0, $oneMonth->calculateFinalPriceForUser($clubUser), 0.01);
        $this->assertEqualsWithDelta(22800.0, $quarterly->calculateFinalPriceForUser($clubUser), 0.01);
        $this->assertEqualsWithDelta(96000.0, $annual->calculateFinalPriceForUser($clubUser), 0.01);

        // 3) Подписка ≥ 5 000 ₽/мес («Арий» / top) -> −5% на 3 мес (22 800 ₽) И −15% на 12 мес (81 600 ₽).
        $topUser = User::factory()->create();
        $this->grantMembership($topUser, MembershipTier::Top);

        $this->assertEqualsWithDelta(8000.0, $oneMonth->calculateFinalPriceForUser($topUser), 0.01);
        $this->assertEqualsWithDelta(22800.0, $quarterly->calculateFinalPriceForUser($topUser), 0.01);
        $this->assertEqualsWithDelta(81600.0, $annual->calculateFinalPriceForUser($topUser), 0.01);

        // Реальный checkout POST для Club-подписчика на 3 мес создаёт Payment на 22 800 ₽ и открывает блоки 5–7 при оплате.
        $this->actingAs($clubUser)
            ->post(route('payment.create'), [
                'tariff_id' => $quarterly->id,
                'oferta_accepted' => '1',
                'pd_consent' => '1',
            ])
            ->assertRedirect('https://pay.tochka.com/redirect/h8796');

        $clubPayment = Payment::query()->where('user_id', $clubUser->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(22800.0, (float) $clubPayment->amount, 0.01);
        $this->assertSame(5, (int) $clubPayment->discount_percent);
        $this->assertSame(5, (int) $clubPayment->start_block);
        $this->assertSame(7, (int) $clubPayment->end_block);

        $clubPayment->update(['status' => 'paid']);
        $unlockedKeys = Payment::query()
            ->where('user_id', $clubUser->id)
            ->where('course_id', $course->id)
            ->where('status', 'paid')
            ->pluck('tariff')
            ->all();
        $this->assertContains('block_5', $unlockedKeys);
        $this->assertContains('block_6', $unlockedKeys);
        $this->assertContains('block_7', $unlockedKeys);

        // Реальный checkout POST для Basic-подписчика на 3 мес создаёт Payment на полные 24 000 ₽ без скидки.
        $this->actingAs($basicUser)
            ->post(route('payment.create'), [
                'tariff_id' => $quarterly->id,
                'oferta_accepted' => '1',
                'pd_consent' => '1',
            ])
            ->assertRedirect('https://pay.tochka.com/redirect/h8796');

        $basicPayment = Payment::query()->where('user_id', $basicUser->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(24000.0, (float) $basicPayment->amount, 0.01);
        $this->assertNull($basicPayment->discount_percent);
    }

    public function test_course_card_and_checkout_render_term_switcher_and_hints_by_subscription_tier(): void
    {
        $course = $this->makeLongCourse('sintaksis-sanskrita', 'Синтаксис санскрита', 4800, 1);
        $this->artisan('courses:ensure-long-term-tariffs', ['--apply' => true])->assertSuccessful();

        $oneMonth = Tariff::query()->where('course_id', $course->id)->where('type', 'block')->where('block_number', 1)->firstOrFail();
        $quarterly = Tariff::query()->where('course_id', $course->id)->where('type', 'bundle')->where('end_block', 3)->firstOrFail();
        $annual = Tariff::query()->where('course_id', $course->id)->where('type', 'bundle')->where('end_block', 12)->firstOrFail();

        // Гость: видит полные цены (4 800 / 14 400 / 57 600), подсказку про Шикшу/Ария и ссылки на чекаут.
        $guestCard = $this->get('/k/'.$course->slug)->assertOk();
        $guestCard->assertSee('data-testid="long-course-term-selector"', false);
        $guestCard->assertSee('1 мес');
        $guestCard->assertSee('3 мес (−5%)');
        $guestCard->assertSee('12 мес (−15%)');
        $guestCard->assertSee('14 400');
        $guestCard->assertSee('57 600');
        $guestCard->assertSee('Шикша');
        $guestCard->assertSee('Арий');
        $guestCard->assertSee(route('checkout.show', $oneMonth), false);
        $guestCard->assertSee(route('checkout.show', $quarterly), false);
        $guestCard->assertSee(route('checkout.show', $annual), false);

        // Подписчик «Шикша» (2 000 ₽): 3 мес показывает 13 680 ₽ (−5%), 12 мес остаётся 57 600 ₽ с подсказкой про «Арий».
        $clubUser = User::factory()->create();
        $this->grantMembership($clubUser, MembershipTier::Club);

        $this->actingAs($clubUser)
            ->get('/k/'.$course->slug)
            ->assertOk()
            ->assertSee('13 680')
            ->assertSee('57 600');

        // Чекаут квартала для «Шикша»: переключатель сроков + бейдж скидки −5% + итог 13 680 ₽.
        $this->actingAs($clubUser)
            ->get(route('checkout.show', $quarterly))
            ->assertOk()
            ->assertSee('data-testid="checkout-term-selector"', false)
            ->assertSee('data-testid="checkout-membership-term-discount"', false)
            ->assertSee('Скидка по подписке «Шикша»: −5%')
            ->assertSee('13 680');

        // Чекаут года для «Шикша»: подсказка про «Арий» и полная цена 57 600 ₽.
        $this->actingAs($clubUser)
            ->get(route('checkout.show', $annual))
            ->assertOk()
            ->assertSee('data-testid="checkout-term-discount-hint"', false)
            ->assertSee('Арий')
            ->assertSee('57 600');

        // Подписчик «Арий» (5 000 ₽): чекаут года показывает −15% и итог 48 960 ₽.
        $topUser = User::factory()->create();
        $this->grantMembership($topUser, MembershipTier::Top);

        $this->actingAs($topUser)
            ->get(route('checkout.show', $annual))
            ->assertOk()
            ->assertSee('Скидка по подписке «Арий»: −15%')
            ->assertSee('48 960');
    }

    public function test_course_card_names_each_package_range_before_selecting_it(): void
    {
        $course = $this->makeLongCourse('grammatika-po-kocerginoi-range-fixture', 'Длинный курс (тест)', 4800, 14);
        $current = $course->tariffs()->where('type', 'block')->where('block_number', 14)->firstOrFail();
        $quarter = Tariff::factory()->for($course)->create([
            'title' => 'Тестовый пакет на три блока',
            'type' => 'bundle',
            'start_block' => 1,
            'end_block' => 3,
            'price' => 14400,
        ]);
        $year = Tariff::factory()->for($course)->create([
            'title' => 'Тестовый пакет на двенадцать блоков',
            'type' => 'bundle',
            'start_block' => 1,
            'end_block' => 12,
            'price' => 57600,
        ]);

        $html = $this->get(route('shop.course.show', $course->slug))->assertOk()->getContent();
        $selector = (new Crawler($html))->filter('[data-testid="long-course-term-selector"]');
        $this->assertCount(1, $selector);
        $this->assertSame(route('checkout.show', $current), $selector->filter('a[x-text]')->attr('href'));
        $this->assertSame('Блок 14', $selector->filter('[x-text="options[selected].blocks_label"]')->text());

        $buttons = $selector->filter('button');
        $links = $selector->filter('.sr-only a');
        $this->assertCount(3, $buttons);
        $this->assertCount(3, $links);

        foreach ([
            [$current, '1 мес', null],
            [$quarter, '3 мес', 'Блоки 1–3'],
            [$year, '12 мес', 'Блоки 1–12'],
        ] as $index => [$tariff, $label, $range]) {
            $buttonText = $buttons->eq($index)->text();
            $link = $links->eq($index);
            $amount = number_format((float) $tariff->price, 0, '.', ' ').' ₽';

            $this->assertSame(route('checkout.show', $tariff), $link->attr('href'));
            $this->assertStringContainsString($label, $buttonText);
            $this->assertStringContainsString($label, $link->text());
            $this->assertStringContainsString($amount, $buttonText);
            $this->assertStringContainsString($amount, $link->text());

            if ($range === null) {
                $this->assertStringNotContainsString('Блок 14', $buttonText);
                $this->assertSame($label.' — '.$amount, $link->text());
            } else {
                $this->assertStringContainsString($range, $buttonText);
                $this->assertStringContainsString($range, $link->text());
            }
        }
    }

    public function test_feature_flag_off_keeps_storefront_and_checkout_prod_inert(): void
    {
        Config::set('features.long_course_term_tariffs', false);

        $course = $this->makeLongCourse('yoga-vasistha', 'Медленное чтение Йога-васиштхи', 4800, 1);
        $this->artisan('courses:ensure-long-term-tariffs', ['--apply' => true])->assertSuccessful();

        $quarterly = Tariff::query()->where('course_id', $course->id)->where('type', 'bundle')->where('end_block', 3)->firstOrFail();

        $topUser = User::factory()->create();
        $this->grantMembership($topUser, MembershipTier::Top);

        $this->assertEqualsWithDelta(14400.0, $quarterly->calculateFinalPriceForUser($topUser), 0.01);

        $this->actingAs($topUser)
            ->get('/k/'.$course->slug)
            ->assertOk()
            ->assertDontSee('data-testid="long-course-term-selector"', false);

        $this->actingAs($topUser)
            ->get(route('checkout.show', $quarterly))
            ->assertOk()
            ->assertDontSee('data-testid="checkout-term-selector"', false)
            ->assertDontSee('data-testid="checkout-membership-term-discount"', false)
            ->assertSee('14 400');
    }
}
