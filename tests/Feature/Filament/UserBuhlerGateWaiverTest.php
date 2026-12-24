<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class UserBuhlerGateWaiverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_superadmin_sees_waiver_toggle(): void
    {
        $student = User::factory()->create();

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->assertFormFieldIsVisible('buhler_block_club_gate_waiver');
    }

    public function test_regular_admin_does_not_see_waiver_toggle(): void
    {
        $student = User::factory()->create();

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->assertFormFieldIsHidden('buhler_block_club_gate_waiver');
    }

    public function test_superadmin_can_grant_and_revoke_waiver(): void
    {
        $student = User::factory()->create(['global_status' => 'Обычный студент']);

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->fillForm(['buhler_block_club_gate_waiver' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue((bool) $student->fresh()->buhler_block_club_gate_waiver);

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->fillForm(['buhler_block_club_gate_waiver' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse((bool) $student->fresh()->buhler_block_club_gate_waiver);
    }

    public function test_regular_admin_cannot_set_waiver_even_by_tampering_with_form_state(): void
    {
        $student = User::factory()->create(['global_status' => 'Обычный студент']);

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->assertFormFieldIsHidden('buhler_block_club_gate_waiver')
            ->set('data.buhler_block_club_gate_waiver', true)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse((bool) $student->fresh()->buhler_block_club_gate_waiver);
    }

    public function test_regular_admin_editing_student_keeps_waiver_granted_by_superadmin(): void
    {
        $student = User::factory()->create([
            'name' => 'Старое имя',
            'global_status' => 'Обычный студент',
            'buhler_block_club_gate_waiver' => true,
        ]);

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->fillForm(['name' => 'Новое имя'])
            ->call('save')
            ->assertHasNoFormErrors();

        $student->refresh();

        $this->assertSame('Новое имя', $student->name);
        $this->assertTrue((bool) $student->buhler_block_club_gate_waiver);
    }
}
