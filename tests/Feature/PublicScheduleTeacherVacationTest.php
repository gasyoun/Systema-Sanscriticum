<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\PublicScheduleResource;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Services\TeacherVacation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * H4253: публичный фид помечает группу отпускной и по окну преподавателя,
 * а не только по групповому флагу H3790. Наружу — те же поля
 * (is_on_vacation / vacation_resume_date), потребители фида не меняются.
 */
class PublicScheduleTeacherVacationTest extends TestCase
{
    use RefreshDatabase;

    private function render(Schedule $schedule): array
    {
        return PublicScheduleResource::make($schedule)->toArray(new Request);
    }

    public function test_teacher_window_marks_group_on_vacation_with_resume_date(): void
    {
        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::create(['title' => 'Курс', 'slug' => 'crs-'.substr(md5(uniqid('', true)), 0, 10), 'teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Группа']);
        $course->groups()->attach($group->id);
        $teacher->forceFill([
            'on_vacation_from' => '2026-09-23',
            'on_vacation_until' => '2026-10-06',
        ])->save();
        $schedule = Schedule::create([
            'title' => 'Занятие',
            'start' => '2026-09-24 20:00:00',
            'group_id' => $group->id,
        ])->setRelation('course', $course)->setRelation('group', $group);

        $row = $this->render($schedule);

        $this->assertTrue($row['group']['is_on_vacation']);
        $this->assertSame('2026-10-06', $row['group']['vacation_resume_date']);
    }

    public function test_open_teacher_window_marks_vacation_without_resume_date(): void
    {
        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::create(['title' => 'Курс', 'slug' => 'crs-'.substr(md5(uniqid('', true)), 0, 10), 'teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Группа']);
        $course->groups()->attach($group->id);
        $teacher->forceFill(['on_vacation_from' => '2026-09-23'])->save();
        $schedule = Schedule::create([
            'title' => 'Занятие',
            'start' => '2026-10-01 20:00:00',
            'group_id' => $group->id,
        ])->setRelation('course', $course)->setRelation('group', $group);

        $row = $this->render($schedule);

        $this->assertTrue($row['group']['is_on_vacation']);
        $this->assertNull($row['group']['vacation_resume_date']);
    }

    public function test_outside_window_and_no_group_flag_means_regular(): void
    {
        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::create(['title' => 'Курс', 'slug' => 'crs-'.substr(md5(uniqid('', true)), 0, 10), 'teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Группа']);
        $course->groups()->attach($group->id);
        $teacher->forceFill([
            'on_vacation_from' => '2026-09-23',
            'on_vacation_until' => '2026-10-06',
        ])->save();
        $schedule = Schedule::create([
            'title' => 'Занятие',
            'start' => '2026-11-01 20:00:00',
            'group_id' => $group->id,
        ])->setRelation('course', $course)->setRelation('group', $group);

        $row = $this->render($schedule);

        $this->assertFalse($row['group']['is_on_vacation']);
        $this->assertNull($row['group']['vacation_resume_date']);
    }

    public function test_group_flag_still_wins_as_before(): void
    {
        $teacher = Teacher::create(['name' => 'Препод']);
        $course = Course::create(['title' => 'Курс', 'slug' => 'crs-'.substr(md5(uniqid('', true)), 0, 10), 'teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Группа']);
        $course->groups()->attach($group->id);
        $group->forceFill(['is_on_vacation' => true, 'vacation_resume_date' => '2026-09-30'])->save();
        $schedule = Schedule::create([
            'title' => 'Занятие',
            'start' => '2026-09-24 20:00:00',
            'group_id' => $group->id,
        ])->setRelation('course', $course)->setRelation('group', $group);

        $row = $this->render($schedule);

        $this->assertTrue($row['group']['is_on_vacation']);
        $this->assertSame('2026-09-30', $row['group']['vacation_resume_date']);
    }

    public function test_an_open_group_vacation_does_not_inherit_the_teachers_resume_date(): void
    {
        $teacher = Teacher::create(['name' => 'Синтетический преподаватель']);
        $course = Course::create([
            'title' => 'Синтетический курс',
            'slug' => 'synthetic-group-vacation-course',
            'teacher_id' => $teacher->id,
        ]);
        $group = Group::create(['name' => 'Синтетическая группа']);
        $course->groups()->attach($group->id);
        $teacher->forceFill([
            'on_vacation_from' => '2031-02-01',
            'on_vacation_until' => '2031-02-10',
        ])->save();

        $group->forceFill(['is_on_vacation' => true, 'vacation_resume_date' => null])->save();
        $schedule = Schedule::create([
            'title' => 'Синтетическое занятие',
            'start' => '2031-02-05 14:00:00',
            'group_id' => $group->id,
        ])->setRelation('group', $group)->setRelation('course', $course);

        $paused = $this->render($schedule);
        $this->assertTrue($paused['group']['is_on_vacation']);
        $this->assertNull($paused['group']['vacation_resume_date']);

        $group->forceFill(['vacation_resume_date' => '2031-02-20']);
        $dated = $this->render($schedule);
        $this->assertTrue($dated['group']['is_on_vacation']);
        $this->assertSame('2031-02-20', $dated['group']['vacation_resume_date']);

        $group->forceFill(['is_on_vacation' => false]);
        $teacherOnly = $this->render($schedule);
        $this->assertTrue($teacherOnly['group']['is_on_vacation']);
        $this->assertSame('2031-02-10', $teacherOnly['group']['vacation_resume_date']);
    }

    public function test_primary_teachers_load_in_one_query_and_public_vacation_fields_stay_correct(): void
    {
        Http::preventStrayRequests();
        $group = Group::create(['name' => 'Синтетическая группа каникул', 'min_size' => null]);
        $courses = [];
        $primaryIds = [];
        foreach (range(1, 8) as $number) {
            $primary = Teacher::create(['name' => 'Синтетический преподаватель '.$number]);
            $primaryIds[] = $primary->id;
            $course = Course::factory()->create([
                'title' => 'Синтетический курс '.$number,
                'teacher_id' => $primary->id,
                'is_visible' => true,
            ]);
            $course->groups()->attach($group->id);
            $courses[] = $course;
        }
        $co = Teacher::create(['name' => 'Синтетический со-преподаватель']);
        $co->forceFill([
            'on_vacation_from' => now()->subDay()->toDateString(),
            'on_vacation_until' => now()->addDays(5)->toDateString(),
        ])->save();
        $courses[0]->teachers()->attach($co->id);
        $courses[1]->teachers()->attach($co->id); // duplicated co-teacher still listed once.
        $schedule = Schedule::create([
            'title' => 'Синтетическое занятие',
            'course_id' => $courses[0]->id,
            'group_id' => $group->id,
            'start' => now()->addDays(2)->setTime(18, 0),
        ]);

        $expectedOrder = $group->fresh()->courses
            ->flatMap(fn ($course) => $course->allTeachers())
            ->unique('id')->values()->pluck('id')->all();
        $loaded = $group->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $ids = TeacherVacation::teachersOf($loaded)->pluck('id')->all();
            $this->assertTrue(TeacherVacation::covers($loaded, $schedule->start));
            $this->assertSame(now()->addDays(5)->toDateString(), TeacherVacation::resumeDate($loaded, $schedule->start)?->toDateString());
            $primaryQueries = collect(DB::getQueryLog())->filter(function ($entry): bool {
                $sql = str_replace(['"', chr(96)], '', $entry['query']);

                return preg_match('/\bfrom\s+teachers\b/i', $sql) === 1 && ! str_contains($sql, 'course_teacher');
            });
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertEqualsCanonicalizing([...$primaryIds, $co->id], $ids);
        $this->assertSame($expectedOrder, $ids);
        $this->assertCount(1, $primaryQueries);

        // A real synthetic guest API GET, only the first primary's course matches.
        $response = $this->getJson('/api/public/schedule?'.http_build_query(['teacher' => 'Синтетический преподаватель 1']))->assertOk();
        $response->assertJsonPath('data.0.course.slug', $courses[0]->slug);
        $response->assertJsonPath('data.0.group.is_on_vacation', true);
        $response->assertJsonPath('data.0.group.vacation_resume_date', now()->addDays(5)->toDateString());
    }
}
