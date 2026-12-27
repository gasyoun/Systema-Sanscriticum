<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsDeckResource\Pages\EditSrsDeck;
use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SrsDictionarySeedDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private SrsNoteType $noteType;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));
        $this->noteType = SrsNoteType::create([
            'key' => 'synthetic_dictionary_seed',
            'name' => 'Test note type',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);
    }

    private function deck(string $slug): SrsDeck
    {
        return SrsDeck::create([
            'note_type_id' => $this->noteType->id,
            'name' => $slug,
            'slug' => $slug,
            'language' => 'sa',
            'visibility' => 'system',
        ]);
    }

    private function fixture(int $count, array $duplicates): array
    {
        $dictionary = Dictionary::create(['name' => 'Synthetic seeding dictionary', 'is_active' => true]);
        $existing = $this->deck('synthetic-existing-deck');
        $target = $this->deck('synthetic-target-deck');
        $words = [];

        for ($i = 1; $i <= $count; $i++) {
            $word = DictionaryWord::create([
                'dictionary_id' => $dictionary->id,
                'iast' => 'word-'.$i,
                'translation' => 'Synthetic answer '.$i,
            ]);
            $words[$i] = $word->id;

            if (in_array($i, $duplicates, true)) {
                SrsCard::create([
                    'deck_id' => $existing->id,
                    'source_word_id' => $word->id,
                    'direction' => 'front_back',
                    'fields' => ['iast' => $word->iast, 'translation' => $word->translation],
                ]);
            }
        }

        return [$dictionary, $existing, $target, $words];
    }

    private function seedDictionaryAction(SrsDeck $target, Dictionary $dictionary, int $count): void
    {
        $before = $target->cards()->count();
        $action = Livewire::test(EditSrsDeck::class, ['record' => $target->getRouteKey()])
            ->callAction('seedFromDictionary', data: [
                'dictionary_id' => $dictionary->id,
                'require_devanagari_or_iast' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame($before + $count, $target->cards()->count());
        $action->assertNotified("Добавлено карточек: {$count}");
    }

    public function test_duplicate_word_does_not_skip_the_rest_of_a_chunk_or_the_next_chunk(): void
    {
        config(['srs.known_words.enabled' => true]);
        $duplicates = [2, 200, 201];
        [$dictionary, $existing, $target, $words] = $this->fixture(203, $duplicates);

        $this->seedDictionaryAction($target, $dictionary, 200);
        $expected = array_values(array_diff_key($words, array_flip($duplicates)));
        $this->assertSame($expected, $target->cards()->orderBy('source_word_id')->pluck('source_word_id')->all());
        $this->assertSame(3, $existing->cards()->count());

        $this->seedDictionaryAction($target, $dictionary, 0);
        $this->assertSame($expected, $target->cards()->orderBy('source_word_id')->pluck('source_word_id')->all());
    }

    public function test_disabled_guard_still_imports_all_words_and_reports_no_new_cards_on_repeat(): void
    {
        config(['srs.known_words.enabled' => false]);
        [$dictionary, $existing, $target, $words] = $this->fixture(3, [2]);

        $this->seedDictionaryAction($target, $dictionary, 3);
        $this->assertSame(array_values($words), $target->cards()->orderBy('source_word_id')->pluck('source_word_id')->all());
        $this->assertSame(1, $existing->cards()->count());

        $this->seedDictionaryAction($target, $dictionary, 0);
        $this->assertSame(3, $target->cards()->count());
    }
}
