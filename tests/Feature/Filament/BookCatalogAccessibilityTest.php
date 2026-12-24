<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\BookResource;
use App\Filament\Resources\BookResource\Pages\ListBooks;
use App\Models\Book;
use DOMDocument;
use DOMXPath;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class BookCatalogAccessibilityTest extends TestCase
{
    public function test_storefront_icon_has_an_accessible_status_independent_of_stock(): void
    {
        $table = BookResource::table(Table::make(new ListBooks));
        $column = $table->getColumn('is_active');
        $this->assertInstanceOf(IconColumn::class, $column);

        foreach ([
            [true, 0, 'Показывается на витрине'],
            [false, 3, 'Не показывается на витрине'],
        ] as [$isActive, $stock, $label]) {
            $column->record(new Book([
                'title' => 'Проверочная книга',
                'is_active' => $isActive,
                'stock' => $stock,
            ]));

            $dom = new DOMDocument;
            $dom->loadHTML('<?xml encoding="UTF-8">'.$column->render()->render(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($dom);

            $this->assertCount(1, $xpath->query('//*[local-name()="svg"]'));
            $icons = $xpath->query('//*[@role="img" and @aria-label="'.$label.'"]');
            $this->assertCount(1, $icons);
            $this->assertCount(1, $xpath->query('.//*[local-name()="svg"]', $icons->item(0)));
        }
    }
}
