<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ScheduleResource;
use App\Filament\Widgets\ScheduleCalendarWidget;
use App\Models\Course;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class CoTeacherCalendarScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function lesson(Course $course, string $start, string $title): Schedule
    {
        return Schedule::create(['title' => $title, 'course_id' => $course->id, 'start' => $start]);
    }

    public function test_a_co_teacher_can_read_the_same_assigned_course_in_the_list_and_calendar(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-05-04 08:00', 'Europe/Moscow'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $teacher = Teacher::create(['name' => 'Practice teacher']);
        $lead = Teacher::create(['name' => 'Course lead']);
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $own = Course::factory()->create(['teacher_id' => $teacher->id]);
        $joint = Course::factory()->create(['teacher_id' => $lead->id]);
        $joint->teachers()->attach($teacher);
        $other = Course::factory()->create(['teacher_id' => $lead->id]);
        $primary = $this->lesson($own, '2026-05-05 09:00', 'Primary calendar lesson');
        $shared = $this->lesson($joint, '2026-05-05 12:00', 'Joint calendar lesson');
        $this->lesson($other, '2026-05-05 12:00', 'Another timetable');
        $this->lesson($joint, '2026-05-06 00:00', 'Next visible day');

        $this->get(ScheduleResource::getUrl('index'))->assertOk()
            ->assertSee($primary->title)->assertSee($shared->title)->assertDontSee('Another timetable');
        $events = array_column(Livewire::test(ScheduleCalendarWidget::class)->instance()->fetchEvents([
            'start' => '2026-05-05T00:00:00+03:00',
            'end' => '2026-05-06T00:00:00+03:00',
            'timezone' => 'Europe/Moscow',
        ]), null, 'id');
        $this->assertEqualsCanonicalizing([$primary->id, $shared->id], array_keys($events));
        $this->assertArrayNotHasKey('editable', $events[$primary->id]);
        $this->assertArrayNotHasKey('url', $events[$primary->id]);
        $this->assertFalse($events[$shared->id]['editable']);
        $this->get($events[$shared->id]['url'])->assertOk()
            ->assertSee($shared->title)->assertDontSee($primary->title);
    }
}
