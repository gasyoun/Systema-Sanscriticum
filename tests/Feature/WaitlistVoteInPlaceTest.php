<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Голос ждуна без перезагрузки страницы (MG 14-12-2026: «после нажатия на
 * «Намерен участвовать» не нужна перерисовка всей страницы, только кнопки»).
 *
 * Контракт:
 *  - каждый блок ждуна помечен data-waitlist-region + data-waitlist-slug —
 *    это ровно тот кусок страницы, который меняется от голоса;
 *  - форма помечена data-waitlist-submit, submit перехватывается один раз
 *    (делегирование на document), поэтому подменённый блок работает без
 *    перевешивания обработчиков;
 *  - JSON-ответ голосования несёт готовые фрагменты блоков (regions) и
 *    подписи прогресса (progress) — разметку и словарь считает сервер;
 *  - старый путь без JS (POST формы → редирект назад) не тронут.
 */
class WaitlistVoteInPlaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['features.waitlist_voting' => true]);
    }

    private function item(int $minPayers = 8, string $status = CourseWaitlistItem::STATUS_COLLECTING): CourseWaitlistItem
    {
        return CourseWaitlistItem::create([
            'slug' => 'in-place-zhdun',
            'course_id' => Course::factory()->create()->id,
            'course_title' => 'Философия санкхьи',
            'teacher_name' => 'Леонов Максим Владимирович',
            'min_payers' => $minPayers,
            'kind' => 'other',
            'status' => $status,
            'earliest_start_at' => '2026-11-01',
        ]);
    }

    private function votesFor(CourseWaitlistItem $item, int $count, int $offset = 0): void
    {
        foreach (User::factory()->count($count)->create() as $voter) {
            $item->votes()->create(['user_id' => $voter->id + $offset]);
        }
    }

    public function test_catalog_card_marks_the_redraw_region_and_delegated_submit(): void
    {
        $this->votesFor($this->item(), 3);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('data-waitlist-region="card"', false)
            ->assertSee('data-waitlist-slug="in-place-zhdun"', false)
            ->assertSee('data-waitlist-submit="vote"', false)
            // Один делегированный обработчик на страницу, а не обработчик на кнопку:
            // подменённый блок работает без перевешивания.
            ->assertSee('__waitlistVoteBound', false)
            ->assertSee("document.addEventListener('submit'", false);
    }

    public function test_course_page_regions_are_hero_and_box(): void
    {
        $item = $this->item();

        $this->get(route('shop.course.show', $item->course->slug))
            ->assertOk()
            ->assertSee('data-waitlist-region="hero"', false)
            ->assertSee('data-waitlist-region="course"', false);
    }

    public function test_zhdun_row_is_a_redraw_region_without_full_reload(): void
    {
        $this->item();

        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('data-waitlist-region="showcase"', false)
            // Старый обработчик голоса перезагружал страницу целиком; теперь его
            // нет — блок подменяется фрагментом с сервера.
            ->assertDontSee('function waitlistVote', false);
    }

    public function test_vote_json_returns_fresh_regions_and_progress(): void
    {
        $item = $this->item(minPayers: 10);
        $this->votesFor($item, 3);

        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->postJson(route('shop.waitlist.vote'), [
                'slug' => 'in-place-zhdun',
                'slot_preference' => 'evening',
                'regions' => ['card', 'course', 'hero'],
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'voted' => true,
                'votes' => 4,
                'min_payers' => 10,
                'threshold_met' => false,
            ]);

        // Фрагменты блоков — серверная разметка в состоянии «Голос учтен»:
        // подпись прогресса, пожелание времени и кнопка отзыва голоса.
        $card = (string) $response->json('regions.card');
        $this->assertStringContainsString('data-waitlist-state="voted"', $card);
        $this->assertStringContainsString('4 из 10 голосов', $card);
        $this->assertStringContainsString('Голос учтен', $card);
        $this->assertStringContainsString('Вечером', $card);
        $this->assertStringContainsString('data-waitlist-submit="unvote"', $card);
        $this->assertStringNotContainsString('Намерен участвовать', $card);

        // Запрошенные блоки — только они; остальные не рендерим зря.
        $this->assertNull($response->json('regions.showcase'));
    }

    public function test_unvote_json_returns_vote_state_again(): void
    {
        $item = $this->item();
        $user = User::factory()->create();
        $item->votes()->create(['user_id' => $user->id, 'slot_preference' => 'morning']);

        $response = $this->actingAs($user)
            ->postJson(route('shop.waitlist.unvote'), [
                'slug' => 'in-place-zhdun',
                'regions' => ['card'],
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'voted' => false, 'votes' => 0]);

        $card = (string) $response->json('regions.card');
        $this->assertStringContainsString('data-waitlist-state="vote"', $card);
        $this->assertStringContainsString('0 из 8 голосов', $card);
        $this->assertStringContainsString('Намерен участвовать', $card);
        $this->assertStringNotContainsString('Голос учтен', $card);
    }

    public function test_regions_parameter_is_validated(): void
    {
        $this->item();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('shop.waitlist.vote'), [
                'slug' => 'in-place-zhdun',
                'regions' => ['unknown-region'],
            ])
            ->assertStatus(422);
    }

    /**
     * MG 14-12-2026: «считай любое время как отдельный вариант». В селекте
     * «Когда удобно?» появился вариант `any` → «Любое время»; это осознанный
     * выбор, а не отсутствие пожелания (null = пропустил/не указал).
     */
    public function test_any_time_is_a_separate_slot_option(): void
    {
        $item = $this->item();
        $user = User::factory()->create();

        // Вариант есть в форме голоса (карточка каталога, страница курса, ждун).
        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('<option value="any">Любое время</option>', false);

        $response = $this->actingAs($user)
            ->postJson(route('shop.waitlist.vote'), [
                'slug' => 'in-place-zhdun',
                'slot_preference' => 'any',
                'regions' => ['card'],
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'voted' => true]);

        $this->assertDatabaseHas('waitlist_votes', [
            'course_waitlist_item_id' => $item->getKey(),
            'user_id' => $user->id,
            'slot_preference' => 'any',
        ]);
        // Кнопка отзыва показывает выбранный вариант — тот же словарь, что в
        // селекте и у куратора.
        $this->assertStringContainsString('Голос учтен · Любое время', (string) $response->json('regions.card'));

        // А «пропустил» (null) остаётся отличным от «Любое время»: повторный
        // голос без пожелания обнуляет выбор.
        $this->actingAs($user)
            ->postJson(route('shop.waitlist.vote'), ['slug' => 'in-place-zhdun'])
            ->assertOk();
        $this->assertDatabaseHas('waitlist_votes', [
            'course_waitlist_item_id' => $item->getKey(),
            'user_id' => $user->id,
            'slot_preference' => null,
        ]);
    }

    /**
     * Рулинг MG 26-10-2026: staff/owner голоса не считаются нигде. Карточка
     * каталога раньше шла через withCount('votes') и показывала голос staff —
     * из-за этого подпись прогресса после голоса расходилась с числом в ответе.
     */
    public function test_catalog_card_counts_only_student_votes(): void
    {
        $item = $this->item();
        $this->votesFor($item, 3);
        $staff = User::factory()->create();
        config(['internal_accounts.user_ids' => [$staff->id]]);
        $item->votes()->create(['user_id' => $staff->id]);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('3 из 8 голосов')
            ->assertDontSee('4 из 8 голосов');
    }

    public function test_metrika_goal_is_client_side_on_the_fetch_path(): void
    {
        $item = $this->item();
        $user = User::factory()->create();

        // Кнопка несёт имя цели: fetch-путь стреляет ею из JS.
        $this->get(route('shop.course.show', $item->course->slug))
            ->assertOk()
            ->assertSee('data-waitlist-goal="waitlist_join"', false);

        // И сервер НЕ ставит флеш на JSON-путь: страница не перезагружается,
        // флеш всплыл бы на следующей чужой загрузке.
        $this->actingAs($user)
            ->postJson(route('shop.waitlist.vote'), ['slug' => 'in-place-zhdun'])
            ->assertOk();

        $this->assertNull(session('metrika_goal'));
        $this->assertNull(session('waitlist_voted'));
    }
}
