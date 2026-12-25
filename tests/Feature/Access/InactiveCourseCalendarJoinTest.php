<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class InactiveCourseCalendarJoinTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_course_leaves_student_calendar_feed_and_join(): void
    {
        [$course, $student, $schedule] = $this->paidStudentWithUpcomingClass();
        $token = $student->calendarFeedToken()->token;

        $this->actingAs($student)->get('/calendar')
            ->assertOk()
            ->assertSee('Занятие архивного курса')
            ->assertSee(route('class.join', $schedule), false);

        $this->actingAs($student)->get(route('class.join', $schedule))
            ->assertRedirect('https://zoom.example.test/j/archived-join-secret');

        $course->update(['is_active' => false]);

        $this->actingAs($student)->get('/c/'.$course->slug)->assertNotFound();

        $this->actingAs($student)->get('/calendar')
            ->assertOk()
            ->assertDontSee('Занятие архивного курса')
            ->assertDontSee(route('class.join', $schedule), false)
            ->assertDontSee('archived-join-secret', false);

        $this->actingAs($student)->get(route('class.join', $schedule))
            ->assertForbidden();

        $signed = URL::signedRoute('class.join', [
            'schedule' => $schedule->id,
            'u' => $student->id,
            'source' => 'reminder',
        ]);
        $this->get($signed)->assertForbidden();

        $feed = $this->get('/calendar/feed/'.$student->id.'/'.$token.'.ics')->assertOk();
        $this->assertStringNotContainsString('archived-join-secret', $feed->getContent());
        $this->assertStringNotContainsString('Занятие архивного курса', $feed->getContent());
        $this->assertStringNotContainsString('Блок архивного курса', $feed->getContent());

        $this->actingAs($student)->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('Занятие архивного курса');
    }

    public function test_active_course_class_stays_on_the_student_calendar(): void
    {
        [, $student, $schedule] = $this->paidStudentWithUpcomingClass();

        $this->actingAs($student)->get('/calendar')
            ->assertOk()
            ->assertSee('Занятие архивного курса')
            ->assertSee(route('class.join', $schedule), false);
    }

    public function test_staff_can_still_join_an_archived_course_class(): void
    {
        [$course, , $schedule] = $this->paidStudentWithUpcomingClass();
        $course->update(['is_active' => false]);

        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        $this->actingAs($admin)->get(route('class.join', $schedule))
            ->assertRedirect('https://zoom.example.test/j/archived-join-secret');
    }

    /**
     * @return array{0: Course, 1: User, 2: Schedule}
     */
    private function paidStudentWithUpcomingClass(): array
    {
        $course = Course::factory()->create([
            'slug' => 'archived-calendar-course',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $group = Group::create(['name' => 'Поток архива']);
        $course->groups()->attach($group);
        CourseBlock::factory()->for($course)->withDates(now()->addDay(), now()->addDays(2))->create([
            'title' => 'Блок архивного курса',
        ]);

        $student = User::factory()->create();
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'status' => 'paid',
            'tariff' => 'full',
        ]);
        $student->groups()->syncWithoutDetaching([$group->id]);

        $schedule = Schedule::query()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Занятие архивного курса',
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHour(),
            'link' => 'https://zoom.example.test/j/archived-join-secret',
        ]);

        return [$course, $student, $schedule];
    }
}
