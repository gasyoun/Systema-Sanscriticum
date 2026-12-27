<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Schedule\ScheduleMover;
use App\Services\StudentPulseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class StudentPulseScheduleWindowTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $asOf;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->asOf = Carbon::parse('2026-10-15 12:00:00');
        $this->travelTo($this->asOf->copy()->addDay());
        $this->group = $this->paidGroup('Учебный поток');
    }

    private function paidGroup(string $name): Group
    {
        $student = User::factory()->create();
        $group = Group::create(['name' => $name]);
        Course::factory()->create(['title' => $name])->groups()->attach($group);
        $group->users()->attach($student);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $student->id, 'amount' => 1000, 'status' => 'paid',
            'created_at' => $this->asOf->copy()->subWeek(),
        ]));

        return $group;
    }

    private function lesson(Carbon $start, ?Group $group = null): Schedule
    {
        return Schedule::withoutEvents(fn () => Schedule::create([
            'title' => 'Учебное занятие', 'group_id' => ($group ?? $this->group)->id, 'start' => $start,
        ]));
    }

    public function test_a_reschedule_outside_the_window_no_longer_marks_the_group_as_learning_now(): void
    {
        $service = app(StudentPulseService::class);
        $lesson = $this->lesson($this->asOf->copy()->addWeek());
        $this->lesson($this->asOf->copy()->addDays(2), $this->paidGroup('Соседний поток'));
        $this->assertSame(2, $service->snapshot($this->asOf)['learning_and_paying']);

        app(ScheduleMover::class)->reschedule($lesson, $this->asOf->copy()->addMonths(6));
        $after = $service->snapshot($this->asOf);
        $this->assertSame(1, $after['learning_and_paying']);
        $this->assertSame(2, $after['paid_90d']);
        $this->assertContains('учится в живой группе (занятие ±14 дн) И платил ≤90 дн — 1', $service->linesFromSnapshot($after));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_the_two_boundaries_are_inclusive_relative_to_the_report_date(): void
    {
        $service = app(StudentPulseService::class);
        foreach ([
            [$this->asOf->copy()->subDays(14)->subSecond(), 0],
            [$this->asOf->copy()->subDays(14), 1],
            [$this->asOf->copy()->addDays(14), 1],
            [$this->asOf->copy()->addDays(14)->addSecond(), 0],
        ] as [$start, $count]) {
            $lesson = $this->lesson($start);
            $this->assertSame($count, $service->snapshot($this->asOf)['learning_and_paying'], $start->toDateTimeString());
            $lesson->deleteQuietly();
        }

        $this->assertSame(0, $service->snapshot($this->asOf)['learning_and_paying']);
    }
}
