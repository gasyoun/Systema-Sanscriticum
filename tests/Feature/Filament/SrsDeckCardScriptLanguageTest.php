<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\SrsDeckResource\RelationManagers\CardsRelationManager;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use DOMDocument;
use DOMXPath;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class SrsDeckCardScriptLanguageTest extends TestCase
{
    public function test_card_script_columns_use_the_deck_language_without_marking_the_translation(): void
    {
        $card = new SrsCard([
            'fields' => [
                'devanagari' => 'नमस्ते',
                'iast' => 'namaste',
                'translation' => 'Приветствие',
            ],
        ]);

        foreach ([
            ['sa', 'sa-Deva', 'sa-Latn'],
            ['hi', 'hi-Deva', 'hi-Latn'],
            ['und', '', ''],
        ] as [$language, $devanagariLang, $iastLang]) {
            $relation = new CardsRelationManager;
            $relation->ownerRecord = new SrsDeck(['language' => $language]);
            $table = $relation->table(Table::make($relation));

            foreach ([
                ['fields.devanagari', 'नमस्ते', $devanagariLang],
                ['fields.iast', 'namaste', $iastLang],
                ['fields.translation', 'Приветствие', ''],
            ] as [$columnName, $text, $lang]) {
                $column = $table->getColumn($columnName);
                $this->assertInstanceOf(TextColumn::class, $column);
                $column->record($card);

                $dom = new DOMDocument;
                $dom->loadHTML('<?xml encoding="UTF-8">'.$column->render()->render(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                $xpath = new DOMXPath($dom);
                $nodes = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " fi-ta-text ")]');

                $this->assertCount(1, $nodes);
                $node = $nodes->item(0);
                $this->assertSame($text, $xpath->evaluate('normalize-space(.)', $node));
                $this->assertSame($lang, $node->getAttribute('lang'));
                $this->assertSame($lang !== '', $node->hasAttribute('lang'));
            }
        }
    }
}
