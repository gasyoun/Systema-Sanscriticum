<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsDeckEditor;
use App\Models\SrsDeck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsDeckEditorImportStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejected_lines_are_available_to_correct_without_importing_valid_rows_twice(): void
    {
        config(['srs.enabled' => true]);
        $owner = User::factory()->create();
        $rejected = implode("\n", ['  строка без разделителя  ', 'फल | phala | пхала | ']);
        $editor = Livewire::actingAs($owner)->test(SrsDeckEditor::class)
            ->set('newDeckName', 'Синтетическая колода')
            ->call('createDeck')
            ->set('pasteBulk', "सत्य | истина\r\n# комментарий\r\nपुस्तक | книга\r\n".str_replace("\n", "\r\n", $rejected))
            ->call('importPaste')
            ->assertSet('pasteBulk', $rejected)
            ->assertSee('Вставлено карточек: 2')
            ->assertSee('Не импортировано строк: 2');

        $deck = SrsDeck::where('user_id', $owner->id)->firstOrFail();
        $this->assertSame(2, $deck->cards()->count());

        $editor->set('pasteBulk', "योग | йога\nफल | phala | пхала | плод")
            ->call('importPaste')
            ->assertSet('pasteBulk', '')
            ->assertSet('error', '')
            ->assertSee('Вставлено карточек: 2');

        $this->assertSame(4, $deck->cards()->count());
        $this->assertSame(
            ['истина', 'книга', 'йога', 'плод'],
            $deck->cards()->orderBy('id')->get()->pluck('fields.translation')->all(),
        );
    }
}
