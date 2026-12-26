<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsCardResource\Pages\ListSrsCards;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class SrsCardImportDeckGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_import_a_card_into_a_students_private_deck(): void
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $deck = $this->privateDeck(User::factory()->create(['is_admin' => false]));
        $teacher = $this->teacher();

        Livewire::actingAs($teacher)
            ->test(ListSrsCards::class)
            ->callAction('import', data: [
                'file' => UploadedFile::fake()->createWithContent('cards.csv', "deck_id,translation\n{$deck->id},Чужая карточка\n"),
                'columnMap' => [
                    'deck_id' => 'deck_id',
                    'translation' => 'translation',
                ],
            ]);

        $this->assertSame(0, SrsCard::query()->where('deck_id', $deck->id)->count());
        $import = Import::query()->sole();
        $this->assertSame(0, $import->successful_rows);
        $this->assertSame(1, $import->getFailedRowsCount());
    }

    public function test_teacher_can_import_a_card_into_a_system_deck(): void
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $deck = $this->systemDeck();
        $teacher = $this->teacher();

        Livewire::actingAs($teacher)
            ->test(ListSrsCards::class)
            ->callAction('import', data: [
                'file' => UploadedFile::fake()->createWithContent('cards.csv', "deck_id,translation\n{$deck->id},Системная карточка\n"),
                'columnMap' => [
                    'deck_id' => 'deck_id',
                    'translation' => 'translation',
                ],
            ]);

        $card = SrsCard::query()->where('deck_id', $deck->id)->sole();
        $this->assertSame('Системная карточка', $card->fields['translation']);
    }

    public function test_admin_can_still_import_a_card_into_a_students_private_deck(): void
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $deck = $this->privateDeck(User::factory()->create(['is_admin' => false]));
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        Livewire::actingAs($admin)
            ->test(ListSrsCards::class)
            ->callAction('import', data: [
                'file' => UploadedFile::fake()->createWithContent('cards.csv', "deck_id,translation\n{$deck->id},Карточка поддержки\n"),
                'columnMap' => [
                    'deck_id' => 'deck_id',
                    'translation' => 'translation',
                ],
            ]);

        $this->assertSame(1, SrsCard::query()->where('deck_id', $deck->id)->count());
    }

    private function teacher(): User
    {
        $profile = Teacher::factory()->create();

        return User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $profile->id,
        ]);
    }

    private function privateDeck(User $owner): SrsDeck
    {
        return SrsDeck::query()->create([
            'user_id' => $owner->id,
            'note_type_id' => $this->noteType()->id,
            'name' => 'Личная колода',
            'slug' => 'private-import-'.$owner->id,
            'language' => 'sa',
            'visibility' => 'private',
        ]);
    }

    private function systemDeck(): SrsDeck
    {
        return SrsDeck::query()->create([
            'note_type_id' => $this->noteType()->id,
            'name' => 'Системная колода',
            'slug' => 'system-import-deck',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
    }

    private function noteType(): SrsNoteType
    {
        return SrsNoteType::query()->firstOrCreate(
            ['key' => 'srs_import_gate'],
            [
                'name' => 'Импорт',
                'language' => 'sa',
                'fields' => ['translation'],
            ],
        );
    }
}
