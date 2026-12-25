<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeacherVacationCombinedWindowTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(string $name, ?string $from = null, ?string $until = null): Teacher
    {
        $teacher = Teacher::create(['name' => $name]);
        $teacher->forceFill(['on_vacation_from' => $from, 'on_vacation_until' => $until])->save();

        return $teacher;
    }

    private function timetable(string $groupName, Teacher $primary, ?Teacher $co, string $date): void
    {
        $group = Group::create(['name' => $groupName]);
        $course = Course::factory()->create(['teacher_id' => $primary->id, 'is_visible' => true]);
        $course->groups()->attach($group);
        if ($co !== null) {
            $course->teachers()->attach($co);
        }
        Schedule::create(['course_id' => $course->id, 'group_id' => $group->id, 'title' => 'Practice', 'start' => $date.' 15:00:00']);
    }

    public static function vacationWindows(): array
    {
        return [
            'co-teacher returns first' => ['2026-09-05', '2026-09-18', '2026-09-05', '2026-09-12', '2026-09-10', true, '2026-09-18'],
            'primary returns first' => ['2026-09-05', '2026-09-12', '2026-09-05', '2026-09-18', '2026-09-10', true, '2026-09-18'],
            'primary return unknown' => ['2026-09-05', null, '2026-09-05', '2026-09-12', '2026-09-10', true, null],
            'co-teacher return unknown' => ['2026-09-05', '2026-09-12', '2026-09-05', null, '2026-09-10', true, null],
            'next window is adjacent' => ['2026-09-05', '2026-09-12', '2026-09-13', '2026-09-18', '2026-09-10', true, '2026-09-18'],
            'separate future absence does not extend this one' => ['2026-09-05', '2026-09-12', '2026-09-14', null, '2026-09-10', true, '2026-09-12'],
            'last day is inclusive' => ['2026-09-05', '2026-09-12', '2026-09-05', '2026-09-18', '2026-09-18', true, '2026-09-18'],
            'following day is not covered' => ['2026-09-05', '2026-09-12', '2026-09-05', '2026-09-18', '2026-09-19', false, null],
        ];
    }

    #[DataProvider('vacationWindows')]
    public function test_the_public_timetable_reports_the_group_vacation_not_the_first_teacher(
        string $primaryFrom, ?string $primaryUntil, string $coFrom, ?string $coUntil, string $date, bool $covered, ?string $until,
    ): void {
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-09-01 12:00', 'Europe/Moscow'));
        $this->timetable('Joint class', $this->teacher('Primary', $primaryFrom, $primaryUntil), $this->teacher('Co-teacher', $coFrom, $coUntil), $date);
        $this->timetable('Other class', $this->teacher('Other teacher'), null, $date);

        $data = collect($this->getJson('/api/public/schedule')->assertOk()->json('data'))->keyBy('group.name');
        $this->assertSame($covered, $data['Joint class']['group']['is_on_vacation']);
        $this->assertSame($until, $data['Joint class']['group']['vacation_resume_date']);
        $this->assertFalse($data['Other class']['group']['is_on_vacation']);
        $this->assertNull($data['Other class']['group']['vacation_resume_date']);
    }
}
