<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsDeckEditor;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PersonalDeckCardFaceDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_cyrillic_only_cards_show_the_existing_face_in_the_personal_deck_list(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['srs.enabled' => true]);
        $owner = User::factory()->create(['name' => 'Синтетический ученик']);
        $type = SrsNoteType::create([
            'key' => 'synthetic-personal-deck-face', 'name' => 'Синтетические поля',
            'language' => 'sa', 'fields' => ['devanagari', 'iast', 'cyrillic', 'translation'],
        ]);
        $deck = SrsDeck::create([
            'user_id' => $owner->id, 'note_type_id' => $type->id, 'name' => 'Синтетическая колода',
            'slug' => 'synthetic-personal-deck-face', 'language' => 'sa', 'visibility' => 'private',
        ]);

        $fixtures = [
            ['devanagari' => '', 'iast' => '', 'cyrillic' => 'синтез А & Б', 'translation' => 'одно значение'],
            ['devanagari' => '', 'iast' => '', 'cyrillic' => 'синтез Б', 'translation' => 'одно значение'],
            ['devanagari' => 'धर्म', 'iast' => 'dharma', 'cyrillic' => 'дхарма', 'translation' => 'контроль всех полей'],
            ['iast' => 'śabda', 'cyrillic' => 'шабда', 'translation' => 'контроль IAST'],
            ['devanagari' => 'विद्या', 'iast' => '', 'cyrillic' => 'видья', 'translation' => 'контроль деванагари'],
            ['cyrillic' => 'синтез В', 'translation' => 'контроль отсутствующих полей'],
        ];
        foreach ($fixtures as $fields) {
            SrsCard::create(['deck_id' => $deck->id, 'fields' => $fields, 'direction' => 'front_back']);
        }
        $this->get(route('student.srs.decks'))->assertRedirect(route('login'));
        Redis::shouldReceive('set')->with('activity:throttled:'.$owner->id, '1', 'EX', 60, 'NX')->andReturn(false);
        $response = $this->actingAs($owner)->get(route('student.srs.decks'))->assertOk()
            ->assertViewIs('student.srs-decks')->assertSeeLivewire(SrsDeckEditor::class);
        $crawler = new Crawler($response->getContent());
        $rows = $crawler->filterXPath('//*[@*[name()="wire:key"] and starts-with(@*[name()="wire:key"], "card-")]');
        self::assertCount(6, $rows);
        $faces = $rows->each(fn (Crawler $row) => $row->filter('div.font-bold.text-gray-900')->text());
        $translations = $rows->each(fn (Crawler $row) => $row->filter('div.text-sm.text-gray-600')->text());
        self::assertSame(array_reverse(array_column($fixtures, 'translation')), $translations);
        self::assertSame(['синтез В', 'विद्या', 'śabda', 'धर्म dharma', 'синтез Б', 'синтез А & Б'], $faces);
        $response->assertSee('синтез А &amp; Б', false);
        self::assertSame($fixtures, SrsCard::orderBy('id')->get()->pluck('fields')->all());
        $this->assertDatabaseCount('srs_review_states', 0);
        $this->assertDatabaseCount('srs_review_logs', 0);
        $this->assertDatabaseCount('activity_events', 0);
        $this->assertDatabaseCount('user_sessions', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
