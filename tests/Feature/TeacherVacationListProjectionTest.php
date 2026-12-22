<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\TeacherVacationResource;
use App\Filament\Resources\TeacherVacationResource\Pages\ListTeacherVacations;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherVacationListProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_vacation_list_hydrates_only_displayed_teacher_attributes(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->travelTo(now()->startOfDay());
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $onVacation = Teacher::create(['name' => 'Учебный преподаватель с каникулами']);
        $onVacation->forceFill([
            'on_vacation_from' => now()->subDay()->toDateString(),
            'on_vacation_until' => now()->addDay()->toDateString(),
        ])->save();
        $openVacation = Teacher::create(['name' => 'Учебный преподаватель без даты выхода']);
        $openVacation->forceFill(['on_vacation_from' => now()->toDateString()])->save();
        $regular = Teacher::create(['name' => 'Учебный преподаватель без каникул']);
        $teachers = [$onVacation, $openVacation, $regular];
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($manager)->get(TeacherVacationResource::getUrl('index'))->assertOk()
            ->assertSeeText($onVacation->name)
            ->assertSeeText($openVacation->name)
            ->assertSeeText($regular->name)
            ->assertSeeText('На каникулах')
            ->assertSeeText('Занятия идут')
            ->assertSeeText('уточняется');
        $component = Livewire::test(ListTeacherVacations::class)->assertCanSeeTableRecords($teachers);
        $rows = $component->instance()->getTableRecords();
        foreach ($teachers as $teacher) {
            $row = $rows->firstWhere('id', $teacher->id);
            $this->assertSame($teacher->name, $row->name);
            $this->assertSame($teacher->isOnVacationOn(now()), $row->isOnVacationOn(now()));
            $this->assertEqualsCanonicalizing(['id', 'name', 'on_vacation_from', 'on_vacation_until'], array_keys($row->getAttributes()));
        }
        // The separate record resolution used by the edit action is unchanged.
        $resolved = $component->instance()->getTableRecord((string) $onVacation->id);
        $this->assertSame($onVacation->fresh()->getAttributes(), $resolved->getAttributes());
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
