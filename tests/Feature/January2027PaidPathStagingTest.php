<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * H8805 — репетиция январского платного пути 2027 на существующих фикстурах и
 * чекауте: заявка (точный январский интент) → вход → заказ первого блока
 * 8 000 ₽ → расчёт → доступ. Плюс неэлигибельные контроли: неактивный тариф не
 * открывает чекаут, неоплаченный pending и депозит доступа не дают.
 *
 * Живого списания, публикации анонса и правки прав в этом тесте нет: Точка
 * замокана, вебхук-расчёт эмулируется переводом платежа в paid.
 *
 * Идентификаторы интента — docs/JANUARY_2027_INTAKE.md + config/upcoming_intakes.php
 * (курс grammatika-gasuns-2026, слаг заявки grammatika-sanskrita-jan2027,
 * старт 2027-01-16 09:00 Europe/Moscow) и database/seeders/GrammarGasuns2026Seeder.php
 * (блок = 8 000 ₽).
 */
class January2027PaidPathStagingTest extends TestCase
{
    use RefreshDatabase;

    private const COURSE_SLUG = 'grammatika-gasuns-2026';

    private const WAITLIST_SLUG = 'grammatika-sanskrita-jan2027';

    private const BLOCK_PRICE = 8000;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 12:00:00', 'Europe/Moscow'));
        config([
            'features.waitlist_voting' => true,
            'features.schedule_full_post' => true,
            'features.checkout_inactive_tariff_guard' => true,
        ]);
        // Точка не дёргается по-настоящему — отдаём фейковую платёжную ссылку.
        Http::fake([
            'enter.tochka.com/*' => Http::response([
                'Data' => [
                    'paymentLink' => 'https://pay.tochka.com/redirect/jan2027',
                    'paymentLinkId' => 'jan2027_tx_001',
                ],
            ], 200),
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function januaryCourse(): Course
    {
        $course = Course::factory()->create([
            'slug' => self::COURSE_SLUG,
            'title' => 'Грамматика санскрита с нуля — набор 2026',
        ]);
        $group = Group::create(['name' => 'Грамматика 2027 — суббота 09:00']);
        $course->groups()->attach($group->id);

        return $course;
    }

    private function blockTariff(Course $course, int $number, bool $active = true): Tariff
    {
        return Tariff::factory()->for($course)->block($number)->create([
            'price' => self::BLOCK_PRICE,
            'is_active' => $active,
        ]);
    }

    private function januaryItem(Course $course): CourseWaitlistItem
    {
        return CourseWaitlistItem::create([
            'slug' => self::WAITLIST_SLUG,
            'course_id' => $course->id,
            'course_title' => 'Грамматика санскрита с нуля',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 999,
            'kind' => 'other',
            'status' => CourseWaitlistItem::STATUS_COLLECTING,
            'is_listed' => true,
            'earliest_start_at' => '2027-01-16',
        ]);
    }

    public function test_chain_records_exact_intake_then_settles_first_block_into_access(): void
    {
        $course = $this->januaryCourse();
        $item = $this->januaryItem($course);
        $tariff = $this->blockTariff($course, 1);
        $applicant = User::factory()->create([
            'email' => 'january-applicant@example.com',
            'password' => Hash::make('example-password'),
        ]);

        // 1. Анонс показывает точную январскую заявку, а не общий лист ждуна.
        $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('16 января 2027')
            ->assertSee('По субботам в 09:00 (МСК, UTC+3)')
            ->assertSee('Подать заявку')
            ->assertSee('value="'.self::WAITLIST_SLUG.'"', false);

        // 2. Гость нажал «Подать заявку» — это pending intent, записи ещё нет.
        $this->post(route('shop.waitlist.vote'), ['slug' => $item->slug])->assertRedirect(route('login'));
        $this->assertDatabaseCount('waitlist_votes', 0);

        // 3. Вход тем же человеком дописывает заявку на точный интент.
        $this->post(route('login.post'), ['email' => $applicant->email, 'password' => 'example-password'])
            ->assertRedirect(route('shop.waitlist'));
        $this->assertDatabaseHas('waitlist_votes', [
            'course_waitlist_item_id' => $item->id,
            'user_id' => $applicant->id,
        ]);

        // 4. Заказ первого блока 8 000 ₽ уходит в Точку как pending (не списание).
        $this->actingAs($applicant->fresh())
            ->post(route('payment.create'), [
                'oferta_accepted' => '1',
                'pd_consent' => '1',
                'tariff_id' => $tariff->id,
            ])
            ->assertRedirect('https://pay.tochka.com/redirect/jan2027');

        $payment = Payment::where('user_id', $applicant->id)->firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertEquals(self::BLOCK_PRICE, (float) $payment->amount);
        $this->assertSame('block_1', $payment->tariff);
        $this->assertSame($course->id, $payment->course_id);
        Http::assertSentCount(1);

        // 5. До расчёта доступа нет — статус pending доступа не выдаёт.
        $this->assertFalse(
            $applicant->fresh()->courses()->where('courses.id', $course->id)->exists(),
            'Неоплаченный pending не должен записывать на курс.'
        );

        // 6. Расчёт (вебхук Точки) → доступ первого блока: запись на курс.
        $payment->update(['status' => 'paid']);
        $pivot = $applicant->fresh()->courses()->where('courses.id', $course->id)->first();
        $this->assertNotNull($pivot, 'Расчёт первого блока должен выдать доступ к курсу.');
        $this->assertSame('Записался', $pivot->pivot->status);
    }

    public function test_ineligible_second_block_and_deposit_grant_no_first_block_access(): void
    {
        $course = $this->januaryCourse();
        $inactiveBlockTwo = $this->blockTariff($course, 2, active: false);
        $student = User::factory()->create();

        // Неэлигибельный контроль 1: неактивный тариф не открывает чекаут.
        $this->actingAs($student)
            ->post(route('payment.create'), [
                'oferta_accepted' => '1',
                'pd_consent' => '1',
                'tariff_id' => $inactiveBlockTwo->id,
            ])
            ->assertNotFound();
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();

        // Неэлигибельный контроль 2: оплаченный депозит — бронь, а не доступ.
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);
        $this->assertFalse(
            $student->fresh()->courses()->where('courses.id', $course->id)->exists(),
            'Депозит не должен открывать первый блок.'
        );
    }

    public function test_january_campaign_link_persists_the_exact_intake_slug(): void
    {
        $link = config('tracked_links.links.'.self::WAITLIST_SLUG);

        $this->assertIsArray($link, 'Ключ /ga/ под январский интент должен существовать.');
        $this->assertSame(
            'https://t.me/samskrte_bot?start=wl_'.self::WAITLIST_SLUG,
            $link['destination']
        );
        $this->assertSame(self::WAITLIST_SLUG, $link['utm']['utm_content']);
        $this->assertSame('zhdun_waitlist_evergreen', $link['utm']['utm_campaign']);
        $this->assertSame('waitlist', $link['utm']['utm_term']);
    }
}
