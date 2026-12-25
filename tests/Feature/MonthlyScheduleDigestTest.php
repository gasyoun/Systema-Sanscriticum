<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Services\MonthlyScheduleDigest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MonthlyScheduleDigestTest extends TestCase
{
    use RefreshDatabase;

    private function digest(): MonthlyScheduleDigest
    {
        return app(MonthlyScheduleDigest::class);
    }

    /** @test */
    public function it_lists_course_running_this_month_with_teacher_schedule_and_link(): void
    {
        $teacher = Teacher::create(['name' => 'Кочергина', 'email' => 'k@example.test']);
        $course = Course::factory()->create([
            'is_active' => true, 'is_visible' => true, 'slug' => 'kurs-a', 'title' => 'Курс А',
            'teacher_id' => $teacher->id,
        ]);
        CourseBlock::factory()->for($course)
            ->withDates(now()->startOfMonth(), now()->endOfMonth())
            ->create(['number' => 1]);
        Schedule::create([
            'title' => 'Занятие',
            'course_id' => $course->id,
            'start' => now()->startOfMonth()->addDays(2)->setTime(14, 0),
            'end' => now()->startOfMonth()->addDays(2)->setTime(15, 30),
        ]);

        $courses = $this->digest()->courses();

        $this->assertCount(1, $courses);
        $this->assertSame('Курс А', $courses[0]['title']);
        $this->assertSame('Кочергина', $courses[0]['teacher']);
        $this->assertStringContainsString('14:00', (string) $courses[0]['schedule']);
        $this->assertStringContainsString('kurs-a', (string) $courses[0]['url']);

        $this->assertStringContainsString('Курс А', $this->digest()->textTelegram());
        $this->assertStringContainsString('kurs-a', $this->digest()->textVk());
        $this->assertStringContainsString('ревнителей санскрита', $this->digest()->textTelegram());
    }

    /** @test */
    public function it_excludes_courses_not_running_this_month_and_hidden_ones(): void
    {
        // Блок в прошлом месяце, не is_current → не идёт сейчас.
        $past = Course::factory()->create(['is_active' => true, 'is_visible' => true, 'slug' => 'past', 'title' => 'Прошлый']);
        CourseBlock::factory()->for($past)
            ->withDates(now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth())
            ->create(['number' => 1]);

        // Идёт в этом месяце, но скрыт с витрины → не постим.
        $hidden = Course::factory()->create(['is_active' => true, 'is_visible' => false, 'slug' => 'hidden', 'title' => 'Скрытый']);
        CourseBlock::factory()->for($hidden)
            ->withDates(now()->startOfMonth(), now()->endOfMonth())
            ->create(['number' => 1]);

        $this->assertSame([], $this->digest()->courses());
    }

    public function test_monthly_digest_includes_group_only_slots_without_double_counting_direct_matches(): void
    {
        $this->travelTo(Carbon::parse('2031-02-01 09:00:00', 'Europe/Moscow'));
        $make = function (string $title, bool $visible = true): Course {
            $course = Course::factory()->create(['title' => $title, 'is_active' => true, 'is_visible' => $visible]);
            CourseBlock::factory()->for($course)->withDates(now()->startOfMonth(), now()->endOfMonth())->create(['number' => 1]);

            return $course;
        };
        $a = $make('Fixture A');
        $b = $make('Fixture B');
        $direct = $make('Fixture C');
        $hidden = $make('Fixture Hidden', false);
        $group = Group::create(['name' => 'Fixture shared group']);
        $group->courses()->attach([$a->id, $b->id]);
        $hiddenGroup = Group::create(['name' => 'Fixture hidden group']);
        $hiddenGroup->courses()->attach($hidden->id);

        foreach ([
            [null, $group->id, '2031-02-04 14:30:00'],
            [$a->id, $group->id, '2031-02-04 14:30:00'],
            [$a->id, null, '2031-02-06 15:00:00'],
            [$direct->id, null, '2031-02-07 18:45:00'],
            [null, $hiddenGroup->id, '2031-02-08 17:00:00'],
            [null, $group->id, '2031-03-01 09:00:00'],
        ] as [$courseId, $groupId, $start]) {
            Schedule::create(['title' => 'Синтетическое занятие', 'course_id' => $courseId, 'group_id' => $groupId, 'start' => $start]);
        }

        $courses = collect($this->digest()->courses())->keyBy('title');
        $this->assertSame(['Fixture A', 'Fixture B', 'Fixture C'], $courses->keys()->all());
        $aSlots = (string) $courses['Fixture A']['schedule'];
        $bSlots = (string) $courses['Fixture B']['schedule'];
        $cSlots = (string) $courses['Fixture C']['schedule'];
        $this->assertSame(1, substr_count($aSlots, '14:30'));
        $this->assertStringContainsString('15:00', $aSlots);
        $this->assertSame(1, substr_count($bSlots, '14:30'));
        $this->assertStringNotContainsString('15:00', $bSlots);
        $this->assertStringContainsString('18:45', $cSlots);
        $this->assertStringNotContainsString('14:30', $cSlots);
        $allSlots = $aSlots.' '.$bSlots.' '.$cSlots;
        $this->assertStringNotContainsString('17:00', $allSlots);
        $this->assertStringNotContainsString('09:00', $allSlots);
    }
}
