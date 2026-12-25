<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ScheduleResource\Pages\ListSchedules;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Schedule\DTO\GeneratorConfig;
use App\Services\Schedule\ScheduleGenerator;
use App\Support\Roles;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduleGeneratorPreservePastSessionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 13:30:00', 'Europe/Moscow'));
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function config(int $groupId, string $time, bool $preserve): GeneratorConfig
    {
        return new GeneratorConfig(
            groupId: $groupId,
            courseId: null,
            title: 'Synthetic series',
            startDate: Carbon::parse('2026-12-15'),
            startTime: $time,
            durationMinutes: 60,
            totalLessons: 1,
            startNumber: 1,
            startLessonIndex: 1,
            weekdays: [2, 3], // Tuesday / Wednesday
            template: '{TITLE}',
            skipDates: [],
            addDates: [],
            link: null,
            preserve: $preserve,
        );
    }

    private function existing(int $groupId, string $time, bool $overview = false): Schedule
    {
        $start = Carbon::parse('2026-12-15 '.$time);

        return Schedule::create([
            'group_id' => $groupId,
            'title' => 'Original slot',
            'start' => $start,
            'end' => $start->copy()->addHour(),
            'is_overview' => $overview,
        ]);
    }

    public function test_preserve_keeps_completed_and_in_progress_lessons_with_their_original_ids(): void
    {
        $group = Group::factory()->create();
        $completed = $this->existing($group->id, '09:00', overview: true);
        $inProgress = $this->existing($group->id, '13:00');
        $obsoleteFuture = $this->existing($group->id, '18:00');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        Livewire::test(ListSchedules::class)
            ->callAction('generate', data: [
                'group_id' => $group->id,
                'title' => 'Synthetic series',
                'start_date' => '2026-12-15',
                'start_time' => '09:00',
                'total' => 1,
                'weekdays' => ['2', '3'],
                'overview_date' => '2026-12-15',
            ])
            ->assertHasNoActionErrors();

        $this->assertNotSoftDeleted($completed);
        $this->assertNotSoftDeleted($inProgress);
        $this->assertSoftDeleted($obsoleteFuture);
        $this->assertDatabaseHas('schedules', [
            'group_id' => $group->id, 'start' => '2026-12-16 09:00:00', 'deleted_at' => null,
        ]);
        $this->assertSame(3, Schedule::where('group_id', $group->id)->count());
    }

    public static function timeBoundaries(): array
    {
        return [
            'exact start is no longer future' => ['13:30', true, true, '2026-12-16'],
            'next minute is still replaceable' => ['13:31', true, false, '2026-12-15'],
            'full regeneration can replace the past' => ['09:00', false, false, '2026-12-15'],
        ];
    }

    #[DataProvider('timeBoundaries')]
    public function test_replacement_boundary(string $time, bool $preserve, bool $keepOriginal, string $day): void
    {
        $group = Group::factory()->create();
        $original = $this->existing($group->id, $time);

        $created = app(ScheduleGenerator::class)->generate($this->config($group->id, $time, $preserve));

        $this->assertSame($keepOriginal, Schedule::whereKey($original->getKey())->exists());
        $this->assertSame($day.' '.$time, $created->sole()->start->format('Y-m-d H:i'));
    }
}
