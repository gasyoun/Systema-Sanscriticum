<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ScheduleResource\Pages\CreateSchedule;
use App\Filament\Resources\ScheduleResource\Pages\EditSchedule;
use App\Models\Schedule;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduleEndRangeValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
    }

    public static function invalidEnds(): array
    {
        return [
            'earlier' => ['2026-12-15 23:29:00'],
            'equal' => ['2026-12-15 23:30:00'],
        ];
    }

    #[DataProvider('invalidEnds')]
    public function test_create_rejects_an_end_that_does_not_follow_the_start(string $end): void
    {
        $form = Livewire::test(CreateSchedule::class)
            ->fillForm(['title' => 'Synthetic event', 'start' => '2026-12-15 23:30:00', 'end' => $end])
            ->call('create');

        $this->assertDatabaseMissing('schedules', ['title' => 'Synthetic event']);
        $form->assertHasFormErrors(['end' => 'after']);
    }

    public static function validEnds(): array
    {
        return [
            'optional' => [null],
            'next day' => ['2026-12-16 00:30:00'],
        ];
    }

    #[DataProvider('validEnds')]
    public function test_create_accepts_a_missing_end_or_an_overnight_lesson(?string $end): void
    {
        Livewire::test(CreateSchedule::class)
            ->fillForm(['title' => 'Synthetic event', 'start' => '2026-12-15 23:30:00', 'end' => $end])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('schedules', ['title' => 'Synthetic event', 'end' => $end]);
    }

    public function test_edit_cannot_move_the_start_past_an_unchanged_end(): void
    {
        $event = Schedule::create([
            'title' => 'Synthetic event',
            'start' => '2026-12-15 23:30:00',
            'end' => '2026-12-16 00:30:00',
        ]);

        $form = Livewire::test(EditSchedule::class, ['record' => $event->getRouteKey()])
            ->fillForm(['start' => '2026-12-16 01:00:00'])
            ->call('save');

        $this->assertSame('2026-12-15 23:30:00', $event->fresh()->start->toDateTimeString());
        $form->assertHasFormErrors(['end' => 'after']);
    }
}
