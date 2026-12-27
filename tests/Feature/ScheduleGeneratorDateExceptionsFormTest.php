<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ScheduleResource\Pages\ListSchedules;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use App\Support\Roles;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleGeneratorDateExceptionsFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_generator_form_applies_skipped_and_additional_dates(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 08:00:00', 'Europe/Moscow'));
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        $group = Group::factory()->create();

        Livewire::test(ListSchedules::class)
            ->callAction('generate', data: [
                'group_id' => $group->id,
                'title' => 'Synthetic series',
                'start_date' => '2026-12-15',
                'start_time' => '09:00',
                'total' => 3,
                'weekdays' => ['2'], // Tuesday
                'skip_dates' => [
                    ['date' => '2026-12-15'],
                    ['date' => '2026-12-17'],
                ],
                'add_dates' => [
                    ['date' => '2026-12-16'],
                    ['date' => '2026-12-17'],
                    ['date' => '2026-12-18'],
                ],
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(
            ['2026-12-16', '2026-12-18', '2026-12-22'],
            Schedule::where('group_id', $group->id)->orderBy('start')->get()
                ->map(fn (Schedule $lesson): string => $lesson->start->toDateString())->all(),
        );
    }
}
