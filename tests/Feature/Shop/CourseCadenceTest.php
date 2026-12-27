<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Tariff;
use App\Support\CourseCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Витрина обязана отвечать «когда именно идёт» и «сколько осталось» — из
 * календаря, а не из ручного бейджа `courses.format`.
 *
 * Живой случай (18-08-2026): «Напевный санскрит — гимн Бхагавадгиты (2 часть,
 * 2026)» стоял в каталоге с бейджем «Идет сейчас», без дня, без времени и без
 * того, что пройдено 14 занятий из 16. Два соседних потока Патанджали при этом
 * не показывали даже часов — `hours_count` у них просто не заполнен.
 */
class CourseCadenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Вторник, между занятием #14 (11:30–12:30) и занятием #15 (25.08, 11:00).
        Carbon::setTestNow('2026-08-18 14:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Копия прод-расписания курса 399: 16 вторников, штатное время 11:00,
     * три разовых сдвига на 11:30.
     */
    private function gitaCourse(): Course
    {
        $course = Course::factory()->create([
            'slug' => 'napevnyi-bxagavadgita-2ch-2026',
            'title' => 'Напевный санскрит - гимн Бхагавадгиты (2 часть, 2026)',
            'format' => 'live',
            'hours_count' => null,
            'lessons_count' => 16,
            'is_visible' => true,
        ]);
        Tariff::factory()->for($course)->create(['title' => 'Полный курс', 'price' => 22000]);

        $shifted = ['2026-07-28', '2026-08-11', '2026-08-18'];
        $day = Carbon::parse('2026-05-19');

        for ($i = 1; $i <= 16; $i++) {
            $time = in_array($day->toDateString(), $shifted, true) ? '11:30' : '11:00';
            Schedule::create([
                'title' => "Гимн Бхагавадгиты (#{$i})",
                'course_id' => $course->id,
                'start' => Carbon::parse($day->toDateString().' '.$time),
                'end' => Carbon::parse($day->toDateString().' 12:30'),
            ]);
            $day = $day->copy()->addWeek();
        }

        return $course;
    }

    /** @test */
    public function slot_label_uses_the_regular_time_not_the_one_off_shifts(): void
    {
        $cadence = CourseCadence::for($this->gitaCourse());

        // 13 занятий в 11:00 против 3 сдвинутых на 11:30 — штатный слот 11:00.
        $this->assertSame('по вторникам в 11:00', $cadence->slotLabel());
    }

    /** @test */
    public function an_overview_does_not_create_a_recurring_slot(): void
    {
        $course = Course::factory()->create(['format' => 'enrolling', 'is_visible' => true]);
        Schedule::create([
            'title' => 'Вводный вебинар',
            'course_id' => $course->id,
            'start' => Carbon::parse('2026-08-22 19:00:00'),
            'end' => Carbon::parse('2026-08-22 21:00:00'),
            'is_overview' => true,
        ]);

        $cadence = CourseCadence::for($course);
        $this->assertNull($cadence->slotLabel());
        $this->assertSame(0, $cadence->total());
        $this->assertFalse($cadence->hasStarted());
        $this->assertNull($cadence->hours());

        $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('Обзорное занятие —')
            ->assertDontSee('по субботам в 19:00');
    }

    /** @test */
    public function phase_counts_only_regular_sessions_at_the_starting_boundary(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);
        for ($i = -4; $i < 12; $i++) {
            Schedule::create([
                'title' => 'Учебное занятие '.$i,
                'course_id' => $course->id,
                'start' => now()->addDays($i)->addHour(),
            ]);
        }
        Schedule::create([
            'title' => 'Обзорная встреча',
            'course_id' => $course->id,
            'start' => now()->subDays(5),
            'is_overview' => true,
        ]);
        $cadence = CourseCadence::for($course);
        $this->assertSame(4, $cadence->past());
        $this->assertSame(12, $cadence->remaining());
        $this->assertSame('starting', $cadence->phase());
        $this->assertSame('Начало', $cadence->phaseLabel());
    }

    /** @test */
    public function progress_counts_what_is_left_not_what_was_promised(): void
    {
        $cadence = CourseCadence::for($this->gitaCourse());

        $this->assertSame(16, $cadence->total());
        $this->assertSame(14, $cadence->past());
        $this->assertSame(2, $cadence->remaining());
        $this->assertTrue($cadence->isUnderway());
        $this->assertFalse($cadence->isFinished());
        $this->assertSame('осталось 2 занятия из 16', $cadence->progressLabel());
        $this->assertSame('25 августа, вт, 11:00', $cadence->nextLabel());
    }

    /** @test */
    public function first_session_makes_the_course_underway_before_it_ends(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);
        Schedule::create([
            'title' => 'Первое занятие',
            'course_id' => $course->id,
            'start' => Carbon::parse('2026-08-18 11:00'),
            'end' => Carbon::parse('2026-08-18 13:00'),
        ]);
        Carbon::setTestNow('2026-08-18 12:00:00');

        $cadence = CourseCadence::for($course);

        $this->assertTrue($cadence->hasStarted());
        $this->assertTrue($cadence->isUnderway());
        $this->assertFalse($cadence->isFinished());
        $this->assertSame('starting', $cadence->phase());
        $this->assertSame('Начало', $cadence->phaseLabel());
    }

    /** @test */
    public function hours_are_derived_from_the_calendar_when_the_manual_field_is_empty(): void
    {
        // 13 занятий по 1,5 ч + 3 по 1 ч = 22,5 → 23 астрономических часа.
        $this->assertSame(23, CourseCadence::for($this->gitaCourse())->hours());
    }

    /** @test */
    public function course_page_shows_the_day_time_and_remaining_sessions(): void
    {
        $course = $this->gitaCourse();

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        $this->assertStringContainsString('по вторникам в 11:00', $html);
        $this->assertStringContainsString('25 августа, вт, 11:00', $html);
        $this->assertStringContainsString('осталось 2 занятия из 16', $html);
        $this->assertStringContainsString('День и время', $html);
        // Часов в базе нет — витрина всё равно называет длительность.
        $this->assertStringContainsString('23 часа', $html);
    }

    /** @test */
    public function catalog_card_carries_the_same_cadence_line(): void
    {
        $course = $this->gitaCourse();

        $html = $this->get(route('shop.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="course-card-cadence"', $html);
        $this->assertStringContainsString('по вторникам в 11:00', $html);
        $this->assertStringContainsString('осталось 2 занятия из 16', $html);
        $this->assertStringContainsString($course->slug, $html);
    }

    /** @test */
    public function schedule_attached_through_the_group_counts_too(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);
        $group = Group::create(['name' => 'Поток вс 10:00']);
        $course->groups()->attach($group);

        foreach (['2026-08-16', '2026-08-23', '2026-08-30'] as $date) {
            Schedule::create([
                'title' => 'Рецитация сутр Патанджали',
                'group_id' => $group->id,
                'start' => Carbon::parse($date.' 10:00'),
                'end' => Carbon::parse($date.' 11:30'),
            ]);
        }

        $cadence = CourseCadence::for($course);

        $this->assertSame('по воскресеньям в 10:00', $cadence->slotLabel());
        $this->assertSame(1, $cadence->past());
        $this->assertSame('осталось 2 занятия из 3', $cadence->progressLabel());
    }

    /** @test */
    public function two_weekdays_are_listed_side_by_side(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);

        foreach (['2026-09-01 15:00', '2026-09-03 19:00', '2026-09-08 15:00', '2026-09-10 19:00'] as $at) {
            Schedule::create([
                'title' => 'Занятие',
                'course_id' => $course->id,
                'start' => Carbon::parse($at),
                'end' => Carbon::parse($at)->addMinutes(90),
            ]);
        }

        $this->assertSame('вт 15:00 · чт 19:00', CourseCadence::for($course)->slotLabel());
    }

    /** @test */
    public function a_course_that_has_not_started_shows_no_progress_line(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);

        foreach (['2026-09-01 15:00', '2026-09-08 15:00'] as $at) {
            Schedule::create([
                'title' => 'Занятие',
                'course_id' => $course->id,
                'start' => Carbon::parse($at),
                'end' => Carbon::parse($at)->addMinutes(90),
            ]);
        }

        $cadence = CourseCadence::for($course);

        $this->assertNull($cadence->progressLabel(), 'до старта «осталось 2 из 2» ничего не сообщает');
        $this->assertSame('по вторникам в 15:00', $cadence->slotLabel());
    }

    /** @test */
    public function a_finished_course_says_so_instead_of_inventing_a_next_date(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);

        foreach (['2026-07-07 15:00', '2026-07-14 15:00'] as $at) {
            Schedule::create([
                'title' => 'Занятие',
                'course_id' => $course->id,
                'start' => Carbon::parse($at),
                'end' => Carbon::parse($at)->addMinutes(90),
            ]);
        }

        $cadence = CourseCadence::for($course);

        $this->assertTrue($cadence->isFinished());
        $this->assertNull($cadence->next());
        $this->assertNull($cadence->nextLabel());
        $this->assertSame('все 2 занятия прошли', $cadence->progressLabel());
    }

    /** @test */
    public function a_course_without_a_calendar_stays_silent(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);
        $cadence = CourseCadence::for($course);

        $this->assertFalse($cadence->hasCalendar());
        $this->assertNull($cadence->slotLabel());
        $this->assertNull($cadence->nextLabel());
        $this->assertNull($cadence->progressLabel());
        $this->assertNull($cadence->hours());

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="course-hero-cadence"', $html);
    }

    /** @test */
    public function a_manual_hours_value_still_wins_over_the_derived_one(): void
    {
        $course = $this->gitaCourse();
        $course->update(['hours_count' => 20]);

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        $this->assertStringContainsString('20 часов', $html);
        $this->assertStringNotContainsString('23 часа', $html);
    }

    /** @test */
    public function json_ld_workload_appears_even_without_a_manual_hours_value(): void
    {
        $course = $this->gitaCourse();

        $html = $this->get('/k/'.$course->slug)->assertOk()->getContent();

        // Раньше без hours_count CourseInstance не выводился вовсе — курс
        // выпадал из «Course Info» Google.
        $this->assertStringContainsString('CourseInstance', $html);
        $this->assertStringContainsString('PT23H', $html);
    }

    /** @test */
    public function the_catalog_stays_at_a_constant_query_count_for_many_live_courses(): void
    {
        foreach (range(1, 6) as $i) {
            $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);
            Schedule::create([
                'title' => "Занятие {$i}",
                'course_id' => $course->id,
                'start' => Carbon::parse('2026-09-01 15:00'),
                'end' => Carbon::parse('2026-09-01 16:30'),
            ]);
        }

        $queries = 0;
        \DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->get(route('shop.index'))->assertOk();

        // Каденция стоит ровно два запроса на весь каталог (course_group +
        // schedules), а не по два на карточку.
        $this->assertLessThan(40, $queries, "каталог сделал {$queries} запросов — похоже на N+1");
    }

    /**
     * Курс из $total занятий, из которых прошло ровно $past. «Сейчас» ставится
     * в 13:00 того дня, когда занятие №$past уже закончилось (12:30), а
     * следующее ещё через неделю.
     */
    private function courseWithPastLessons(int $past, int $total = 16): Course
    {
        $course = Course::factory()->create([
            'slug' => 'phase-'.$past.'-of-'.$total.'-'.substr(md5(uniqid('', true)), 0, 6),
            'format' => 'live',
            'is_visible' => true,
            'lessons_count' => $total,
        ]);
        Tariff::factory()->for($course)->create(['title' => 'Полный курс', 'price' => 19200]);

        $first = Carbon::parse('2026-05-19 11:00');

        for ($i = 1; $i <= $total; $i++) {
            $start = $first->copy()->addWeeks($i - 1);
            Schedule::create([
                'title' => 'Занятие '.$i,
                'course_id' => $course->id,
                'start' => $start,
                'end' => $start->copy()->addMinutes(90),
            ]);
        }

        Carbon::setTestNow($past === 0
            ? $first->copy()->subDay()
            : $first->copy()->addWeeks($past - 1)->setTime(13, 0));

        return $course;
    }

    /** @test */
    public function phase_badge_names_the_first_lessons(): void
    {
        $this->assertSame('starting', CourseCadence::for($this->courseWithPastLessons(1))->phase());
        // Четвёртое занятие — ещё «Начало»: граница включительная.
        $this->assertSame('Начало', CourseCadence::for($this->courseWithPastLessons(4))->phaseLabel());
    }

    /** @test */
    public function phase_badge_names_the_last_lessons(): void
    {
        $this->assertSame('ending', CourseCadence::for($this->courseWithPastLessons(13))->phase());
        $this->assertSame('Конец', CourseCadence::for($this->courseWithPastLessons(13))->phaseLabel());
        // «Осталось 4 и меньше» — граница включительная и на конце (MG 14-12-2026):
        // четвёртое с конца занятие уже «Конец».
        $this->assertSame('Конец', CourseCadence::for($this->courseWithPastLessons(12))->phaseLabel());
        // Осталось 5 — это ещё середина, плашки нет.
        $this->assertNull(CourseCadence::for($this->courseWithPastLessons(11))->phase());
    }

    /** @test */
    public function phase_badge_stays_silent_before_the_start_and_after_the_finish(): void
    {
        $this->assertNull(CourseCadence::for($this->courseWithPastLessons(0))->phase());
        $this->assertNull(CourseCadence::for($this->courseWithPastLessons(16))->phase());
        $this->assertNull(
            CourseCadence::for(Course::factory()->create(['format' => 'live']))->phase(),
            'без расписания фаза была бы выдуманной'
        );
    }

    /** @test */
    public function a_short_course_names_the_half_it_is_already_in(): void
    {
        // 5 занятий: прошло 1 — «Начало», прошло 3 — уже «Конец».
        $this->assertSame('starting', CourseCadence::for($this->courseWithPastLessons(1, 5))->phase());
        $this->assertSame('ending', CourseCadence::for($this->courseWithPastLessons(3, 5))->phase());
    }

    /** @test */
    public function phase_badge_is_silent_when_the_course_runs_in_several_streams(): void
    {
        $course = Course::factory()->create(['format' => 'live', 'is_visible' => true]);

        foreach ([1, 2] as $number) {
            $group = Group::create(['name' => 'Поток '.$number]);
            $course->groups()->attach($group);

            foreach (range(1, 3) as $i) {
                Schedule::create([
                    'title' => 'Поток '.$number.' занятие '.$i,
                    'group_id' => $group->id,
                    'start' => Carbon::parse('2026-05-19 11:00')->addWeeks($i - 1),
                    'end' => Carbon::parse('2026-05-19 12:30')->addWeeks($i - 1),
                ]);
            }
        }

        $this->assertTrue(CourseCadence::for($course)->hasMultipleStreams());
        $this->assertNull(CourseCadence::for($course)->phase());
    }

    /** @test */
    public function catalog_card_shows_the_phase_badge_from_the_calendar(): void
    {
        $this->courseWithPastLessons(13);

        $html = $this->get(route('shop.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="course-card-phase"', $html);
        $this->assertStringContainsString('Конец', $html);
    }

    /** @test */
    public function catalog_card_has_no_phase_badge_in_the_middle_of_the_course(): void
    {
        // Осталось 5 занятий — это уже не «Начало» и ещё не «Конец».
        $this->courseWithPastLessons(11);

        $html = $this->get(route('shop.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="course-card-phase"', $html);
    }
}
