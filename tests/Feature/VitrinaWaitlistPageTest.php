<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseDesignAsset;
use App\Models\CourseWaitlistItem;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * H3834 + follow-up (01-09-2026): витрина /online/zhdun — сезонные секции
 * (ОСЕНЬ 2026 / НАЧАЛО 2027 / …, строки без даты — «дата уточняется»),
 * голоса скрыты кроме «осталось доголосовать ≤ 4», ссылка на преподавателя —
 * фильтр каталога, курс — ссылка на карточку; голосование — POST
 * /online/zhdun/vote в web-группе (сессия работает, гость → 401).
 */
class VitrinaWaitlistPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_voted_user_sees_retract_button_and_can_unvote(): void
    {
        config(['features.waitlist_voting' => true]);
        $item = CourseWaitlistItem::create([
            'slug' => 'zhdun-voted',
            'course_title' => 'Вишнусахасранама',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 10,
            'kind' => 'other',
            'earliest_start_at' => '2027-10-01',
        ]);
        $user = User::factory()->create();
        $item->votes()->create(['user_id' => $user->id]);

        $resp = $this->actingAs($user)->get(route('shop.waitlist'));
        $resp->assertOk();
        // Кнопка-отзыв: «Голос учтён» теперь кликабельна.
        $resp->assertSee('data-waitlist-unvote="zhdun-voted"', false);
        $resp->assertSee('Отозвать голос');
        $resp->assertDontSee('data-waitlist-vote="zhdun-voted"');
        // 1 голос из 10 — счётчик скрыт.
        $resp->assertDontSee('Осталось доголосовать');

        // Отзыв голоса: голос удалён, идемпотентно.
        $this->actingAs($user)
            ->postJson(route('shop.waitlist.unvote'), ['slug' => 'zhdun-voted'])
            ->assertOk()
            ->assertJson(['ok' => true, 'votes' => 0]);
        $this->assertDatabaseMissing('waitlist_votes', [
            'course_waitlist_item_id' => $item->getKey(),
            'user_id' => $user->id,
        ]);
        $this->actingAs($user)
            ->postJson(route('shop.waitlist.unvote'), ['slug' => 'zhdun-voted'])
            ->assertJson(['ok' => true, 'votes' => 0]);

        // После отзыва кнопка «Намерен участвовать» вернулась.
        $this->actingAs($user)->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('data-waitlist-vote="zhdun-voted"', false)
            ->assertDontSee('data-waitlist-unvote="zhdun-voted"');
    }

    /** H4206: на витрине голос с пожеланием подписывается («Голос учтён · Вечером»). */
    public function test_voted_user_sees_slot_preference_label(): void
    {
        config(['features.waitlist_voting' => true]);
        $item = CourseWaitlistItem::create([
            'slug' => 'zhdun-pref',
            'course_title' => 'Гитартхасанграха Абхинавагупты',
            'teacher_name' => 'Эдгар Лейтан',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2026-09-15',
        ]);
        $user = User::factory()->create();

        // До голоса — селект пожелания.
        $this->actingAs($user)->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('data-waitlist-pref="zhdun-pref"', false);

        $item->votes()->create(['user_id' => $user->id, 'slot_preference' => 'evening']);

        $this->actingAs($user)->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('Вечером')
            ->assertDontSee('data-waitlist-pref="zhdun-pref"', false);
    }

    public function test_guest_unvote_is_401(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-unvote-guest',
            'course_title' => 'Курс для гостя',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
        ]);

        $this->postJson(route('shop.waitlist.unvote'), ['slug' => 'zhdun-unvote-guest'])
            ->assertStatus(401);
    }

    public function test_unbound_course_title_does_not_send_guest_to_catalog_search(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-unbound-title',
            'course_title' => 'Мегхадута Калидасы',
            'teacher_name' => 'Костина Екатерина Александровна',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2027-10-15',
        ]);

        // Без публичной страницы заголовок остаётся на карточке голосования.
        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertDontSee('/online/poisk/Мегхадута-Калидасы', false)
            ->assertSee('href="#wl-zhdun-unbound-title"', false)
            ->assertSee('data-waitlist-vote="zhdun-unbound-title"', false);
    }

    public function test_teacher_links_use_natural_name_and_short_facet_resolves(): void
    {
        config(['features.waitlist_voting' => true]);
        // teacher_name в waitlist — короткая форма; в teachers — полное ФИО.
        Teacher::create(['name' => 'Костина Екатерина Александровна']);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-hindi-teacher',
            'course_title' => 'Начальный хинди (гр. 6)',
            'teacher_name' => 'Екатерина Костина',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2027-09-15',
        ]);

        // Витрина: ссылка в естественном порядке имени, как пишет MG.
        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('/online/prepodavatel/Екатерина-Костина', false)
            ->assertDontSee('Костина-Екатерина-Александровна');

        // Фильтр каталога: короткая форма → 200, не 404.
        $this->get('/online/prepodavatel/Екатерина-Костина')->assertOk();
        // Полное ФИО и перестановка слов тоже работают.
        $this->get('/online/prepodavatel/Костина-Екатерина-Александровна')->assertOk();
        $this->get('/online/prepodavatel/Костина-Екатерина')->assertOk();
        // Несуществующий преподаватель — 404 как раньше.
        $this->get('/online/prepodavatel/Никто-Незвонил')->assertNotFound();
    }

    public function test_flag_off_aborts_404(): void
    {
        config(['features.waitlist_voting' => false]);

        $this->get(route('shop.waitlist'))->assertNotFound();
    }

    public function test_flag_on_renders_season_sections_and_vote_state(): void
    {
        config(['features.waitlist_voting' => true]);
        Teacher::create(['name' => 'Гасунс Марцис Юрьевич']);
        $item = CourseWaitlistItem::create([
            'slug' => 'zhdun-bueler',
            'course_title' => 'Руководство по Бюлеру',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'slot' => 'пн 18:00',
            'min_payers' => 10,
            'block_price_rub' => 8000,
            'kind' => 'grammar',
            'earliest_start_at' => '2027-10-01',
        ]);
        $other = User::factory()->create();
        $item->votes()->create(['user_id' => $other->id]);

        $resp = $this->get(route('shop.waitlist'));
        $resp->assertOk();
        $resp->assertSee('Список ожидания');
        $resp->assertSee('Руководство по Бюлеру');
        $resp->assertSee('ОСЕНЬ 2027');
        $resp->assertSee('Гасунс Марцис Юрьевич');
        // Ссылка на преподавателя — естественный порядок имени из waitlist-строки.
        $resp->assertSee('/online/prepodavatel/Гасунс-Марцис-Юрьевич', false);
        $resp->assertSee('пн 18:00');
        $resp->assertSee('не раньше 01.10.2027');
        $resp->assertSee('8 000 ₽');
        $resp->assertSee('Намерен участвовать');

        // Голоса скрыты: до кворума далеко (9 осталось), счётчика нет.
        $resp->assertDontSee('Голосов:');
        $resp->assertDontSee('Осталось доголосовать');
    }

    public function test_remaining_shown_only_when_four_or_fewer_left(): void
    {
        config(['features.waitlist_voting' => true]);
        $item = CourseWaitlistItem::create([
            'slug' => 'zhdun-nale',
            'course_title' => 'Сказание о Нале',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2027-10-01',
        ]);
        // 5 голосов: осталось 3 (≤ 4) — счётчик виден.
        foreach (range(1, 5) as $i) {
            $item->votes()->create(['user_id' => User::factory()->create()->id]);
        }

        $this->get(route('shop.waitlist'))
            ->assertOk()
            // Подпись прогресса — одна на все поверхности (CourseWaitlistItem::progressLabel),
            // поэтому в разметке это готовый текст, а не <span data-waitlist-count>.
            ->assertSee('Осталось доголосовать: 3');

        // 8 голосов: порог достигнут — строка уходит с витрины целиком
        // (MG 28-10-2026: «как только порог достигается, снимать»).
        // «Кворум набран» остаётся только на карточке курса (/k/{slug}).
        foreach (range(6, 8) as $i) {
            $item->votes()->create(['user_id' => User::factory()->create()->id]);
        }

        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertDontSee('Сказание о Нале')
            ->assertDontSee('Кворум набран')
            ->assertDontSee('Осталось доголосовать');
    }

    public function test_voted_user_sees_confirmation_without_button(): void
    {
        config(['features.waitlist_voting' => true]);
        $item = CourseWaitlistItem::create([
            'slug' => 'zhdun-voted',
            'course_title' => 'Вишнусахасранама',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 10,
            'kind' => 'other',
            'earliest_start_at' => '2027-10-01',
        ]);
        $user = User::factory()->create();
        $item->votes()->create(['user_id' => $user->id]);

        $resp = $this->actingAs($user)->get(route('shop.waitlist'));
        $resp->assertOk();
        $resp->assertSee('Голос учтен');
        $resp->assertDontSee('data-waitlist-vote="zhdun-voted"');
        // 1 голос из 10 — счётчик скрыт.
        $resp->assertDontSee('Осталось доголосовать');
    }

    public function test_undated_rows_land_in_dated_tbd_section_last(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-undated',
            'course_title' => 'Йога и тантра',
            'teacher_name' => 'Пахомов Сергей Владимирович',
            'min_payers' => 8,
            'kind' => 'other',
        ]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-autumn26',
            'course_title' => 'Цифровая грамотность',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 10,
            'kind' => 'other',
            'earliest_start_at' => '2026-10-01',
        ]);

        $html = $this->get(route('shop.waitlist'))->assertOk()->getContent();
        $autumnPos = mb_strpos($html, 'ОСЕНЬ 2026');
        $tbdPos = mb_strpos($html, 'дата уточняется');

        $this->assertNotFalse($autumnPos);
        $this->assertNotFalse($tbdPos);
        $this->assertLessThan($tbdPos, $autumnPos);
        $this->assertStringContainsString('Йога и тантра', $html);
    }

    public function test_january_rows_sort_between_autumn_and_spring(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-spring27',
            'course_title' => 'Весенний курс',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
            'season' => '2027-spring',
        ]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-jan27',
            'course_title' => 'Январский курс',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2027-01-10',
        ]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-autumn26b',
            'course_title' => 'Осенний курс 2026',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2026-09-20',
        ]);

        $html = $this->get(route('shop.waitlist'))->assertOk()->getContent();
        $autumn26 = mb_strpos($html, 'ОСЕНЬ 2026');
        $jan27 = mb_strpos($html, 'НАЧАЛО 2027');
        $spring27 = mb_strpos($html, 'ВЕСНА 2027');

        $this->assertLessThan($jan27, $autumn26);
        $this->assertLessThan($spring27, $jan27);
    }

    public function test_authenticated_user_can_vote_via_web_route(): void
    {
        config(['features.waitlist_voting' => true]);
        $item = CourseWaitlistItem::create([
            'slug' => 'zhdun-vote-web',
            'course_title' => 'Начальный санскрит',
            'teacher_name' => 'Трефилова Елена Вячеславовна',
            'min_payers' => 8,
            'kind' => 'grammar',
            'earliest_start_at' => '2026-10-01',
        ]);
        $user = User::factory()->create();

        // Web-маршрут: сессия + CSRF, как на витрине.
        $resp = $this->actingAs($user)
            ->postJson(route('shop.waitlist.vote'), ['slug' => 'zhdun-vote-web']);
        $resp->assertOk()->assertJson(['ok' => true, 'votes' => 1]);
        $this->assertDatabaseHas('waitlist_votes', [
            'course_waitlist_item_id' => $item->getKey(),
            'user_id' => $user->id,
        ]);

        // Повторный голос не дублирует.
        $this->actingAs($user)
            ->postJson(route('shop.waitlist.vote'), ['slug' => 'zhdun-vote-web'])
            ->assertJson(['ok' => true, 'votes' => 1]);
        $this->assertDatabaseCount('waitlist_votes', 1);
    }

    public function test_guest_vote_via_web_route_is_401(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-guest',
            'course_title' => 'Курс для гостя',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
        ]);

        $this->postJson(route('shop.waitlist.vote'), ['slug' => 'zhdun-guest'])
            ->assertStatus(401);

        // Страница рендерится гостю с кнопкой.
        $this->get(route('shop.waitlist'))->assertOk()->assertSee('Намерен участвовать');
    }

    public function test_legacy_api_vote_route_still_works_for_guest_401(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-api-guest',
            'course_title' => 'Курс для гостя API',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
        ]);

        $this->postJson('/api/public/waitlist/vote', ['slug' => 'zhdun-api-guest'])
            ->assertStatus(401);
    }

    public function test_scheduled_and_closed_hidden(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-sched',
            'course_title' => 'Уже запланировано',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => 'scheduled',
        ]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-closed',
            'course_title' => 'Закрытый набор',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => 'closed',
        ]);

        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertDontSee('Уже запланировано')
            ->assertDontSee('Закрытый набор');
    }

    public function test_course_link_on_title_when_bound_and_payment_open_link(): void
    {
        config(['features.waitlist_voting' => true]);
        $course = Course::factory()->create(['is_visible' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-open',
            'course_title' => 'Открытый набор',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
            'status' => 'payment_open',
            'course_id' => $course->id,
        ]);

        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('Открыта оплата — к курсу')
            ->assertSee(route('shop.course.show', $course->slug), false);
    }

    public function test_chip_on_catalog_hidden_when_flag_off(): void
    {
        config(['features.waitlist_voting' => false]);

        $this->get(route('shop.index'))->assertOk()->assertDontSee('/online/zhdun');
    }

    public function test_chip_on_catalog_visible_when_flag_on(): void
    {
        config(['features.waitlist_voting' => true]);

        $this->get(route('shop.index'))->assertOk()->assertSee(route('shop.waitlist'), false);
    }

    /**
     * MG 24-09-2026: день недели и время уже известны (пн 18:00, сб 17:00, …)
     * — селект «Когда удобно?» не предлагаем, время решено; кнопка голоса
     * остаётся. Слот неизвестен — селект на месте, как раньше (H4206).
     */
    public function test_fixed_slot_hides_when_convenient_select_on_vitrina(): void
    {
        config(['features.waitlist_voting' => true]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-fixed-slot',
            'course_title' => 'Философия санкхьи',
            'teacher_name' => 'Максим Леонов',
            'slot' => 'пн 18:00',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2026-09-01',
        ]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-open-slot',
            'course_title' => 'Начальный бенгальский',
            'teacher_name' => 'Екатерина Костина',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2027-09-15',
        ]);

        $resp = $this->get(route('shop.waitlist'));
        $resp->assertOk();

        // Известный слот: селекта нет, голосовать можно.
        $resp->assertDontSee('data-waitlist-pref="zhdun-fixed-slot"', false);
        $resp->assertSee('data-waitlist-vote="zhdun-fixed-slot"', false);
        // Неизвестный слот: селект по-прежнему есть.
        $resp->assertSee('data-waitlist-pref="zhdun-open-slot"', false);
    }

    /**
     * MG 24-09-2026 — то же правило на карточке ждуна в кабинете (H3815):
     * слот известен → «Когда удобно?» не спрашиваем.
     */
    public function test_fixed_slot_hides_when_convenient_select_in_cabinet_card(): void
    {
        config(['features.waitlist_voting' => true]);
        $user = User::factory()->create();

        CourseWaitlistItem::create([
            'slug' => 'zhdun-cab-fixed',
            'course_title' => 'Индийский эпос: «Махабхарата» и «Рамаяна»',
            'teacher_name' => 'Максим Леонов',
            'slot' => 'пн 18:00',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2026-09-01',
        ]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-cab-open',
            'course_title' => 'Индийское кино',
            'teacher_name' => 'Екатерина Костина',
            'min_payers' => 8,
            'kind' => 'other',
            'earliest_start_at' => '2027-10-15',
        ]);

        $items = CourseWaitlistItem::query()
            ->withCount(['votes', 'votes as voted_by_me' => fn ($q) => $q->where('user_id', $user->id)])
            ->orderBy('id')
            ->get();

        $html = view('student.partials.waitlist-card', [
            'waitlistItems' => $items,
            'waitlistMyPrefs' => [],
        ])->render();

        $this->assertStringNotContainsString('data-waitlist-pref="zhdun-cab-fixed"', $html);
        $this->assertStringContainsString('data-waitlist-vote="zhdun-cab-fixed"', $html);
        $this->assertStringContainsString('data-waitlist-pref="zhdun-cab-open"', $html);
    }

    /**
     * H5475 (MG 24-09-2026): шапка ждуна — итоги «под вопросом» и «уже идут»
     * с точными ссылками на идущие курсы. «Уже идут» — только
     * живые live-курсы с расписанием underway (группа началась и не кончилась);
     * будущий набор и запись («в записи») в итог не попадают.
     * MG 24-09-2026 (numbered lists): обе колонки шапки — нумерованные <ol>.
     */
    public function test_zhdun_header_shows_waitlist_totals_and_running_course_links(): void
    {
        config(['features.waitlist_voting' => true]);
        $this->travelTo(now()->setDate(2030, 2, 6)->setTime(12, 0));

        // Ждун: 3 строки, 2 уникальных преподавателя (Гасунс назван дважды).
        foreach ([
            ['zhdun-head-a', 'Курс А', 'Марцис Гасунс'],
            ['zhdun-head-b', 'Курс Б', 'Екатерина Костина'],
            ['zhdun-head-c', 'Курс В', 'Марцис Гасунс'],
        ] as [$slug, $title, $teacherName]) {
            CourseWaitlistItem::create([
                'slug' => $slug,
                'course_title' => $title,
                'teacher_name' => $teacherName,
                'min_payers' => 10,
                'kind' => 'other',
                'earliest_start_at' => '2026-10-01',
            ]);
        }

        $teacher = Teacher::create(['name' => 'Гасунс Марцис Юрьевич']);

        // Идущий live-курс: занятие прошло + занятие впереди (underway).
        $running = Course::factory()->live()->create([
            'title' => 'Синтаксис санскрита',
            'slug' => 'zhdun-running-course',
            'teacher_id' => $teacher->id,
        ]);
        Schedule::create(['title' => 'Прошло', 'course_id' => $running->id, 'start' => now()->subDay()]);
        Schedule::create(['title' => 'Впереди', 'course_id' => $running->id, 'start' => now()->addDay()]);

        // Второй идущий курс того же преподавателя.
        $running2 = Course::factory()->live()->create([
            'title' => 'Грамматика по Кочергиной гр.99',
            'slug' => 'zhdun-running-course-2',
            'teacher_id' => $teacher->id,
        ]);
        Schedule::create(['title' => 'Прошло', 'course_id' => $running2->id, 'start' => now()->subDays(2)]);
        Schedule::create(['title' => 'Впереди', 'course_id' => $running2->id, 'start' => now()->addDays(2)]);

        // Будущий live-набор — занятий ещё не было, в «уже идут» не попадает.
        $future = Course::factory()->live()->create([
            'title' => 'Набор будущего',
            'slug' => 'zhdun-future-course',
            'teacher_id' => $teacher->id,
        ]);
        Schedule::create(['title' => 'Скоро', 'course_id' => $future->id, 'start' => now()->addMonth()]);

        // Запись («в записи») с расписанием — в «уже идут» тоже не попадает.
        $recorded = Course::factory()->create([
            'title' => 'Запись курса',
            'slug' => 'zhdun-recorded-course',
            'format' => 'recorded',
            'teacher_id' => $teacher->id,
        ]);
        Schedule::create(['title' => 'Прошло', 'course_id' => $recorded->id, 'start' => now()->subDay()]);
        Schedule::create(['title' => 'Впереди', 'course_id' => $recorded->id, 'start' => now()->addDay()]);

        $resp = $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('Под вопросом (ждун)')
            ->assertSee('>Уже идут</p>', false)
            ->assertDontSee('Уже идут осенью 2026')
            // Итоги ждуна: 3 строки, 2 преподавателя.
            ->assertSee('3 курса · 2 преподавателя')
            // Итоги «уже идут»: 2 курса у 1 преподавателя.
            ->assertSee('2 курса · 1 преподаватель')
            ->assertSee('записи помогают догнать')
            // Точные ссылки — только на идущие курсы; набор и запись не попадают.
            ->assertSee(route('shop.course.show', $running->slug), false)
            ->assertSee(route('shop.course.show', $running2->slug), false)
            ->assertDontSee(route('shop.course.show', $future->slug), false)
            ->assertDontSee(route('shop.course.show', $recorded->slug), false);

        // MG 24-09-2026: обе колонки шапки — нумерованные списки (<ol>), а не
        // строки-ссылки вперемешку: слева ждун, справа «уже идут».
        $html = (string) $resp->getContent();
        $this->assertGreaterThanOrEqual(
            2,
            substr_count($html, 'list-decimal list-inside space-y-1'),
            'шапка: обе колонки (ждун и уже идут) — нумерованные списки'
        );
        $this->assertStringContainsString('<li>', $html, 'нумерованный список рендерит <li>');

        $this->travelBack();
    }

    /**
     * Обложка на карточке ждуна — та же плашка, что на витрине каталога:
     * сданный дизайном баннер 4:3 главнее, фолбэк — image_path привязанного
     * курса; у строки без привязанного курса миниатюры нет.
     */
    public function test_bound_course_cover_renders_with_badge_priority(): void
    {
        config(['features.waitlist_voting' => true]);
        Storage::fake('public');

        $course = Course::factory()->create([
            'is_visible' => true,
            'image_path' => 'covers/zhdun-legacy.jpg',
        ]);
        Storage::disk('public')->put('covers/zhdun-legacy.jpg', 'legacy');
        CourseWaitlistItem::create([
            'slug' => 'zhdun-cover-legacy',
            'course_title' => 'Сказание о Нале',
            'teacher_name' => 'Гасунс Марцис Юрьевич',
            'min_payers' => 8,
            'kind' => 'other',
            'course_id' => $course->id,
        ]);
        CourseWaitlistItem::create([
            'slug' => 'zhdun-cover-unbound',
            'course_title' => 'Курс без карточки',
            'teacher_name' => 'Т',
            'min_payers' => 8,
            'kind' => 'other',
        ]);

        // Фолбэк: обложка витрины привязанного курса.
        $legacyUrl = Storage::disk('public')->url('covers/zhdun-legacy.jpg');
        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee('data-waitlist-cover="zhdun-cover-legacy"', false)
            ->assertSee($legacyUrl, false)
            ->assertDontSee('data-waitlist-cover="zhdun-cover-unbound"', false);

        // Сданный дизайном баннер 4:3 главнее обложки витрины.
        Storage::disk('public')->put('course-design/zhdun-badge.jpg', 'badge');
        CourseDesignAsset::create([
            'course_id' => $course->id,
            'format' => '4:3',
            'disk' => 'public',
            'path' => 'course-design/zhdun-badge.jpg',
        ]);
        $badgeUrl = Storage::disk('public')->url('course-design/zhdun-badge.jpg');
        $this->get(route('shop.waitlist'))
            ->assertOk()
            ->assertSee($badgeUrl, false)
            ->assertDontSee($legacyUrl, false);
    }
}
