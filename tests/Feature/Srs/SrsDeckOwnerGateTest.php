<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsDeckResource\Pages\CreateSrsDeck;
use App\Filament\Resources\SrsDeckResource\Pages\EditSrsDeck;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class SrsDeckOwnerGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_create_form_does_not_list_a_student_as_deck_owner(): void
    {
        [$teacherUser, $student, $noteType] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $html = Livewire::actingAs($teacherUser)
            ->test(CreateSrsDeck::class)
            ->assertSuccessful()
            ->html();

        $this->assertStringNotContainsString($student->name, $html);
        $this->assertNotNull($noteType->id);
    }

    public function test_teacher_cannot_save_a_private_deck_owned_by_a_student(): void
    {
        [$teacherUser, $student, $noteType] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(CreateSrsDeck::class)
            ->fillForm([
                'note_type_id' => $noteType->id,
                'name' => 'Колода чужого студента',
                'slug' => 'foreign-student-deck',
                'language' => 'sa',
                'visibility' => 'private',
                'user_id' => $student->id,
            ])
            ->call('create')
            ->assertHasFormErrors(['user_id']);

        $this->assertDatabaseMissing('srs_decks', ['slug' => 'foreign-student-deck']);
    }

    public function test_teacher_can_save_a_private_deck_owned_by_themselves(): void
    {
        [$teacherUser, , $noteType] = $this->fixture();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(CreateSrsDeck::class)
            ->fillForm([
                'note_type_id' => $noteType->id,
                'name' => 'Своя колода преподавателя',
                'slug' => 'own-teacher-deck',
                'language' => 'sa',
                'visibility' => 'private',
                'user_id' => $teacherUser->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('srs_decks', [
            'slug' => 'own-teacher-deck',
            'user_id' => $teacherUser->id,
            'visibility' => 'private',
        ]);
    }

    public function test_teacher_cannot_reassign_a_deck_to_a_student(): void
    {
        [$teacherUser, $student, $noteType] = $this->fixture();
        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Публичная колода',
            'slug' => 'public-teacher-deck',
            'language' => 'sa',
            'visibility' => 'public',
            'user_id' => null,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->fillForm([
                'user_id' => $student->id,
                'visibility' => 'private',
            ])
            ->call('save')
            ->assertHasFormErrors(['user_id']);

        $this->assertNull($deck->fresh()->user_id);
        $this->assertSame('public', $deck->fresh()->visibility);
    }

    public function test_admin_can_assign_a_deck_to_a_student(): void
    {
        [, $student, $noteType] = $this->fixture();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(CreateSrsDeck::class)
            ->fillForm([
                'note_type_id' => $noteType->id,
                'name' => 'Колода студента от админа',
                'slug' => 'admin-student-deck',
                'language' => 'sa',
                'visibility' => 'private',
                'user_id' => $student->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('srs_decks', [
            'slug' => 'admin-student-deck',
            'user_id' => $student->id,
        ]);
    }

    /**
     * @return array{0: User, 1: User, 2: SrsNoteType}
     */
    private function fixture(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
            'name' => 'Преподаватель колод',
        ]);
        $student = User::factory()->create(['name' => 'Секретный Студент Колоды']);
        $noteType = SrsNoteType::create([
            'key' => 'owner-gate',
            'name' => 'Owner gate',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);

        return [$teacherUser, $student, $noteType];
    }
}
