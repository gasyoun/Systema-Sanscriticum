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
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class SrsDeckEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    private function makeDeck(): SrsDeck
    {
        $noteType = SrsNoteType::create([
            'key' => 'synthetic_deck_empty_state',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);

        return SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Учебная колода',
            'slug' => 'synthetic-deck-empty-state',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
    }

    private function cardsTable(SrsDeck $deck): Testable
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return Livewire::actingAs(User::factory()->create(['role' => Roles::TEACHER]))
            ->test(CardsRelationManager::class, [
                'ownerRecord' => $deck,
                'pageClass' => EditSrsDeck::class,
            ]);
    }

    public function test_an_empty_deck_explains_how_to_add_the_first_card(): void
    {
        $this->cardsTable($this->makeDeck())
            ->assertCountTableRecords(0)
            ->assertSee('В этой колоде пока нет карточек')
            ->assertSee('Нажмите «Добавить карточку», чтобы создать первую карточку.')
            ->assertDontSee('Карточки по запросу не найдены')
            ->assertTableActionVisible('create');
    }

    public function test_search_without_matches_does_not_say_that_the_deck_is_empty(): void
    {
        $deck = $this->makeDeck();
        $card = $deck->cards()->create([
            'direction' => 'front_back',
            'fields' => ['devanagari' => 'धर्म', 'iast' => 'dharma', 'translation' => 'долг'],
        ]);

        $this->cardsTable($deck)
            ->assertCanSeeTableRecords([$card])
            ->searchTable('dharma')
            ->assertCanSeeTableRecords([$card])
            ->searchTable('nesovpadenie')
            ->assertCountTableRecords(0)
            ->assertSee('Карточки по запросу не найдены')
            ->assertSee('Попробуйте другое написание на деванагари или в IAST либо очистите поиск.')
            ->assertDontSee('В этой колоде пока нет карточек')
            ->assertDontSee('Нажмите «Добавить карточку», чтобы создать первую карточку.')
            ->call('resetTableSearch')
            ->assertCanSeeTableRecords([$card])
            ->assertDontSee('Карточки по запросу не найдены')
            ->assertDontSee('В этой колоде пока нет карточек');
    }
}
