<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Services\Schedule\FullSchedulePost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FullSchedulePostTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_renders_mg_exact_format_with_overview_and_groups_of_four(): void
    {
        $group = Group::factory()->create(['name' => 'Индийская философия 2026']);

        // Обзорное 28.02.2026 (сб) 11:00 + 16 занятий по субботам с 07.03.
        Schedule::create([
            'title' => 'Обзорное занятие',
            'start' => Carbon::parse('2026-02-28 11:00'),
            'group_id' => $group->id,
            'is_overview' => true,
        ]);

        $saturday = Carbon::parse('2026-03-07 11:00');
        for ($i = 0; $i < 16; $i++) {
            Schedule::create([
                'title' => 'Занятие #'.($i + 1),
                'start' => $saturday->copy()->addWeeks($i),
                'group_id' => $group->id,
            ]);
        }

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $text = $post->text();

        // Заголовок + ритм-строка (авто из расписания).
        $this->assertStringContainsString('Расписание курса «'.$group->name.'»', $text);
        $this->assertStringContainsString('Еженедельно по субботам в 11:00 (по МСК)', $text);

        // Обзорное: отдельный блок, «не в счет 16», до 1-го занятия.
        $this->assertStringContainsString("Обзорное занятие (не в счет 16):\n28 февраля 2026 (суббота), 11:00", $text);
        $this->assertLessThan(strpos($text, '1-е занятие'), strpos($text, 'Обзорное занятие'));

        // Формат дат: родительный падеж месяца, именительный день недели.
        $this->assertStringContainsString('1-е занятие: 7 марта 2026 (суббота), 11:00', $text);
        $this->assertStringContainsString('4-е занятие: 28 марта 2026 (суббота), 11:00', $text);
        $this->assertStringContainsString('5-е занятие: 4 апреля 2026 (суббота), 11:00', $text);
        $this->assertStringContainsString('16-е занятие: 20 июня 2026 (суббота), 11:00', $text);

        // Пустая строка после каждого 4-го занятия (блоки по 4).
        $this->assertStringContainsString("4-е занятие: 28 марта 2026 (суббота), 11:00\n\n5-е занятие", $text);
        $this->assertStringContainsString("8-е занятие: 25 апреля 2026 (суббота), 11:00\n\n9-е занятие", $text);

        // Обзорное НЕ нумеруется: занятий ровно 16, последнее — 16-е.
        $this->assertStringNotContainsString('17-е занятие', $text);
    }

    /** @test */
    public function it_starts_with_first_lesson_when_no_overview(): void
    {
        // Решение MG: обзорного нет, первое = пробное (или пробного нет вовсе) —
        // пост начинается сразу с «1-е занятие», без пометок.
        $group = Group::factory()->create();

        Schedule::create(['title' => 'Занятие 1', 'start' => Carbon::parse('2027-03-06 19:00'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Занятие 2', 'start' => Carbon::parse('2027-03-13 19:00'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $text = $post->text();
        $this->assertStringNotContainsString('Обзорное занятие', $text);
        $this->assertStringContainsString('1-е занятие: 6 марта 2027 (суббота), 19:00', $text);
        $this->assertSame(0, substr_count($text, 'не в счет'));
    }

    /** @test */
    public function it_builds_two_weekday_cadence_line(): void
    {
        $group = Group::factory()->create();

        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-03 19:00'), 'group_id' => $group->id]); // Вт
        Schedule::create(['title' => 'B', 'start' => Carbon::parse('2026-03-05 19:00'), 'group_id' => $group->id]); // Чт
        Schedule::create(['title' => 'C', 'start' => Carbon::parse('2026-03-10 19:00'), 'group_id' => $group->id]); // Вт

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);
        $this->assertStringContainsString('Еженедельно по вторникам и четвергам в 19:00 (по МСК)', $post->text());
    }

    /** @test */
    public function it_renders_telegram_html_with_bold_lessons_and_safe_escaping(): void
    {
        $group = Group::factory()->create();

        Schedule::create(['title' => 'Обзорное', 'start' => Carbon::parse('2027-02-27 11:00'), 'group_id' => $group->id, 'is_overview' => true]);
        Schedule::create(['title' => '1', 'start' => Carbon::parse('2027-03-06 11:00'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $html = $post->telegramHtml();

        // Заголовок и ритм — без <b>.
        $this->assertStringContainsString('Расписание курса', $html);
        $this->assertStringNotContainsString('<b>Расписание курса', $html);
        $this->assertStringNotContainsString('<b>Еженедельно', $html);

        // Обзорное и занятия — метка жирным, дата обычным.
        $this->assertStringContainsString('<b>Обзорное занятие (не в счет 1)</b>:', $html);
        $this->assertStringContainsString('<b>1-е занятие</b>: 6 марта 2027 (суббота), 11:00', $html);
        // Дата в строке — БЕЗ жирного (правка MG 08-09-2026).
        $this->assertStringNotContainsString('<b>6 марта 2027', $html);
        $this->assertStringNotContainsString('<b>27 февраля 2027', $html);
        $this->assertStringNotContainsString('<b></b>', $html);
    }

    /** @test */
    public function telegram_html_hides_past_lessons_and_shows_status_line(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 31, 12, 0, 0));
        // Длинная серия (грамматика, 50+ занятий) не влезает в 4096 символов
        // Telegram — прошлое сворачиваем в строку-статус, будущее оставляем списком.
        $group = Group::factory()->create(['name' => 'Грамматика по Кочергиной гр.55']);

        Schedule::create(['title' => 'Грамматика по Кочергиной гр.55 (#1, 01.10.26)', 'start' => Carbon::parse('2026-10-01 09:00'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Грамматика по Кочергиной гр.55 (#2, 08.10.26)', 'start' => Carbon::parse('2026-10-08 09:00'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Грамматика по Кочергиной гр.55 (#3, 01.01.27)', 'start' => Carbon::parse('2027-01-01 09:00'), 'group_id' => $group->id]);

        $html = FullSchedulePost::forGroup($group)->telegramHtml();

        $this->assertStringContainsString('Прошло занятий: 2', $html);
        $this->assertStringNotContainsString('1-е занятие', $html);
        $this->assertStringNotContainsString('2-е занятие', $html);
        $this->assertStringContainsString('<b>3-е занятие</b>: 1 января 2027', $html);
    }

    /** @test */
    public function site_html_bolds_only_title_and_labels(): void
    {
        $group = Group::factory()->create();

        Schedule::create(['title' => 'Обзорное', 'start' => Carbon::parse('2026-02-28 11:00'), 'group_id' => $group->id, 'is_overview' => true]);
        Schedule::create(['title' => '1', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $html = $post->html();

        // Жирным — только заголовок курса и метки; ритм-строка и даты обычным.
        $this->assertStringContainsString('<strong>Расписание курса', $html);
        $this->assertStringNotContainsString('<strong>Еженедельно', $html);
        $this->assertStringContainsString('<strong>Обзорное занятие (не в счет 1)</strong>:', $html);
        $this->assertStringContainsString('<strong>1-е занятие</strong>: 7 марта 2026 (суббота), 11:00', $html);
        $this->assertStringNotContainsString('<strong>7 марта 2026', $html);
        $this->assertStringNotContainsString('<strong>28 февраля 2026', $html);
    }

    /** @test */
    public function it_suffixes_group_name_only_for_multi_group_course(): void
    {
        $course = Course::factory()->create(['title' => 'Курс X']);
        $g1 = Group::factory()->create();
        $g2 = Group::factory()->create();
        $course->groups()->attach([$g1->id, $g2->id]);

        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $g1->id, 'course_id' => $course->id]);
        Schedule::create(['title' => 'B', 'start' => Carbon::parse('2026-03-08 19:00'), 'group_id' => $g2->id, 'course_id' => $course->id]);

        $posts = FullSchedulePost::forCourse($course);
        $this->assertCount(2, $posts);
        $this->assertStringContainsString('Курс X» — группа '.$g1->name, $posts[0]->text());
        $this->assertStringContainsString('Курс X» — группа '.$g2->name, $posts[1]->text());

        // Одногрупповой курс — заголовок без суффикса.
        $single = Course::factory()->create(['title' => 'Курс Y']);
        $g = Group::factory()->create();
        $single->groups()->attach($g->id);
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $g->id]);

        $posts = FullSchedulePost::forCourse($single);
        $this->assertCount(1, $posts);
        $this->assertStringNotContainsString(' — группа', $posts[0]->text());
    }

    /** @test */
    public function it_batches_five_streams_and_keeps_direct_fallback_and_overview(): void
    {
        $course = Course::factory()->create(['title' => 'Программа']);
        $streams = Group::factory()->count(5)->create();
        $empty = Group::factory()->create();
        $unattached = Group::factory()->create();
        $course->groups()->attach([...$streams->modelKeys(), $empty->id]);

        foreach ($streams as $i => $group) {
            $group->update(['name' => 'Поток '.($i + 1)]);
            Schedule::create([
                'title' => 'Занятие',
                'start' => '2030-07-14 19:00',
                'group_id' => $group->id,
                'course_id' => $course->id,
            ]);
        }

        Schedule::create([
            'title' => 'Обзор',
            'start' => '2030-07-07 19:00',
            'group_id' => $streams->first()->id,
            'is_overview' => true,
        ]);
        Schedule::create(['title' => 'Без группы', 'start' => '2030-08-01 19:00', 'course_id' => $course->id]);
        Schedule::create([
            'title' => 'Чужая группа',
            'start' => '2030-08-08 19:00',
            'group_id' => $unattached->id,
            'course_id' => $course->id,
        ]);

        $course = $course->fresh();
        $expectedOrder = $course->groups()->get()->whereIn('id', $streams->modelKeys())->pluck('name')->all();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $posts = FullSchedulePost::forCourse($course, fn () => 'Название витрины');
            $this->assertCount(3, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(6, $posts);
        foreach ($expectedOrder as $i => $name) {
            $this->assertStringContainsString('«Название витрины» — группа '.$name, $posts[$i]->text());
            $this->assertStringContainsString('14 июля', $posts[$i]->text());
        }
        $this->assertStringContainsString('Обзорное занятие', $posts[array_search('Поток 1', $expectedOrder, true)]->text());
        $fallback = $posts[5]->text();
        $this->assertStringNotContainsString('— группа', $fallback);
        $this->assertStringNotContainsString('14 июля', $fallback);
        $this->assertStringContainsString('1 августа', $fallback);
        $this->assertStringContainsString('8 августа', $fallback);
    }

    /** @test */
    public function it_returns_null_for_group_without_schedules(): void
    {
        $group = Group::factory()->create();
        $this->assertNull(FullSchedulePost::forGroup($group));
    }

    /**
     * H4387: прошедшие скрыты по умолчанию, статус-строка и кнопка на месте,
     * последнее прошедшее подсвечено жёлтым, будущее видно.
     *
     * @test
     */
    public function html_hides_past_by_default_and_highlights_last_past(): void
    {
        $group = Group::factory()->create();

        Schedule::create(['title' => 'A', 'start' => now()->subDays(21)->format('Y-m-d H:i:s'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'B', 'start' => now()->subDays(14)->format('Y-m-d H:i:s'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'C', 'start' => now()->addDays(7)->format('Y-m-d H:i:s'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);
        $this->assertSame(2, $post->pastCount);

        $html = $post->html();

        // Статус + иконка-кнопка (H4647: глаз 34×34, текст в aria-label) + контейнер режима скрытия.
        $this->assertMatchesRegularExpression('/<p class="fs-status">Прошло занятий: 2 · последнее: [^<]+<\/p>/', $html);
        $this->assertStringContainsString('<button type="button" class="fs-toggle" aria-expanded="false" aria-label="Показать прошедшие занятия" title="Показать прошедшие занятия">', $html);
        $this->assertStringContainsString('<g class="ic-show">', $html);
        $this->assertStringContainsString('<div class="fs-body" data-fs-past="hidden">', $html);

        // Прошедшие скрыты; последнее прошедшее (2-е) — жёлтое; перед 1-м
        // занятием внутри скрытого span'а лежит перенесённый разрыв.
        $this->assertMatchesRegularExpression('/<span class="fs-line fs-past" hidden>(<br>\s*)?<strong>1-е занятие<\/strong>/', $html);
        $this->assertMatchesRegularExpression('/<span class="fs-line fs-past fs-last" style="background:#FDE047;color:#1F2430;padding:0 6px;border-radius:6px;" hidden><strong>2-е занятие<\/strong>/', $html);

        // Будущее занятие видно (с групповым разрывом перед собой).
        $this->assertMatchesRegularExpression('/<span class="fs-line">(<br>\s*)?<strong>3-е занятие<\/strong>: /', $html);
    }

    /** @test */
    public function ongoing_lesson_is_not_past_yet(): void
    {
        $group = Group::factory()->create();

        // Идёт сейчас (старт час назад, длительность 2ч) — ещё НЕ «прошедшее».
        Schedule::create(['title' => 'A', 'start' => now()->subHour()->format('Y-m-d H:i:s'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'B', 'start' => now()->addDays(7)->format('Y-m-d H:i:s'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);
        $this->assertSame(0, $post->pastCount);
        $this->assertNull($post->lastPast);

        $html = $post->html();

        // Ничего не прошло — классическая разметка без статуса, кнопки и скрытия.
        $this->assertStringNotContainsString('fs-status', $html);
        $this->assertStringNotContainsString('fs-toggle', $html);
        $this->assertStringNotContainsString('fs-past', $html);
        $this->assertStringNotContainsString('fs-last', $html);
        $this->assertStringNotContainsString('hidden', $html);
    }

    /** @test */
    public function past_overview_is_highlighted_when_no_lesson_passed_yet(): void
    {
        $group = Group::factory()->create();

        Schedule::create(['title' => 'Обзорное', 'start' => now()->subDays(3)->format('Y-m-d H:i:s'), 'group_id' => $group->id, 'is_overview' => true]);
        Schedule::create(['title' => '1', 'start' => now()->addDays(4)->format('Y-m-d H:i:s'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);
        $this->assertSame(0, $post->pastCount);
        $this->assertNotNull($post->lastPast);

        $html = $post->html();

        $this->assertStringContainsString('<p class="fs-status">Последнее прошедшее: ', $html);
        // Обзорное скрыто и подсвечено (строка даты).
        $this->assertMatchesRegularExpression('/class="fs-line fs-past fs-last" style="background:#FDE047[^"]*" hidden>/', $html);
        // 1-е занятие видно.
        $this->assertMatchesRegularExpression('/<span class="fs-line"><strong>1-е занятие<\/strong>/', $html);
    }

    /** @test */
    public function visible_option_keeps_classic_markup_with_highlight(): void
    {
        $group = Group::factory()->create();

        Schedule::create(['title' => 'A', 'start' => now()->subDays(14)->format('Y-m-d H:i:s'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'B', 'start' => now()->addDays(7)->format('Y-m-d H:i:s'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $html = $post->html(['past' => 'visible']);

        // Ничего не скрыто, статус/кнопки нет, но прошедшее подсвечено.
        $this->assertStringNotContainsString('hidden', $html);
        $this->assertStringNotContainsString('fs-toggle', $html);
        $this->assertStringNotContainsString('fs-status', $html);
        $this->assertStringContainsString('<span class="fs-last" style="background:#FDE047;color:#1F2430;padding:0 6px;border-radius:6px;"><strong>1-е занятие</strong>: ', $html);
        $this->assertStringContainsString('<strong>2-е занятие</strong>: ', $html);
    }

    /** @test */
    public function it_shows_distinct_lesson_topics_as_labels_without_service_tag(): void
    {
        // Курс с программой: у строк разные темы — меткой строки служит титул
        // без служебного тега серии «(#N, дата)».
        $group = Group::factory()->create(['name' => 'Философия санкхьи — пн 18:00 (2026)']);

        Schedule::create(['title' => 'Лекция 1. Классическая санкхья. Обоснование учения (#1, 25.10.27)', 'start' => Carbon::parse('2027-10-25 18:00'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Лекция 2. Эпистемология санкхьи: Три источника достоверного знания (#2, 01.11.27)', 'start' => Carbon::parse('2027-11-01 18:00'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $text = $post->text();
        $this->assertStringContainsString('Лекция 1. Классическая санкхья. Обоснование учения: 25 октября 2027 (понедельник), 18:00', $text);
        $this->assertStringContainsString('Лекция 2. Эпистемология санкхьи: Три источника достоверного знания: 1 ноября 2027 (понедельник), 18:00', $text);
        $this->assertStringNotContainsString('1-е занятие', $text);
        $this->assertStringNotContainsString('(#1,', $text);

        // Telegram-HTML: тема жирным, дата обычным.
        $this->assertStringContainsString('<b>Лекция 1. Классическая санкхья. Обоснование учения</b>: 25 октября 2027 (понедельник), 18:00', $post->telegramHtml());
    }

    /** @test */
    public function uniform_series_titles_keep_positional_labels(): void
    {
        // Однотипные титулы потока (название курса/группы + номер в теге):
        // подстановка их в каждую строку — шум, остаётся «N-е занятие».
        $group = Group::factory()->create(['name' => 'Грамматика по Кочергиной гр.55']);

        Schedule::create(['title' => 'Грамматика по Кочергиной гр.55 (#46, 21.10.26)', 'start' => Carbon::parse('2026-10-21 09:00'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Грамматика по Кочергиной гр.55 (#47, 28.10.26)', 'start' => Carbon::parse('2026-10-28 09:00'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $text = $post->text();
        $this->assertStringContainsString('1-е занятие: 21 октября 2026 (среда), 09:00', $text);
        $this->assertStringContainsString('2-е занятие: 28 октября 2026 (среда), 09:00', $text);
        $this->assertStringNotContainsString('Грамматика по Кочергиной гр.55 (#46', $text);
    }

    /** @test */
    public function single_odd_row_among_uniform_titles_does_not_flip_to_topics(): void
    {
        // Порог агрегатный: одна служебная строка среди однотипного потока
        // не переводит весь пост в «темы» (иначе все строки получили бы
        // меткой название курса).
        $group = Group::factory()->create();

        Schedule::create(['title' => 'Курс X гр.1 (#1, 01.03.27)', 'start' => Carbon::parse('2027-03-01 11:00'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Курс X гр.1 (#2, 08.03.27)', 'start' => Carbon::parse('2027-03-08 11:00'), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Экзамен', 'start' => Carbon::parse('2027-03-15 11:00'), 'group_id' => $group->id]);

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $text = $post->text();
        $this->assertStringContainsString('1-е занятие: 1 марта 2027 (понедельник), 11:00', $text);
        $this->assertStringContainsString('3-е занятие: 15 марта 2027 (понедельник), 11:00', $text);
        $this->assertStringNotContainsString('Курс X гр.1 (#', $text);
    }

    /** @test */
    public function telegram_html_can_carry_only_the_next_four_lessons(): void
    {
        // H8890 (MG 13-12-2026): при изменении расписания в чат идёт блок из
        // следующих 4 занятий, а не весь хвост. Нумерация остаётся абсолютной,
        // строка-статус о прошедшем — на месте.
        $this->travelTo(Carbon::parse('2026-12-13 09:00'));

        $group = Group::factory()->create(['name' => 'Грамматика по Кочергиной гр.64']);

        $starts = [
            '2026-11-14', '2026-11-21', '2026-11-28', '2026-12-05', '2026-12-12', // прошли
            '2026-12-19', '2026-12-26', '2027-01-02', '2027-01-09', '2027-01-16', // следующие
        ];
        foreach ($starts as $start) {
            Schedule::create(['title' => 'Грамматика по Кочергиной гр.64', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $html = $post->telegramHtml(FullSchedulePost::NEXT_LESSONS);

        $this->assertStringContainsString('Прошло занятий: 5', $html);
        $this->assertStringContainsString('<b>6-е занятие</b>: 19 декабря 2026 (суббота), 11:00', $html);
        $this->assertStringContainsString('<b>9-е занятие</b>: 9 января 2027 (суббота), 11:00', $html);
        // Пятое будущее занятие в короткий вариант не попадает.
        $this->assertStringNotContainsString('10-е занятие', $html);

        // Без лимита тот же пост несёт весь хвост — полный вариант не сломан.
        $this->assertStringContainsString('10-е занятие', $post->telegramHtml());
    }

    /** @test */
    public function next_four_variant_is_shorter_than_sixteen_lessons_series(): void
    {
        // Смысл варианта — влезть в одно сообщение: полный пост грамматики
        // (50+ будущих) длиннее короткого на порядок.
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create();
        for ($i = 0; $i < 20; $i++) {
            Schedule::create([
                'title' => 'Курс X гр.1',
                'start' => Carbon::parse('2026-03-07 11:00')->addWeeks($i),
                'group_id' => $group->id,
            ]);
        }

        $post = FullSchedulePost::forGroup($group);
        $this->assertNotNull($post);

        $this->assertLessThan(
            mb_strlen($post->telegramHtml()),
            mb_strlen($post->telegramHtml(FullSchedulePost::NEXT_LESSONS)),
        );
    }

    /** @test */
    public function schedule_version_hash_is_stable_when_time_passes(): void
    {
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create();
        foreach (['2026-03-07', '2026-03-14', '2026-03-21'] as $start) {
            Schedule::create([
                'title' => 'Курс X',
                'start' => Carbon::parse($start.' 11:00'),
                'group_id' => $group->id,
            ]);
        }

        $before = FullSchedulePost::forGroup($group);
        $this->assertNotNull($before);
        $beforeHash = $before->scheduleVersionHash();

        $this->travelTo(Carbon::parse('2026-03-08 09:00'));
        $after = FullSchedulePost::forGroup($group);
        $this->assertNotNull($after);

        $this->assertSame($beforeHash, $after->scheduleVersionHash());
        $this->assertNotSame($before->telegramHtml(), $after->telegramHtml());
    }
}
