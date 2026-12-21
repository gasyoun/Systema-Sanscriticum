<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicCourseFullScheduleNoScriptTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('schedules')]
    public function test_schedule_keeps_one_set_of_dates_with_a_noscript_fallback(array $dates, int $pastRows): void
    {
        config(['features.schedule_full_post' => true]);
        $this->travelTo(Carbon::parse('2030-01-03 12:00:00', 'Europe/Moscow'));

        $course = Course::factory()->create(['title' => 'Синтетический курс', 'is_visible' => true, 'is_active' => true]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        foreach ($dates as $date) {
            Schedule::create([
                'title' => 'Синтетическое занятие',
                'course_id' => $course->id,
                'group_id' => $group->id,
                'start' => Carbon::parse($date.' 13:15:00', 'Europe/Moscow'),
            ]);
        }

        $response = $this->get(route('shop.course.show', $course->slug))->assertOk();
        $html = new Crawler($response->getContent());

        $section = $html->filter('#full-schedule');
        $this->assertCount(1, $section);
        $this->assertSame('{ open: false }', $section->attr('x-data'));
        $this->assertCount(1, $section->filter('button[aria-controls="full-schedule-body"]'));
        $this->assertSame('Полное расписание курса', $section->filter('noscript h2')->text());

        $body = $section->filter('#full-schedule-body[x-cloak][x-show="open"]');
        $this->assertCount(1, $body);
        $this->assertCount(1, $body->filter('button.fs-toggle'));
        $this->assertCount($pastRows, $body->filter('.fs-past[hidden] time'));
        $this->assertCount(count($dates), $section->filter('time'));
        $this->assertSame(
            array_map(fn (string $date): string => (string) Carbon::parse($date.' 13:15:00', 'Europe/Moscow')->timestamp, $dates),
            $body->filter('time')->each(fn (Crawler $time): ?string => $time->attr('data-msk-timestamp'))
        );

        $fallbackCss = implode(' ', $html->filter('head noscript style')->each(fn (Crawler $style): string => $style->text()));
        $this->assertStringContainsString('#full-schedule-body[x-cloak] { display: block !important; }', $fallbackCss);
        $this->assertStringContainsString('#full-schedule-body .fs-past[hidden] { display: inline !important; }', $fallbackCss);
    }

    public static function schedules(): array
    {
        return [
            'mixed' => [['2030-01-02', '2030-01-05', '2030-01-12'], 1],
            'past only' => [['2030-01-01', '2030-01-02'], 2],
        ];
    }
}
