<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Http\Controllers\Api\PublicWaitlistController;
use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\Tariff;
use App\Models\User;
use App\Services\CuratorNotifier;
use App\Services\Waitlist\ZhdunVoterNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class DigitalLiteracyWaitlistPriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_collecting_card_labels_the_existing_price_for_all_twelve_lessons_without_opening_checkout(): void
    {
        $item = $this->intake();
        $tariff = Tariff::factory()->for($item->course)->create([
            'type' => 'full',
            'price' => 25000,
            'is_active' => false,
        ]);

        $listing = $this->get(route('shop.waitlist'))->assertOk();
        $card = (new Crawler($listing->getContent()))->filter('#wl-tsifrovaya-gramotnost');
        $this->assertStringContainsString('25 000 ₽ за весь курс (12 занятий)', $card->text());
        $this->assertSame('Намерен участвовать', $card->filter('[data-waitlist-vote="tsifrovaya-gramotnost"]')->text());
        $this->assertStringNotContainsString('Войти, чтобы проголосовать', $card->text());
        $this->assertCount(0, $card->filter('a[href*="/checkout/"]'));

        $page = $this->get(route('shop.course.show', $item->course->slug))->assertOk();
        $details = new Crawler($page->getContent());
        $box = $details->filter('[data-testid="course-waitlist-box"]');
        $hero = $details->filter('[data-testid="course-hero-waitlist"]');
        $this->assertSame('25 000 ₽ за весь курс (12 занятий)', $hero->filter('[data-testid="course-hero-waitlist-full-course-price"]')->text());
        $this->assertSame('Войти, чтобы проголосовать', $hero->filter('[data-testid="waitlist-vote"]')->text());
        $this->assertStringContainsString('Голос будет учтён после входа.', $hero->text());
        $this->assertSame('25 000 ₽ за весь курс (12 занятий)', $box->filter('[data-testid="course-waitlist-full-course-price"]')->text());
        $this->assertStringContainsString('Голосование без оплаты.', $box->text());
        $this->assertStringContainsString('Голос будет учтён после входа.', $box->text());
        $this->assertSame(route('shop.waitlist.vote'), $box->filter('form[data-waitlist-submit="vote"]')->attr('action'));
        $this->assertSame('Войти, чтобы проголосовать', $box->filter('[data-testid="waitlist-vote"]')->text());
        $this->assertCount(0, $box->filter('[data-testid="waitlist-unvote"]'));
        $this->assertCount(0, $details->filter('a[href*="/checkout/"]'));
        $this->assertSame(CourseWaitlistItem::STATUS_COLLECTING, $item->fresh()->status);
        $this->assertFalse($tariff->fresh()->is_active);
        $this->get(route('checkout.show', $tariff))->assertNotFound();
        $this->assertDatabaseCount('payments', 0);

        $this->get(route('api.public.waitlist'))
            ->assertOk()
            ->assertJsonPath('data.0.price', 25000);
    }

    public function test_course_detail_hides_the_expired_lower_bound_without_inventing_a_start_date(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 12:00'));
        $item = $this->intake();
        $item->update(['earliest_start_at' => '2026-10-01']);
        $url = route('shop.course.show', $item->course->slug);

        $this->get($url)->assertOk()
            ->assertSee('Дата уточняется.')
            ->assertDontSee('Старт не раньше 01.10.2026.');
        $this->assertSame('2026-10-01', $item->fresh()->earliest_start_at->toDateString());

        $item->update(['earliest_start_at' => '2027-01-15']);
        $this->get($url)->assertOk()->assertSee('Старт не раньше 15.01.2027.');

        $item->update(['earliest_start_at' => '2026-10-01', 'planned_start_at' => '2027-01-15']);
        $this->get($url)->assertOk()
            ->assertSee('Дата уточняется.')
            ->assertDontSee('Старт не раньше 01.10.2026.')
            ->assertDontSee('15.01.2027');
        $this->assertSame('2027-01-15', $item->fresh()->planned_start_at->toDateString());

        config(['upcoming_intakes.cifrovaia-gramotnost' => [
            'title' => 'Тестовый набор',
            'meta_title' => 'Тестовый набор',
            'waitlist_slug' => $item->slug,
            'starts_at' => '2027-02-20 11:00',
            'timezone' => 'Europe/Moscow',
            'weekly_label' => 'Тестовое расписание',
        ]]);
        $details = new Crawler($this->get($url)->assertOk()->getContent());
        $this->assertStringContainsString(
            'Новая группа с 20 февраля 2027 года',
            $details->filter('[data-testid="upcoming-intake"]')->text(),
        );
        $box = $details->filter('[data-testid="course-waitlist-box"]')->text();
        $this->assertStringNotContainsString('Дата уточняется.', $box);
        $this->assertStringNotContainsString('01.10.2026', $box);
    }

    public function test_detail_date_remains_unscheduled_through_quorum_and_withdrawal(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 12:00'));
        $item = $this->intake();
        $item->update(['earliest_start_at' => '2026-10-01', 'min_payers' => 2]);
        $tariff = Tariff::factory()->for($item->course)->create([
            'type' => 'full',
            'price' => 25_000,
            'is_active' => false,
        ]);
        config(['features.waitlist_auto_payment' => true]);
        $this->mock(CuratorNotifier::class)->shouldReceive('waitlistPaymentOpened')->once();
        $this->mock(ZhdunVoterNotifier::class)->shouldReceive('notifyPaymentOpened')->once()->andReturn(null);

        $first = User::factory()->create();
        $second = User::factory()->create();
        $payload = ['slug' => $item->slug, 'regions' => ['course']];
        foreach ([
            [$first, 'vote', 1, false, CourseWaitlistItem::STATUS_COLLECTING],
            [$second, 'vote', 2, true, CourseWaitlistItem::STATUS_PAYMENT_OPEN],
            [$second, 'unvote', 1, false, CourseWaitlistItem::STATUS_PAYMENT_OPEN],
        ] as [$user, $action, $votes, $thresholdMet, $status]) {
            $response = $this->actingAs($user)
                ->postJson(route('shop.waitlist.'.$action), $payload)
                ->assertOk()
                ->assertJsonPath('votes', $votes)
                ->assertJsonPath('threshold_met', $thresholdMet);
            $box = (new Crawler($response->json('regions.course')))->text();
            $this->assertStringContainsString('Дата уточняется.', $box);
            $this->assertStringNotContainsString('01.10.2026', $box);
            $this->assertSame($status, $item->fresh()->status);
            $this->assertNull($item->fresh()->planned_start_at);
            $this->assertSame($status === CourseWaitlistItem::STATUS_PAYMENT_OPEN, $tariff->fresh()->is_active);
            $this->assertSame(25_000, (int) $tariff->fresh()->price);
        }

        $this->assertSame('2026-10-01', $item->fresh()->earliest_start_at->toDateString());
        $this->assertDatabaseCount('waitlist_votes', 1);
        $this->assertDatabaseCount('tariffs', 1);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_guest_submission_keeps_the_existing_login_path_and_does_not_count_a_vote(): void
    {
        $item = $this->intake();
        $payload = ['slug' => $item->slug, 'slot_preference' => 'evening'];

        $this->postJson(route('shop.waitlist.vote'), $payload + ['regions' => ['course']])
            ->assertUnauthorized()
            ->assertJsonPath('error', 'auth_required')
            ->assertSessionHas(PublicWaitlistController::PENDING_VOTE_SESSION_KEY, $payload);
        $this->post(route('shop.waitlist.vote'), $payload)
            ->assertRedirect(route('login'))
            ->assertSessionHas(PublicWaitlistController::PENDING_VOTE_SESSION_KEY, $payload);

        $this->assertDatabaseCount('waitlist_votes', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_course_fragment_keeps_copy_after_a_vote_and_its_withdrawal_in_local_fixtures(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 12:00'));
        $item = $this->intake();
        $item->update(['earliest_start_at' => '2026-10-01']);
        $this->actingAs(User::factory()->create());
        $page = $this->get(route('shop.course.show', $item->course->slug))->assertOk();
        $details = new Crawler($page->getContent());
        foreach (['course-waitlist-box', 'course-hero-waitlist'] as $region) {
            $regionBox = $details->filter('[data-testid="'.$region.'"]');
            $this->assertSame('Хочу в группу, без оплаты', $regionBox->filter('[data-testid="waitlist-vote"]')->text());
            $this->assertStringNotContainsString('Голос будет учтён после входа.', $regionBox->text());
        }

        foreach (['vote' => true, 'unvote' => false] as $action => $voted) {
            $fragments = $this->postJson(route('shop.waitlist.'.$action), [
                'slug' => $item->slug,
                'regions' => ['course', 'hero'],
            ])->assertOk()
                ->assertJsonPath('voted', $voted)
                ->assertJsonPath('votes', $voted ? 1 : 0)
                ->json('regions');

            foreach (['course' => 'course-waitlist', 'hero' => 'course-hero-waitlist'] as $region => $fieldPrefix) {
                $box = new Crawler($fragments[$region]);
                $this->assertSame('25 000 ₽ за весь курс (12 занятий)', $box->filter('[data-testid="'.$fieldPrefix.'-full-course-price"]')->text());
                if ($region === 'course') {
                    $this->assertStringContainsString('Дата уточняется.', $box->text());
                    $this->assertStringNotContainsString('01.10.2026', $box->text());
                }
                $this->assertCount(0, $box->filter('a[href*="/checkout/"]'));
                if ($voted) {
                    $this->assertCount(0, $box->filter('[data-testid="waitlist-vote"]'));
                    $this->assertSame('Отозвать голос', $box->filter('[data-testid="waitlist-unvote"]')->attr('title'));
                    $this->assertSame(route('shop.waitlist.unvote'), $box->filter('form[data-waitlist-submit="unvote"]')->attr('action'));
                } else {
                    $this->assertCount(0, $box->filter('[data-testid="waitlist-unvote"]'));
                    $this->assertSame('Хочу в группу, без оплаты', $box->filter('[data-testid="waitlist-vote"]')->text());
                }
            }
        }

        $this->assertSame(CourseWaitlistItem::STATUS_COLLECTING, $item->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_native_forms_keep_their_post_redirects_for_a_signed_in_user(): void
    {
        $item = $this->intake();
        $this->actingAs(User::factory()->create());
        $url = route('shop.course.show', $item->course->slug);
        $payload = ['slug' => $item->slug];

        $this->from($url)->post(route('shop.waitlist.vote'), $payload)->assertRedirect($url);
        $this->assertDatabaseCount('waitlist_votes', 1);
        $this->get($url)->assertOk()->assertSee('Отозвать голос');

        $this->from($url)->post(route('shop.waitlist.unvote'), $payload)->assertRedirect($url);
        $this->assertDatabaseCount('waitlist_votes', 0);
        $this->get($url)->assertOk()->assertSee('Хочу в группу, без оплаты');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_full_course_label_does_not_follow_a_different_price_or_lesson_count(): void
    {
        $item = $this->intake();
        $item->update(['block_price_rub' => 10000]);

        $this->get(route('shop.waitlist'))->assertOk()
            ->assertSee('10 000 ₽')
            ->assertDontSee('за весь курс (12 занятий)');
        $url = route('shop.course.show', $item->course->slug);
        $this->get($url)->assertOk()
            ->assertDontSee('data-testid="course-waitlist-full-course-price"', false);

        $item->update(['block_price_rub' => 25000]);
        $item->course->update(['lessons_count' => 16]);

        $this->get(route('shop.waitlist'))->assertOk()
            ->assertSee('25 000 ₽')
            ->assertDontSee('за весь курс (12 занятий)');
        $this->get($url)->assertOk()
            ->assertDontSee('data-testid="course-waitlist-full-course-price"', false);
    }

    public function test_same_price_for_an_unrelated_waitlist_item_is_not_relabelled(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 12:00'));
        $item = $this->intake();
        $item->update(['slug' => 'other-course', 'earliest_start_at' => '2026-10-01']);

        $this->get(route('shop.waitlist'))->assertOk()
            ->assertSee('25 000 ₽')
            ->assertDontSee('за весь курс (12 занятий)');
        $this->get(route('shop.course.show', $item->course->slug))->assertOk()
            ->assertSee('Старт не раньше 01.10.2026.')
            ->assertSee('Намерен участвовать')
            ->assertDontSee('Войти, чтобы проголосовать')
            ->assertDontSee('Хочу в группу, без оплаты')
            ->assertDontSee('data-testid="course-waitlist-full-course-price"', false)
            ->assertDontSee('data-testid="course-hero-waitlist-full-course-price"', false);
    }

    private function intake(): CourseWaitlistItem
    {
        config(['features.waitlist_voting' => true]);

        $course = Course::factory()->create([
            'slug' => 'cifrovaia-gramotnost',
            'title' => 'Цифровая грамотность',
            'lessons_count' => 12,
            'is_visible' => true,
        ]);

        return CourseWaitlistItem::query()->create([
            'slug' => 'tsifrovaya-gramotnost',
            'course_title' => 'Цифровая грамотность',
            'teacher_name' => 'Преподаватель',
            'course_id' => $course->id,
            'block_price_rub' => 25000,
        ]);
    }
}
