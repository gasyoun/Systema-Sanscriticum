<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsCardResource\Pages\EditSrsCard;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsCardEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_edit_preserves_unlisted_fields_and_saves_an_explicit_clear(): void
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));

        $noteType = SrsNoteType::query()->create([
            'key' => 'card-edit-fixture',
            'name' => 'Поля тестовой карточки',
            'language' => 'sa',
            'fields' => ['devanagari', 'iast', 'cyrillic', 'translation', 'audio', 'image', 'alt_answers'],
        ]);
        $deck = SrsDeck::query()->create([
            'note_type_id' => $noteType->id,
            'name' => 'Тестовая колода',
            'slug' => 'card-edit-fixture',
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
        $card = SrsCard::query()->create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => $fields,
        ]);

        Livewire::test(EditSrsCard::class, ['record' => $card->getRouteKey()])
            ->fillForm(['fields' => ['translation' => 'исправленный перевод', 'iast' => '']])
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $saved = $card->fresh()->fields;
        $this->assertSame('исправленный перевод', $saved['translation']);
        $this->assertArrayHasKey('iast', $saved);
        $this->assertNull($saved['iast']);
        foreach (['devanagari', 'cyrillic', 'audio', 'image', 'alt_answers'] as $field) {
            $this->assertSame($fields[$field], $saved[$field] ?? null, $field);
        }
    }
}
