<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsDeckResource\Pages\CreateSrsDeck;
use App\Filament\Resources\SrsDeckResource\Pages\EditSrsDeck;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsDeckMetadataTest extends TestCase
{
    use RefreshDatabase;

    private SrsNoteType $noteType;

    protected function setUp(): void
    {
        parent::setUp();

        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));

        $this->noteType = SrsNoteType::create([
            'key' => 'synthetic_deck_metadata',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);
    }

    private function makeDeck(): SrsDeck
    {
        return SrsDeck::create([
            'note_type_id' => $this->noteType->id,
            'name' => 'Санскрит на каждый день',
            'slug' => 'sanskrit-na-kazdyi-den',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
    }

    public function test_renaming_a_deck_does_not_change_its_shareable_slug(): void
    {
        $deck = $this->makeDeck();

        Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->set('data.name', 'Санскрит на каждый день: лексика')
            ->assertSet('data.slug', 'sanskrit-na-kazdyi-den')
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('srs_decks', [
            'id' => $deck->id,
            'name' => 'Санскрит на каждый день: лексика',
            'slug' => 'sanskrit-na-kazdyi-den',
            'visibility' => 'system',
        ]);
    }

    public function test_a_teacher_can_explicitly_change_the_slug(): void
    {
        $deck = $this->makeDeck();

        Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->set('data.slug', 'my-sanskrit-deck')
            ->set('data.name', 'Санскрит: базовая лексика')
            ->call('save', false, false)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('srs_decks', [
            'id' => $deck->id,
            'name' => 'Санскрит: базовая лексика',
            'slug' => 'my-sanskrit-deck',
        ]);
    }

    public function test_creation_still_updates_a_suggested_slug_but_keeps_a_distinct_custom_slug(): void
    {
        Livewire::test(CreateSrsDeck::class)
            ->set('data.name', 'Пробная колода')
            ->assertSet('data.slug', 'probnaia-koloda')
            ->set('data.name', 'Пробная колода: лексика')
            ->assertSet('data.slug', 'probnaia-koloda-leksika')
            ->set('data.slug', 'custom-study-slug')
            ->set('data.name', 'Пробная колода: корни')
            ->assertSet('data.slug', 'custom-study-slug')
            ->set('data.note_type_id', $this->noteType->id)
            ->call('create', true)
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('srs_decks', [
            'note_type_id' => $this->noteType->id,
            'name' => 'Пробная колода: корни',
            'slug' => 'custom-study-slug',
        ]);
    }
}
