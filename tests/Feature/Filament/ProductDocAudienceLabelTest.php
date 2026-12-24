<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ProductDocResource;
use App\Filament\Resources\ProductDocResource\Pages\ListProductDocs;
use App\Models\ProductDoc;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

final class ProductDocAudienceLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_audience_column_uses_the_canonical_russian_labels(): void
    {
        Http::preventStrayRequests();
        $records = [];
        foreach (ProductDoc::AUDIENCES + ['fixture-future' => 'fixture-future'] as $key => $label) {
            $records[$key] = ProductDoc::factory()->create(['title' => 'Учебный документ '.$key, 'audience' => $key]);
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN, 'is_admin' => true]));
        $this->get(ProductDocResource::getUrl('index'))->assertOk();
        $component = Livewire::test(ListProductDocs::class);
        foreach (ProductDoc::AUDIENCES + ['fixture-future' => 'fixture-future'] as $key => $label) {
            $component->assertTableColumnFormattedStateSet('audience', $label, $records[$key]);
            $this->assertSame($key, $records[$key]->fresh()->audience);
        }
    }
}
