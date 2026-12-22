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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SrsDeckListBodyProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deck_list_omits_description_and_tags_but_keeps_full_record_and_filters(): void
    {
        config(['srs.enabled' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $type = SrsNoteType::create([
            'key' => 'fixture_body_projection',
            'name' => 'Fixture note type',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);
        $course = Course::factory()->create(['title' => 'Fixture SRS course']);
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Fixture SRS lesson']);
        $description = str_repeat('Synthetic SRS description ', 400);
        $tags = array_map(fn (int $n): string => 'fixture-tag-'.$n, range(1, 150));
        $first = SrsDeck::create([
            'note_type_id' => $type->id, 'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'name' => 'Alpha fixture deck', 'slug' => 'alpha-fixture-deck', 'language' => 'sa',
            'visibility' => 'system', 'topic' => 'lexicon', 'difficulty' => 'beginner',
            'size_tier' => 'small', 'description' => $description, 'tags' => $tags,
        ])->fresh();
        $second = SrsDeck::create([
            'note_type_id' => $type->id, 'parent_deck_id' => $first->id,
            'name' => 'Beta fixture deck', 'slug' => 'beta-fixture-deck', 'language' => 'sa',
            'visibility' => 'public', 'topic' => 'roots', 'difficulty' => 'advanced',
            'size_tier' => 'medium', 'description' => $description, 'tags' => $tags,
        ])->fresh();
        SrsCard::create(['deck_id' => $first->id, 'fields' => ['iast' => 'fixture', 'translation' => 'fixture'], 'direction' => 'front_back']);

        $this->get(SrsDeckResource::getUrl('index'))->assertOk()
            ->assertSeeText($first->name)->assertSeeText($second->name)
            ->assertSeeText($type->name)->assertSeeText($course->title)
            ->assertSeeText('Словарь')->assertSeeText('Корни')
            ->assertDontSeeText('Synthetic SRS description');

        $table = Livewire::test(ListSrsDecks::class)->assertCanSeeTableRecords([$first, $second]);
        $rows = $table->instance()->getTableRecords()->getCollection();
        $fullBytes = 0;
        $listBytes = 0;
        foreach ([$first, $second] as $deck) {
            $row = $rows->find($deck->id);
            $this->assertArrayNotHasKey('description', $row->getAttributes());
            $this->assertArrayNotHasKey('tags', $row->getAttributes());
            $this->assertEqualsCanonicalizing(array_merge(
                array_keys(array_diff_key($deck->getAttributes(), array_flip(['description', 'tags']))),
                ['cards_count'],
            ), array_keys($row->getAttributes()));
            foreach ($deck->getAttributes() as $key => $value) {
                if (! in_array($key, ['description', 'tags'], true)) {
                    $this->assertSame($value, $row->getAttributes()[$key]);
                }
            }
            $this->assertSame($deck->cards()->count(), (int) $row->cards_count);
            $this->assertTrue(SrsDeckResource::canEdit($row));
            $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($row->noteType->getAttributes()));
            if ($deck->course_id !== null) {
                $this->assertEqualsCanonicalizing(['id', 'title'], array_keys($row->course->getAttributes()));
                $this->assertEqualsCanonicalizing(['id', 'title'], array_keys($row->lesson->getAttributes()));
            } else {
                $this->assertNull($row->course);
                $this->assertNull($row->lesson);
            }
            $listBytes += strlen(serialize($row->getAttributes()));
            $resolved = $table->instance()->getTableRecord((string) $deck->id);
            $this->assertSame($description, $resolved->description);
            $this->assertSame($tags, $resolved->tags);
            $fullBytes += strlen(serialize($resolved->getAttributes()));
        }
        $this->assertLessThan($fullBytes / 10, $listBytes);
        $table->searchTable('Alpha fixture')->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$second])
            ->searchTable('')->filterTable('topic', 'roots')->assertCanSeeTableRecords([$second])
            ->assertCanNotSeeTableRecords([$first])
            ->removeTableFilter('topic')
            ->filterTable('visibility', 'system')->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$second])
            ->removeTableFilter('visibility')
            ->filterTable('difficulty', 'advanced')->assertCanSeeTableRecords([$second])
            ->assertCanNotSeeTableRecords([$first])
            ->removeTableFilter('difficulty')
            ->sortTable('cards_count', 'desc')->assertCanSeeTableRecords([$first, $second], inOrder: true)
            ->sortTable('cards_count', 'asc')->assertCanSeeTableRecords([$second, $first], inOrder: true);

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }
}
