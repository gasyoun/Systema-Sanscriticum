<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsDeckResource;
use App\Filament\Resources\SrsDeckResource\Pages\ListSrsDecks;
use App\Models\Course;
use App\Models\Lesson;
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

class SrsDeckListProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deck_list_loads_only_displayed_related_fields(): void
    {
        config(['srs.enabled' => true]);
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $type = SrsNoteType::create([
            'key' => 'synthetic_deck_list_projection',
            'name' => 'Синтетический тип',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);
        $course = Course::factory()->create(['title' => 'Синтетический курс', 'description' => str_repeat('synthetic description ', 500)]);
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Синтетический урок', 'content_html' => str_repeat('synthetic content ', 500)]);
        $deck = SrsDeck::create([
            'note_type_id' => $type->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'name' => 'Синтетическая колода',
            'slug' => 'synthetic-deck-list-projection',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        SrsCard::create(['deck_id' => $deck->id, 'fields' => ['iast' => 'satya', 'translation' => 'истина'], 'direction' => 'front_back']);
        $this->get(SrsDeckResource::getUrl('index'))->assertOk()
            ->assertSee('Синтетическая колода')->assertSee('Синтетический тип')->assertSee('Синтетический курс');

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            Livewire::test(ListSrsDecks::class)->assertSuccessful()
                ->assertCanSeeTableRecords([$deck])
                ->assertTableColumnStateSet('noteType.name', $type->name, $deck->getKey())
                ->assertTableColumnStateSet('course.title', $course->title, $deck->getKey())
                ->assertTableColumnStateSet('cards_count', 1, $deck->getKey());
            $queries = collect(DB::getQueryLog())->pluck('query')
                ->map(fn (string $sql): string => strtolower(str_replace(['"', '`'], '', $sql)));
            foreach (['select id, name from srs_note_types', 'select id, title from courses', 'select id, title from lessons'] as $projection) {
                $this->assertTrue($queries->contains(fn (string $sql): bool => str_contains($sql, $projection)), $projection);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
