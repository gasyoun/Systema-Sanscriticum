<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\TeacherResource\Pages\EditTeacher;
use App\Filament\Resources\TeacherVacationResource\Pages\ListTeacherVacations;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeacherVacationDateRangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
    }

    public static function forms(): array
    {
        return ['teacher profile' => ['profile'], 'vacation list' => ['list']];
    }

    private function submit(string $form, Teacher $teacher, ?string $from, ?string $until): Testable
    {
        $dates = ['on_vacation_from' => $from, 'on_vacation_until' => $until];

        return $form === 'profile'
            ? Livewire::test(EditTeacher::class, ['record' => $teacher->getRouteKey()])->fillForm($dates)->call('save')
            : Livewire::test(ListTeacherVacations::class)->callTableAction('edit', $teacher, data: $dates);
    }

    #[DataProvider('forms')]
    public function test_a_reversed_vacation_cannot_overwrite_the_existing_window(string $form): void
    {
        $teacher = Teacher::create(['name' => 'Practice teacher', 'on_vacation_from' => '2026-09-10', 'on_vacation_until' => '2026-09-18']);
        $edit = $this->submit($form, $teacher, '2026-09-15', '2026-09-12');

        $this->assertSame('2026-09-10', $teacher->refresh()->on_vacation_from?->toDateString());
        $this->assertSame('2026-09-18', $teacher->on_vacation_until?->toDateString());
        if ($form === 'profile') {
            $edit->assertHasFormErrors(['on_vacation_until' => 'after_or_equal']);
        } else {
            $edit->assertHasTableActionErrors(['on_vacation_until' => 'after_or_equal']);
        }
    }

    #[DataProvider('forms')]
    public function test_single_day_open_and_clear_actions_remain_valid(string $form): void
    {
        $teacher = Teacher::create(['name' => 'Practice teacher']);
        foreach ([['2026-09-12', '2026-09-12'], ['2026-09-12', null], [null, '2026-09-14'], [null, null]] as [$from, $until]) {
            $edit = $this->submit($form, $teacher, $from, $until);
            if ($form === 'profile') {
                $edit->assertHasNoFormErrors();
            } else {
                $edit->assertHasNoTableActionErrors();
            }
            $this->assertSame($from, $teacher->refresh()->on_vacation_from?->toDateString());
            $this->assertSame($until, $teacher->on_vacation_until?->toDateString());
        }
    }
}
