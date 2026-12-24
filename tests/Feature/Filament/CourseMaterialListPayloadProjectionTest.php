<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseMaterialResource;
use App\Filament\Resources\CourseMaterialResource\Pages\ListCourseMaterials;
use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Lesson;
use App\Models\Teacher;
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

class CourseMaterialListPayloadProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_material_list_omits_unused_payload_but_keeps_links_and_full_record(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $teacher = Teacher::create(['name' => 'Fixture teacher', 'email' => 'fixture-material@example.test']);
        $otherTeacher = Teacher::create(['name' => 'Fixture other teacher', 'email' => 'fixture-other-material@example.test']);
        $notes = str_repeat('Synthetic material note ', 1000);
        $courseNotes = str_repeat('Synthetic course note ', 1500);
        $own = Course::factory()->create(['title' => 'Alpha fixture course', 'teacher_id' => $teacher->id, 'teacher_notes' => $courseNotes]);
        $co = Course::factory()->create(['title' => 'Beta fixture course', 'teacher_id' => $otherTeacher->id, 'teacher_notes' => $courseNotes]);
        $co->teachers()->attach($teacher->id);
        $foreign = Course::factory()->create(['teacher_id' => $otherTeacher->id]);
        $lesson = Lesson::factory()->for($own)->create(['title' => 'Fixture linked lesson']);
        $linked = CourseMaterial::create([
            'course_id' => $own->id, 'lesson_id' => $lesson->id, 'title' => 'Fixture linked material',
            'author' => 'Fixture author one', 'year' => '2025', 'kind' => 'pdf',
            'source_url' => 'https://example.test/fixture.pdf', 'note' => $notes,
            'sort_order' => 2, 'is_visible' => true,
        ])->fresh();
        $general = CourseMaterial::create([
            'course_id' => $co->id, 'title' => 'Fixture general material',
            'author' => 'Fixture author two', 'kind' => 'page',
            'source_url' => 'https://example.test/fixture-page', 'note' => $notes,
            'sort_order' => 1, 'is_visible' => false,
        ])->fresh();
        $other = CourseMaterial::create([
            'course_id' => $foreign->id, 'title' => 'Fixture unrelated material',
            'source_url' => 'https://example.test/unrelated',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $this->get(CourseMaterialResource::getUrl('index'))->assertOk()
            ->assertSeeInOrder([$general->title, $linked->title])
            ->assertSeeText($own->title)->assertSeeText($co->title)
            ->assertSeeText($lesson->title)->assertSeeText('весь курс')
            ->assertSeeText('Fixture author one')->assertSeeText('2025')->assertSeeText('PDF / книга')
            ->assertSee('href="'.$linked->effectiveUrl().'"', false)
            ->assertSee('href="'.$general->effectiveUrl().'"', false)
            ->assertDontSeeText($other->title)->assertDontSeeText('Synthetic material note');

        $table = Livewire::test(ListCourseMaterials::class)
            ->assertCanSeeTableRecords([$general, $linked], inOrder: true)
            ->assertCanNotSeeTableRecords([$other]);
        $rows = $table->instance()->getTableRecords()->getCollection();
        $fullBytes = 0;
        $listBytes = 0;
        foreach ([$linked, $general] as $material) {
            $row = $rows->find($material->id);
            $this->assertArrayNotHasKey('note', $row->getAttributes());
            $this->assertEqualsCanonicalizing([
                'id', 'course_id', 'lesson_id', 'title', 'author', 'year', 'source_url',
                'download_url', 'host', 'kind', 'sort_order', 'is_visible',
            ], array_keys($row->getAttributes()));
            $this->assertEqualsCanonicalizing(['id', 'title', 'teacher_id'], array_keys($row->course->getAttributes()));
            foreach (array_keys($row->getAttributes()) as $key) {
                $this->assertSame($material->{$key}, $row->{$key});
            }
            $this->assertSame($material->effectiveUrl(), $row->effectiveUrl());
            $this->assertTrue(CourseMaterialResource::canEdit($row));
            $this->assertTrue(CourseMaterialResource::canDelete($row));
            $this->assertSame($material->course->title, $row->course->title);
            if ($material->lesson_id !== null) {
                $this->assertEqualsCanonicalizing(['id', 'title'], array_keys($row->lesson->getAttributes()));
                $this->assertSame($lesson->title, $row->lesson->title);
            } else {
                $this->assertNull($row->lesson);
            }
            $listBytes += strlen(serialize($row->getAttributes())) + strlen(serialize($row->course->getAttributes()));
            $resolved = $table->instance()->getTableRecord((string) $material->id);
            $this->assertSame($material->getAttributes(), $resolved->getAttributes());
            $this->assertSame($courseNotes, $resolved->course->teacher_notes);
            $this->assertSame($notes, $resolved->note);
            $fullBytes += strlen(serialize($resolved->getAttributes())) + strlen(serialize($resolved->course->getAttributes()));
        }
        $this->assertLessThan($fullBytes / 10, $listBytes);

        $table->searchTable('Fixture author one')->assertCanSeeTableRecords([$linked])
            ->assertCanNotSeeTableRecords([$general, $other])
            ->searchTable('')->filterTable('kind', 'page')->assertCanSeeTableRecords([$general])
            ->assertCanNotSeeTableRecords([$linked, $other])
            ->removeTableFilter('kind')
            ->sortTable('course.title', 'asc')->assertCanSeeTableRecords([$linked, $general], inOrder: true)
            ->sortTable('course.title', 'desc')->assertCanSeeTableRecords([$general, $linked], inOrder: true);

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }
}
