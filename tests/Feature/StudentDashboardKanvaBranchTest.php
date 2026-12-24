<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\User;
use App\Models\WebinarAttendance;
use App\Services\Schedule\TextbookScale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * H4641: student /dvaram должен рендерить канва-блок (H4435) без фатала.
 *
 * Регрессия 10-13.09.2026 (Sev-1, 43 ошибки / 9 студентов, ~3 дня): inline
 * `App\Models\Schedule::where(...)` внутри namespaced-файла резолвился PHP
 * ОТНОСИТЕЛЬНО текущего namespace → `App\Http\Controllers\App\Models\Schedule`
 * → fatal "Class not found" → 500 всем студентам с курсом-учебником.
 * Этот тест заводит ровно ту факстуру, при которой kanva-курсор
 * (StudentController, блок H4435) реально исполняется: курс с заголовком
 * семейства канвы + членство в группе + урок канвы + факт посещения.
 * На «сыром» коде с багом (см. PR #2516) тест краснеет с фаталом.
 */
class StudentDashboardKanvaBranchTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function dashboard_renders_200_for_student_with_kanva_family_course_and_attendance_fact(): void
    {
        $course = Course::factory()->create([
            'title' => 'Грамматика по Кочергиной — канва',
            'is_active' => true,
        ]);
        $this->assertSame(
            'kochergina',
            TextbookScale::courseFamilyPublic((string) $course->title),
            'Fixture course title must map to a canvas family, or the kanva branch is not exercised'
        );

        $group = Group::factory()->create(['name' => 'Канва fixture']);
        $course->groups()->attach($group->id);

        $student = User::factory()->create();
        $group->users()->attach($student->id);

        $day = now()->subDays(3);
        $schedule = Schedule::create([
            'title' => 'Занятие канвы (fixture)',
            'start' => $day->format('Y-m-d H:i:s'),
            'group_id' => $group->id,
            'course_id' => $course->id,
        ]);
        Lesson::create([
            'title' => 'Кочергина 1 (читка)',
            'course_id' => $course->id,
            'lesson_date' => $day->format('Y-m-d H:i:s'),
        ]);
        WebinarAttendance::create([
            'schedule_id' => $schedule->id,
            'user_id' => $student->id,
            'zoom_participant_uuid' => 'h4641-fixture',
            'name' => 'H4641',
            'joined_at' => $day,
            'duration_seconds' => 1800,
        ]);

        $response = $this->actingAs($student)->get(route('student.dashboard'));

        $response->assertOk();
        $canvas = $response->viewData('canvasByCourseId');
        $this->assertArrayHasKey($course->id, $canvas);
        $this->assertSame('kochergina', $canvas[$course->id]['family']);
        $this->assertSame(1, $canvas[$course->id]['student'], 'Student cursor should sit on kanva lesson 1');
    }

    public function test_dashboard_renders_kanva_for_a_course_shared_by_two_groups(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $course = Course::factory()->create([
            'title' => 'Грамматика по Кочергиной — два потока',
            'is_active' => true,
        ]);
        [$firstGroup, $secondGroup, $unrelatedGroup] = Group::factory()->count(3)->create()->all();
        $course->groups()->attach([$firstGroup->id, $secondGroup->id]);

        [$student, $otherStudent] = User::factory()->count(2)->create()->all();
        $secondGroup->users()->attach($student->id);
        $firstGroup->users()->attach($otherStudent->id);

        $firstDay = now()->subDays(5)->startOfDay();
        $secondDay = now()->subDays(4)->startOfDay();
        $thirdDay = now()->subDays(3)->startOfDay();
        foreach ([$firstDay, $secondDay, $thirdDay] as $index => $day) {
            Lesson::factory()->for($course)->create([
                'title' => 'Кочергина '.($index + 1).' (читка)',
                'lesson_date' => $day,
            ]);
        }

        foreach ([
            [$secondGroup, $student, $secondDay],
            [$firstGroup, $otherStudent, $thirdDay],
            [$unrelatedGroup, $student, $thirdDay],
        ] as $index => [$group, $attendee, $day]) {
            $schedule = Schedule::create([
                'title' => 'Занятие канвы',
                'start' => $day,
                'group_id' => $group->id,
                'course_id' => $group->is($unrelatedGroup) ? null : $course->id,
            ]);
            $attendance = WebinarAttendance::create([
                'schedule_id' => $schedule->id,
                'user_id' => $attendee->id,
                'zoom_participant_uuid' => 'kanva-two-groups-'.$index,
                'name' => 'Канва fixture',
                'joined_at' => $day,
                'duration_seconds' => 1800,
            ]);
            $attendance->forceFill(['created_at' => $day])->save();
        }

        $response = $this->actingAs($student)->get(route('student.dashboard'))->assertOk();
        $canvas = $response->viewData('canvasByCourseId')[$course->id];
        $this->assertSame('kochergina', $canvas['family']);
        $this->assertSame(3, $canvas['group']);
        $this->assertSame(2, $canvas['student']);
    }

    /** @test */
    public function dashboard_survives_student_without_kanva_courses(): void
    {
        // Обычный студент без курса-учебника: канва-ветка молчит, страница 200.
        $student = User::factory()->create();

        $this->actingAs($student)->get(route('student.dashboard'))->assertOk();
    }
}
