<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PathwayScheduleMeaningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-15 12:00:00');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function grammarCourse(): Course
    {
        return Course::factory()->create([
            'title' => 'Грамматика: тестовый поток',
            'format' => 'enrolling',
        ]);
    }

    private function lesson(Course $course, string $date, bool $overview = false, ?Group $group = null): void
    {
        $start = Carbon::parse($date.' 10:00:00');
        Schedule::create([
            'course_id' => $group ? null : $course->id,
            'group_id' => $group?->id,
            'title' => $overview ? 'Обзорная встреча' : 'Учебное занятие',
            'start' => $start,
            'end' => $start->copy()->addHour(),
            'is_overview' => $overview,
        ]);
    }

    private function track(Course $course): Crawler
    {
        $page = new Crawler($this->get('/online/put')->assertOk()->getContent());
        $track = $page->filter('[data-pathway-track="grammar"]');
        $this->assertSame(route('shop.course.show', $course->slug), $track->selectLink('К курсу')->attr('href'));

        return $track;
    }

    private function courseCadenceText(Course $course): string
    {
        $page = new Crawler($this->get(route('shop.course.show', $course->slug))->assertOk()->getContent());

        return $page->filter('[data-testid="course-hero-cadence"]')->text();
    }

    public function test_the_next_lesson_of_a_started_course_is_not_a_new_intake(): void
    {
        $course = $this->grammarCourse();
        foreach (['2027-02-01', '2027-02-08', '2027-02-20'] as $date) {
            $this->lesson($course, $date);
        }

        $track = $this->track($course)->text();
        $detail = $this->courseCadenceText($course);
        $this->assertStringContainsString('Ближайшее занятие — 20 февраля', $detail);
        $this->assertStringContainsString('осталось 1 занятие из 3', $detail);
        $this->assertStringContainsString('Ближайшее занятие: 20 февраля 2027', $track);
        $this->assertStringNotContainsString('Ближайший поток', $track);
    }

    public function test_an_overview_is_distinct_from_the_first_regular_lesson(): void
    {
        $course = $this->grammarCourse();
        $this->lesson($course, '2027-02-17', overview: true);
        $this->lesson($course, '2027-03-01');

        $overviewTrack = $this->track($course)->text();
        $this->assertStringContainsString('Обзорное занятие — 17 февраля', $this->courseCadenceText($course));
        $this->assertStringContainsString('Обзорное занятие: 17 февраля 2027', $overviewTrack);
        $this->assertStringNotContainsString('Ближайший поток', $overviewTrack);

        Carbon::setTestNow('2027-02-18 12:00:00');
        $this->assertStringContainsString('Ближайший поток: 01 марта 2027', $this->track($course)->text());
        $this->assertStringContainsString('Ближайшее занятие — 1 марта', $this->courseCadenceText($course));
    }

    public function test_a_future_first_lesson_of_another_stream_is_a_real_start(): void
    {
        $course = $this->grammarCourse();
        $older = Group::factory()->create();
        $newer = Group::factory()->create();
        $course->groups()->attach([$older->id, $newer->id]);
        $this->lesson($course, '2027-02-01', group: $older);
        $this->lesson($course, '2027-02-25', group: $older);
        $this->lesson($course, '2027-02-20', group: $newer);
        $this->lesson($course, '2027-02-27', group: $newer);

        $this->assertStringContainsString('Ближайший поток: 20 февраля 2027', $this->track($course)->text());
        $this->assertStringContainsString('Ближайшее занятие — 20 февраля', $this->courseCadenceText($course));

        Carbon::setTestNow('2027-02-20 10:00:00');
        $track = $this->track($course)->text();
        $this->assertStringContainsString('Ближайшее занятие: 20 февраля 2027', $track);
        $this->assertStringNotContainsString('Ближайший поток', $track);
    }

    public function test_an_empty_or_finished_calendar_does_not_invent_an_intake_date(): void
    {
        $course = $this->grammarCourse();
        foreach ([false, true] as $hasPastLesson) {
            if ($hasPastLesson) {
                $this->lesson($course, '2027-02-01');
            }
            $track = $this->track($course)->text();
            $this->assertStringNotContainsString('Ближайший поток', $track);
            $this->assertStringNotContainsString('Ближайшее занятие', $track);
            $this->assertStringNotContainsString('Обзорное занятие', $track);
        }
    }
}
