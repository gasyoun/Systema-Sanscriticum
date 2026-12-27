<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ScheduleResource\Pages\EditSchedule;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class ScheduleHostUrlHiddenTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_schedule_edit_page_omits_host_start_urls(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $teacher = Teacher::create(['name' => 'Teacher Host', 'email' => 'teacher-host@example.test']);
        $user = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'is_active' => true,
            'format' => 'live',
        ]);
        $group = Group::factory()->create(['name' => 'Host group']);
        $course->groups()->attach($group);

        $schedule = Schedule::withoutEvents(fn (): Schedule => Schedule::create([
            'title' => 'Paid class',
            'start' => now()->addDay(),
            'course_id' => $course->id,
            'group_id' => $group->id,
            'link' => 'https://zoom.example.test/j/join-only',
            'zoom_start_url' => 'https://zoom.example.test/s/host-secret-token',
            'zoom_join_url' => 'https://zoom.example.test/j/join-only',
        ]));
        $schedule->forceFill([
            'meeting_start_url' => 'https://zoom.example.test/s/meeting-host-secret',
        ])->saveQuietly();

        $this->actingAs($user);

        $html = $this->get('/admin/schedules/'.$schedule->id.'/edit')->assertOk()->getContent();
        $this->assertStringNotContainsString('host-secret-token', $html);
        $this->assertStringNotContainsString('meeting-host-secret', $html);
        $this->assertStringContainsString('join-only', $html);

        Livewire::test(EditSchedule::class, ['record' => $schedule->getRouteKey()])
            ->fillForm(['title' => 'Paid class renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $schedule->refresh();
        $this->assertSame('Paid class renamed', $schedule->title);
        $this->assertSame('https://zoom.example.test/s/host-secret-token', $schedule->zoom_start_url);
        $this->assertSame('https://zoom.example.test/s/meeting-host-secret', $schedule->meeting_start_url);
    }

    public function test_student_cabinet_pages_omit_host_start_urls(): void
    {
        $teacher = Teacher::create(['name' => 'Teacher Host', 'email' => 'teacher-host-student@example.test']);
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'is_active' => true,
            'format' => 'live',
        ]);
        $group = Group::factory()->create(['name' => 'Host student group']);
        $course->groups()->attach($group);

        Schedule::withoutEvents(fn (): Schedule => Schedule::create([
            'title' => 'Paid class',
            'start' => now()->addDay(),
            'course_id' => $course->id,
            'group_id' => $group->id,
            'link' => 'https://zoom.example.test/j/join-only',
            'zoom_start_url' => 'https://zoom.example.test/s/host-secret-token',
        ]));

        $student = User::factory()->create();
        $student->groups()->attach($group);
        $this->actingAs($student);

        $dashboard = $this->get('/dvaram')->assertOk()->getContent();
        $this->assertStringNotContainsString('host-secret-token', $dashboard);

        $coursePage = $this->get('/c/'.$course->slug)->assertOk()->getContent();
        $this->assertStringNotContainsString('host-secret-token', $coursePage);
    }
}
