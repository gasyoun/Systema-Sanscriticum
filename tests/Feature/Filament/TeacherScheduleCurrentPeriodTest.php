<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ScheduleResource;
use App\Filament\Resources\ScheduleResource\Pages\ListSchedules;
use App\Models\Course;
use App\Models\Group;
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

final class TeacherScheduleCurrentPeriodTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_sees_current_meetings_until_their_explicit_or_default_end(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(Carbon::parse('2027-01-18 17:00:00'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'teacher@example.test']);
        $user = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $group = Group::factory()->create(['name' => 'Синтетическая группа']);
        $course->groups()->attach($group);

        $add = fn (string $title, string $start, ?string $end = null): Schedule => Schedule::withoutEvents(
            fn (): Schedule => Schedule::create([
                'title' => $title,
                'start' => '2027-01-18 '.$start,
                'end' => $end === null ? null : '2027-01-18 '.$end,
                'course_id' => $course->id,
                'group_id' => $group->id,
            ]),
        );
        $liveExplicit = $add('Текущее с концом', '16:45:00', '17:30:00');
        $liveDefault = $add('Текущее без конца', '15:10:00');
        $boundaryExplicit = $add('Текущая граница с концом', '16:15:00', '17:00:00');
        $boundaryDefault = $add('Текущая граница без конца', '15:00:00');
        $pastExplicit = $add('Закончилось раньше типовой длительности', '16:35:00', '16:50:00');
        $pastDefault = $add('Закончилось по типовой длительности', '14:59:00');
        $future = $add('Следующее занятие', '18:00:00');
        $active = [$liveExplicit, $liveDefault, $boundaryExplicit, $boundaryDefault];
        $past = [$pastExplicit, $pastDefault];

        $response = $this->actingAs($user)->get(ScheduleResource::getUrl())->assertOk();
        $response->assertSee($future->title)->assertDontSee($pastExplicit->title);
        foreach ($active as $meeting) {
            $this->assertTrue($meeting->isLive());
        }

        $table = Livewire::test(ListSchedules::class)
            ->assertCanSeeTableRecords([$future])
            ->assertCanNotSeeTableRecords($past);
        $this->assertEqualsCanonicalizing(
            array_map(fn (Schedule $meeting): int => (int) $meeting->id, [...$active, $future]),
            $table->instance()->getTableRecords()->modelKeys(),
        );
        $table->assertSee('LIVE');
        $response->assertSee($liveExplicit->title)->assertSee($liveDefault->title)->assertSee('LIVE');

        $table->filterTable('time_range', false)
            ->assertCanSeeTableRecords($past)
            ->assertCanNotSeeTableRecords([...$active, $future]);
        $table->filterTable('time_range', null)->assertCanSeeTableRecords([...$active, ...$past, $future]);
    }
}
