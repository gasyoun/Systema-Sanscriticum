<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsCardResource;
use App\Filament\Resources\SrsCardResource\Pages\ListSrsCards;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SrsCardListProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_list_loads_only_display_and_export_deck_fields(): void
    {
        config(['srs.enabled' => true]);
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $type = SrsNoteType::create([
            'key' => 'synthetic_card_projection',
            'name' => 'Синтетический тип',
            'language' => 'sa',
            'fields' => ['devanagari', 'iast', 'cyrillic', 'translation'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $type->id,
            'name' => 'Синтетическая колода',
            'slug' => 'synthetic-card-projection',
            'language' => 'sa',
            'visibility' => 'public',
            'description' => str_repeat('synthetic description ', 500),
        ]);
        $card = SrsCard::create([
            'deck_id' => $deck->id,
            'fields' => ['devanagari' => 'सत्य', 'iast' => 'satya', 'cyrillic' => 'сатья', 'translation' => 'истина'],
            'direction' => 'front_back',
        ]);

        $this->get(SrsCardResource::getUrl('index'))->assertOk()
            ->assertSee('Синтетическая колода')->assertSee('satya')->assertSee('истина');

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            Livewire::test(ListSrsCards::class)
                ->assertSuccessful()
                ->assertCanSeeTableRecords([$card])
                ->assertTableColumnStateSet('deck.name', $deck->name, $card->getKey());
            $queries = collect(DB::getQueryLog())->pluck('query')
                ->map(fn (string $sql): string => strtolower(str_replace(['"', '`'], '', $sql)));
            $this->assertTrue($queries->contains(fn (string $sql): bool => str_contains($sql, 'select id, name, slug from srs_decks')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
