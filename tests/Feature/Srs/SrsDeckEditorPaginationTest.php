<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsDeckEditor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SrsDeckEditorPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function editor(): Testable
    {
        config(['srs.enabled' => true]);

        return Livewire::actingAs(User::factory()->create())->test(SrsDeckEditor::class)
            ->set('newDeckName', 'Моя колода')
            ->call('createDeck');
    }

    private function pasteCards(Testable $editor, int $count): Testable
    {
        $lines = array_map(fn (int $i) => sprintf('शब्द%03d | Перевод строки %03d', $i, $i), range(1, $count));

        return $editor->set('pasteBulk', implode("\n", $lines))->call('importPaste');
    }

    public function test_all_imported_cards_can_be_reached_and_deleting_the_last_item_returns_to_the_previous_page(): void
    {
        $editor = $this->pasteCards($this->editor(), 201)
            ->assertSet('message', 'Вставлено карточек: 201.')
            ->assertSee('Карточки (201)')
            ->assertSee('Вперёд')
            ->assertSee('Перевод строки 201')
            ->assertDontSee('Перевод строки 001');
        $this->assertCount(100, $editor->viewData('cards'));

        $editor->call('nextPage', 'cardsPage')
            ->assertSee('Перевод строки 101')
            ->assertDontSee('Перевод строки 201')
            ->call('nextPage', 'cardsPage')
            ->assertSee('Перевод строки 001')
            ->assertDontSee('Перевод строки 002');
        $cards = $editor->viewData('cards');
        $this->assertSame(3, $cards->currentPage());
        $this->assertCount(1, $cards);

        $editor->call('deleteCard', $cards->first()->id)
            ->assertSet('message', 'Карточка удалена.')
            ->assertSee('Карточки (200)')
            ->assertSee('Перевод строки 002')
            ->assertDontSee('Перевод строки 001');
        $this->assertSame(2, $editor->viewData('cards')->currentPage());
        $this->assertCount(100, $editor->viewData('cards'));
    }

    public function test_adding_a_card_or_pasting_while_on_a_later_page_returns_to_the_newest_cards(): void
    {
        $editor = $this->pasteCards($this->editor(), 101)
            ->call('nextPage', 'cardsPage')
            ->assertSee('Перевод строки 001')
            ->set('cardIast', 'navīna')
            ->set('cardTranslation', 'Карточка вручную')
            ->call('addCard')
            ->assertSee('Карточка вручную')
            ->assertDontSee('Перевод строки 001');
        $this->assertSame(1, $editor->viewData('cards')->currentPage());

        $editor->call('nextPage', 'cardsPage')
            ->set('pasteBulk', 'नव | Карточка из списка')
            ->call('importPaste')
            ->assertSee('Карточка из списка')
            ->assertDontSee('Перевод строки 001');
        $this->assertSame(1, $editor->viewData('cards')->currentPage());
    }

    public function test_personal_deck_picker_has_a_label_and_keeps_its_livewire_binding(): void
    {
        $page = new Crawler($this->editor()->html());
        $picker = $page->filter('select')->reduce(fn (Crawler $select) => $select->attr('wire:model.live') === 'deckId');

        $this->assertCount(1, $picker);
        $this->assertSame('srs-editor-deck', $picker->attr('id'));
        $this->assertSame('Колода', $page->filter('label[for="srs-editor-deck"]')->text());
        $this->assertStringContainsString('Моя колода', $picker->text());
    }

    public function test_switching_owned_decks_does_not_keep_the_page_number_of_the_previous_deck(): void
    {
        $editor = $this->pasteCards($this->editor(), 101);
        $longDeckId = $editor->get('deckId');
        $editor->set('newDeckName', 'Короткая колода')
            ->call('createDeck')
            ->assertSee('Карточек пока нет.')
            ->set('pasteBulk', 'लघु | Единственная карточка')
            ->call('importPaste');
        $shortDeckId = $editor->get('deckId');

        $editor->set('deckId', $longDeckId)
            ->call('nextPage', 'cardsPage')
            ->assertSee('Перевод строки 001')
            ->set('deckId', $shortDeckId)
            ->assertSee('Единственная карточка')
            ->assertDontSee('Страницы карточек');
        $this->assertSame(1, $editor->viewData('cards')->currentPage());
    }
}
