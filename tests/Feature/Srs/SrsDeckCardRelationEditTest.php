<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsDeckResource\Pages\EditSrsDeck;
use App\Filament\Resources\SrsDeckResource\RelationManagers\CardsRelationManager;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsDeckCardRelationEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_edit_in_the_deck_preserves_imported_fields(): void
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));

        $noteType = SrsNoteType::create([
            'key' => 'card-relation-edit-fixture',
            'name' => 'Поля тестовой карточки',
            'language' => 'sa',
            'fields' => ['devanagari', 'iast', 'cyrillic', 'translation', 'audio', 'image', 'alt_answers'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Учебная колода',
            'slug' => 'card-relation-edit-fixture',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        $fields = [
            'devanagari' => 'धर्म',
            'iast' => 'dharma',
            'cyrillic' => 'дхарма',
            'translation' => 'старый перевод',
            'audio' => 'srs-media/anki/synthetic/test.mp3',
            'image' => 'srs-media/anki/synthetic/test.png',
            'alt_answers' => ['закон', 'долг'],
        ];
        $card = $deck->cards()->create([
            'direction' => 'back_front',
            'fields' => $fields,
        ]);

        Livewire::test(CardsRelationManager::class, [
            'ownerRecord' => $deck,
            'pageClass' => EditSrsDeck::class,
        ])
            ->assertCanSeeTableRecords([$card])
            ->assertTableActionVisible('edit', $card)
            ->mountTableAction('edit', $card)
            ->assertTableActionDataSet([
                'direction' => 'back_front',
                'fields' => ['iast' => 'dharma', 'translation' => 'старый перевод'],
            ])
            ->setTableActionData(['fields' => ['translation' => 'исправленный перевод', 'iast' => '']])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $card->refresh();
        $this->assertSame('исправленный перевод', $card->fields['translation']);
        $this->assertArrayHasKey('iast', $card->fields);
        $this->assertNull($card->fields['iast']);
        foreach (['devanagari', 'cyrillic', 'audio', 'image', 'alt_answers'] as $name) {
            $this->assertSame($fields[$name], $card->fields[$name] ?? null, $name);
        }
        $this->assertSame('back_front', $card->direction);
        $this->assertSame($deck->id, $card->deck_id);

        Livewire::test(CardsRelationManager::class, [
            'ownerRecord' => $deck->fresh(),
            'pageClass' => EditSrsDeck::class,
        ])
            ->assertCanSeeTableRecords([$card])
            ->mountTableAction('edit', $card)
            ->assertTableActionDataSet([
                'direction' => 'back_front',
                'fields' => [
                    'devanagari' => 'धर्म',
                    'iast' => null,
                    'cyrillic' => 'дхарма',
                    'translation' => 'исправленный перевод',
                ],
            ]);
    }
}
