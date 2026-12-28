<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CalendarFeedTeacherRoleGateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Schedule}
     */
    private function linkedAccount(?string $role): array
    {
        $teacher = Teacher::factory()->create();
        $course = Course::factory()->create([
            'title' => 'Курс карточки',
            'teacher_id' => $teacher->id,
            'is_active' => true,
        ]);
        $group = Group::create(['name' => 'Поток карточки '.$teacher->id]);
        $course->groups()->attach($group->id);
        $schedule = Schedule::create([
            'title' => 'Закрытое занятие карточки',
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHours(2),
            'course_id' => $course->id,
            'group_id' => $group->id,
            'zoom_join_url' => 'https://zoom.example/j/role-gate-probe',
        ]);
        $user = User::factory()->create([
            'role' => $role,
            'teacher_id' => $teacher->id,
        ]);

        return [$user, $schedule];
    }

    #[Test]
    public function feed_omits_taught_groups_when_the_linked_card_has_no_teacher_role(): void
    {
        [$user] = $this->linkedAccount(null);
        $token = $user->calendarFeedToken()->token;

        $body = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Закрытое занятие карточки', $body);
        $this->assertStringNotContainsString('role-gate-probe', $body);
    }

    #[Test]
    public function teacher_role_still_receives_taught_group_classes(): void
    {
        [$user] = $this->linkedAccount('teacher');
        $token = $user->calendarFeedToken()->token;

        $body = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Закрытое занятие карточки', $body);
        $this->assertStringContainsString('role-gate-probe', $body);
    }

    #[Test]
    public function teacher_calendar_page_redirects_a_linked_card_without_the_teacher_role(): void
    {
        [$linked] = $this->linkedAccount(null);
        [$teacher] = $this->linkedAccount('teacher');

        $this->actingAs($linked)
            ->get(route('teacher.calendar'))
            ->assertRedirect(route('student.calendar'));

        $this->actingAs($teacher)
            ->get(route('teacher.calendar'))
            ->assertOk();
    }
}
