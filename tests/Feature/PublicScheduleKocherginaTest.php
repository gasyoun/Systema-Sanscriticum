<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInterestRequest;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * H5233 — публичная канва групп семейства Кочергиной + клик по группе →
 * заявка на вступление/переезд.
 *
 * 1) /raspisanie/kochergina рендерит карточку на каждую живую группу
 *    (прошлое + будущее занятие) с канвой «Урок N из 40» и преподавателем;
 *    скрытые/не живущие группы не попадают.
 * 2) Клик-URL префиллится по состоянию юзера: гость → intent=join,
 *    студент другой группы того же семейства → intent=transfer; форма
 *    /interest открывается с этим префиллом.
 * 3) POST /interest с intent=transfer сохраняется и виден админу с исходной
 *    группой (префикс в comment — та же строка, что уходит кураторам в TG).
 */
class PublicScheduleKocherginaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        RateLimiter::clear('course-interest:127.0.0.1');
        config([
            'features.schedule_full_post' => true,
            'features.course_interest_form' => true,
            'services.telegram.curators_chat_id' => '12345',
        ]);
    }

    /**
     * Курс семейства Кочергиной + группа «Кочергина гр. {suffix}».
     * $past + $future управляют «живостью» (обе true по умолчанию).
     *
     * @param  list<string>  $lessonTitles  заголовки записей уроков (канва)
     */
    private function kocherginaCourse(string $title, string $slug, string $groupSuffix, array $lessonTitles = [], ?Teacher $teacher = null, bool $visible = true, bool $active = true, bool $past = true, bool $future = true, ?int $lastLessonDaysAgo = null): array
    {
        $course = Course::factory()->create([
            'title' => $title,
            'slug' => $slug,
            'is_active' => $active,
            'is_visible' => $visible,
            'teacher_id' => $teacher?->id,
        ]);
        $group = Group::factory()->create(['name' => 'Кочергина гр. '.$groupSuffix]);
        $course->groups()->attach($group->id);

        if ($past) {
            Schedule::create([
                'title' => 'прошедшее', 'group_id' => $group->id, 'course_id' => $course->id,
                'start' => now()->subDays(14)->format('Y-m-d H:i:s'),
            ]);
        }
        if ($future) {
            Schedule::create([
                'title' => 'предстоящее', 'group_id' => $group->id, 'course_id' => $course->id,
                'start' => now()->addDays(7)->format('Y-m-d H:i:s'),
            ]);
        }

        // Даты записей: по умолчанию свежие (now − N дней по порядку);
        // с $lastLessonDaysAgo — последняя запись ровно столько дней назад
        // (кейс «группа без расписания» H5233 follow-up), шаг 1 день.
        foreach ($lessonTitles as $i => $lessonTitle) {
            Lesson::create([
                'course_id' => $course->id,
                'group_id' => $group->id,
                'title' => $lessonTitle,
                'lesson_date' => $lastLessonDaysAgo !== null
                    ? now()->subDays($lastLessonDaysAgo + (count($lessonTitles) - 1 - $i))
                    : now()->subDays(count($lessonTitles) - $i),
                'is_published' => true,
                'is_free' => false,
            ]);
        }

        return [$course, $group];
    }

    /** Тест 1: страница рендерит группы + канву + преподавателя. */
    public function test_groups_page_renders_live_groups_canvas_and_teachers(): void
    {
        $teacher = Teacher::create(['name' => 'Мария Кочергова', 'email' => 'm@example.test']);
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 53',
            slug: 'koch53',
            groupSuffix: '53',
            lessonTitles: ['1-е занятие: Кочергина 3 (читка)', '2-е занятие: Кочергина 7 (читка)'],
            teacher: $teacher,
        );
        // Живая группа без распознанных заголовков: «Урок —», не выдумывать.
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 55',
            slug: 'koch55',
            groupSuffix: '55',
        );
        // Скрытый курс (is_visible=0, гр.60): живёт, но наружу не попадает.
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 60',
            slug: 'koch60',
            groupSuffix: '60',
            visible: false,
        );
        // Закончилась: только прошлое, будущего нет.
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 36',
            slug: 'koch36',
            groupSuffix: '36',
            future: false,
        );

        $response = $this->get('/raspisanie/kochergina');

        $response
            ->assertOk()
            ->assertSee('Кочергина гр. 53', false)
            ->assertSee('Кочергина гр. 55', false)
            // Канва: курсор по «читка» = 7, total 40.
            ->assertSee('Урок 7 из 40', false)
            ->assertSee('Урок —', false)
            ->assertSee('Мария Кочергова', false)
            ->assertSee('/online/prepodavatel/Мария-Кочергова', false)
            ->assertDontSee('Кочергина гр. 60', false)
            ->assertDontSee('Кочергина гр. 36', false);

        // Ссылка с /raspisanie на эту страницу (заметная, в блоке набора).
        $this->get('/raspisanie')
            ->assertOk()
            ->assertSee('/raspisanie/kochergina', false);
    }

    public function test_groups_page_defines_its_header_layout_styles(): void
    {
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 53',
            slug: 'koch53-style',
            groupSuffix: '53-style',
            lessonTitles: ['Кочергина 3 (читка)'],
        );

        $this->get('/raspisanie/kochergina')->assertOk()
            ->assertSee('.fs-top { display: flex; align-items: center; justify-content: space-between; gap: .75rem; margin: 0 0 .75rem; }', false)
            ->assertSee('.sch-main { display: flex; flex-direction: column; gap: .1rem; min-width: 0; }', false)
            ->assertSee('.sch-meta { color: #64748b; font-size: .875rem; align-self: center; margin-left: auto; }', false);
    }

    public function test_live_group_cards_batch_only_dated_lessons(): void
    {
        $expected = [];
        foreach (range(1, 8) as $i) {
            [$course, $group] = $this->kocherginaCourse(
                title: 'Грамматика по Кочергиной фикстура '.$i,
                slug: 'fixture-koch-'.$i,
                groupSuffix: 'fixture-'.$i,
                lessonTitles: ['Кочергина 2 (читка)', 'Кочергина '.($i + 2).' (читка)'],
            );
            if ($i % 2 === 0) {
                Lesson::query()->where('course_id', $course->id)->whereNotNull('lesson_date')
                    ->orderBy('lesson_date')->first()->update(['textbook_lesson' => $i + 12]);
            }
            $expected[$course->id] = $i % 2 === 0 ? $i + 12 : $i + 2;
            if (! in_array($i, [2, 8], true)) {
                continue;
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get('/raspisanie/kochergina')->assertOk();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            $reads = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'lessons') && str_contains($query['query'], 'lesson_date'));
            $this->assertCount(1, $reads);
            $sql = strtolower(str_replace(['"', chr(96)], '', array_values($reads)[0]['query']));
            $this->assertStringStartsWith('select course_id, title, textbook_lesson, lesson_date from lessons', $sql);

            $rows = $response->viewData('rows');
            $this->assertCount($i, $rows);
            foreach ($rows as $row) {
                $this->assertSame($expected[$row['course']->id], $row['canvasCursor']);
                $this->assertSame(now()->subDay()->toDateString(), $row['canvasAsOf']->toDateString());
                $this->assertSame('join', $row['joinIntent']);
            }
        }
    }

    /**
     * H5233 follow-up: группа без расписания/слотов (как гр.54 на проде)
     * жива, пока последнее занятие не старше 14 дней, — показывается с канвой.
     */
    public function test_recently_active_group_without_schedules_is_shown(): void
    {
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 54',
            slug: 'koch54',
            groupSuffix: '54',
            lessonTitles: ['1-е занятие: Кочергина 3 (читка)', '2-е занятие: Кочергина 15 (читка)'],
            past: false,
            future: false,
            lastLessonDaysAgo: 5,
        );

        $this->get('/raspisanie/kochergina')
            ->assertOk()
            // Канва: курсор по «читка» = 15 (запись «Кочергина 15 (читка)»).
            ->assertSee('Кочергина гр. 54', false)
            ->assertSee('Урок 15 из 40', false);
    }

    public function test_future_lesson_does_not_make_unstarted_group_live(): void
    {
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной future-only',
            slug: 'koch-future-only',
            groupSuffix: 'future-only',
            lessonTitles: ['Кочергина 15 (читка)'],
            past: false,
            future: false,
            lastLessonDaysAgo: -3,
        );

        [$course, $group] = $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной past-and-future',
            slug: 'koch-past-and-future',
            groupSuffix: 'past-and-future',
            lessonTitles: ['Кочергина 7 (читка)'],
            past: false,
            future: false,
            lastLessonDaysAgo: 3,
        );
        Lesson::create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Кочергина 15 (читка)',
            'lesson_date' => now()->addDays(3),
            'is_published' => true,
            'is_free' => false,
        ]);

        $response = $this->get('/raspisanie/kochergina')->assertOk();
        $response->assertDontSee('Кочергина гр. future-only', false)
            ->assertSee('Кочергина гр. past-and-future', false)
            ->assertSee('Урок 7 из 40', false);
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(now()->subDays(3)->toDateString(), $rows->first()['canvasAsOf']->toDateString());
    }

    /** ...а отцвевшая (20+ дней тишины) — скрыта. */
    public function test_stale_group_without_schedules_stays_hidden(): void
    {
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 42',
            slug: 'koch42',
            groupSuffix: '42',
            lessonTitles: ['1-е занятие: Кочергина 11 (читка)'],
            past: false,
            future: false,
            lastLessonDaysAgo: 25,
        );

        $this->get('/raspisanie/kochergina')
            ->assertOk()
            ->assertDontSee('Кочергина гр. 42', false);
    }

    /** Тест 2: клик-URL и префилл интента по состоянию юзера. */
    public function test_intent_prefill_guest_join_and_other_group_student_transfer(): void
    {
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 53',
            slug: 'koch53',
            groupSuffix: '53',
            lessonTitles: ['1-е занятие: Кочергина 3 (читка)'],
        );
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 55',
            slug: 'koch55',
            groupSuffix: '55',
        );

        // Гость: обе карточки ведут с intent=join.
        $this->get('/raspisanie/kochergina')
            ->assertOk()
            ->assertSee('/interest/koch53?intent=join', false)
            ->assertSee('/interest/koch55?intent=join', false);

        // Форма открывается с префиллом join (radio checked).
        $this->get('/interest/koch53?intent=join')
            ->assertOk()
            ->assertSeeInOrder(['value="join"', 'checked'], false)
            // ?intent=transfer у гостя тоже валиден (форма показывает выбор).
            ->assertSee('Перевестись из другой группы', false);

        // Неизвестный intent — тихий дефолт join, не 4xx.
        $this->get('/interest/koch53?intent=hack')
            ->assertOk()
            ->assertSeeInOrder(['value="join"', 'checked'], false);

        // Студент 53-й: клик по 55-й → transfer; по своей 53-й → join.
        $user = User::factory()->create();
        $sourceGroup = Group::query()->where('name', 'Кочергина гр. 53')->firstOrFail();
        $user->groups()->attach($sourceGroup->id);

        $this->actingAs($user)
            ->get('/raspisanie/kochergina')
            ->assertOk()
            ->assertSee('/interest/koch55?intent=transfer', false)
            ->assertSee('/interest/koch53?intent=join', false);

        // Форма открывается с префиллом transfer.
        $this->actingAs($user)
            ->get('/interest/koch55?intent=transfer')
            ->assertOk()
            ->assertSeeInOrder(['value="transfer"', 'checked'], false);
    }

    /** Тест 3: POST intent=transfer сохраняется и виден админу с исходной группой. */
    public function test_transfer_store_saves_request_with_source_group_for_admin(): void
    {
        [$target] = $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 55',
            slug: 'koch55',
            groupSuffix: '55',
        );
        [, $sourceGroup] = $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 53',
            slug: 'koch53',
            groupSuffix: '53',
        );

        $user = User::factory()->create();
        $user->groups()->attach($sourceGroup->id);

        $response = $this->actingAs($user)->post('/interest/koch55', [
            'intent' => CourseInterestRequest::INTENT_TRANSFER,
            'name' => 'Переехавшая',
            'email' => 'mover@example.com',
            'comment' => 'Хочу в вечернюю группу.',
            'website' => '',
            'ff_ts' => encrypt((string) (now()->timestamp - 5)),
        ]);

        $response->assertRedirect(route('course-interest.show', ['course' => 'koch55']))
            ->assertSessionHas('course_interest_status');

        $request = CourseInterestRequest::query()->sole();
        $this->assertSame($target->id, $request->course_id);
        $this->assertSame(CourseInterestRequest::INTENT_TRANSFER, $request->intent);
        // Исходная группа — префиксом в comment: админская таблица Filament
        // показывает comment-колонку, TG-уведомление кураторам шлёт comment.
        $this->assertStringContainsString('Переезд из группы «', (string) $request->comment);
        $this->assertStringContainsString((string) $sourceGroup->name, (string) $request->comment);
        $this->assertStringContainsString('Хочу в вечернюю группу.', (string) $request->comment);
        $this->assertSame(CourseInterestRequest::STATUS_NEW, $request->status);
    }

    /**
     * H5533 (GTD 0JW): CTA-копия карточек единая — «Отправить заявку» для
     * обоих интентов; мёртвого ветвления по joinIntent в шаблоне нет
     * (интент несёт ?intent= в URL + префилл формы, тест 2).
     */
    public function test_cards_render_single_generic_cta_for_both_intents(): void
    {
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 53',
            slug: 'koch53',
            groupSuffix: '53',
            lessonTitles: ['1-е занятие: Кочергина 3 (читка)'],
        );
        $this->kocherginaCourse(
            title: 'Грамматика по Кочергиной 55',
            slug: 'koch55',
            groupSuffix: '55',
        );

        $user = User::factory()->create();
        $sourceGroup = Group::query()->where('name', 'Кочергина гр. 53')->firstOrFail();
        $user->groups()->attach($sourceGroup->id);

        // Студент 53-й: карточка 55-й с intent=transfer, своей 53-й — с
        // intent=join; обе с единой CTA-копией, без по-интентных вариантов.
        $this->actingAs($user)
            ->get('/raspisanie/kochergina')
            ->assertOk()
            ->assertSee('/interest/koch55?intent=transfer', false)
            ->assertSee('/interest/koch53?intent=join', false)
            ->assertSee('Отправить заявку', false)
            ->assertDontSee('Перевестись в эту группу', false)
            ->assertDontSee('Встать в заявку', false);
    }
}
