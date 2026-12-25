<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsCardResource;
use App\Filament\Resources\SrsDeckResource;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SrsPrivateDeckTeacherGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_open_a_students_private_deck_or_its_card(): void
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $noteType = $this->noteType();
        $student = User::factory()->create();
        $deck = SrsDeck::query()->create([
            'note_type_id' => $noteType->id,
            'user_id' => $student->id,
            'name' => 'Секретная колода студента',
            'slug' => 'student-private-gate',
            'language' => 'sa',
            'visibility' => 'private',
        ]);
        $card = SrsCard::query()->create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['translation' => 'gupta-secret-card'],
        ]);

        $teacher = User::factory()->create(['role' => Roles::TEACHER]);
        $this->actingAs($teacher);

        $this->get(SrsDeckResource::getUrl('index'))
            ->assertOk()
            ->assertDontSee('Секретная колода студента');
        $this->get(SrsDeckResource::getUrl('edit', ['record' => $deck]))->assertNotFound();
        $this->get(SrsCardResource::getUrl('index'))
            ->assertOk()
            ->assertDontSee('gupta-secret-card');
        $this->get(SrsCardResource::getUrl('edit', ['record' => $card]))->assertNotFound();

        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $this->actingAs($admin);
        $this->get(SrsCardResource::getUrl('edit', ['record' => $card]))
            ->assertOk()
            ->assertSee('gupta-secret-card');
    }

    public function test_teacher_still_opens_system_decks_and_own_lesson_flashcards(): void
    {
        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $noteType = $this->noteType();
        $teacherRow = Teacher::create(['name' => 'Препод SRS', 'email' => 'srs-teacher@example.test']);
        $otherRow = Teacher::create(['name' => 'Другой препод', 'email' => 'srs-other@example.test']);
        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacherRow->id,
        ]);

        $system = SrsDeck::query()->create([
            'note_type_id' => $noteType->id,
            'name' => 'Системная колода',
            'slug' => 'system-srs-gate',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        $ownLesson = $this->lessonDeck($noteType, $teacherRow, 'own-lesson-srs', 'Своя колода урока');
        $foreignLesson = $this->lessonDeck($noteType, $otherRow, 'foreign-lesson-srs', 'Чужая колода урока');

        $this->actingAs($teacher);
        $this->get(SrsDeckResource::getUrl('edit', ['record' => $system]))->assertOk();
        $this->get(SrsDeckResource::getUrl('edit', ['record' => $ownLesson]))->assertOk();
        $this->get(SrsDeckResource::getUrl('edit', ['record' => $foreignLesson]))->assertNotFound();
        $this->get(SrsDeckResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Системная колода')
            ->assertSee('Своя колода урока')
            ->assertDontSee('Чужая колода урока');
    }

    private function noteType(): SrsNoteType
    {
        return SrsNoteType::query()->create([
            'key' => 'private-deck-gate',
            'name' => 'Тип для закрытой колоды',
            'language' => 'sa',
            'fields' => ['translation'],
        ]);
    }

    private function lessonDeck(SrsNoteType $noteType, Teacher $teacher, string $slug, string $name): SrsDeck
    {
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $lesson = Lesson::query()->create([
            'course_id' => $course->id,
            'title' => 'Урок '.$slug,
            'lesson_date' => '2026-09-01',
        ]);

        return SrsDeck::query()->create([
            'note_type_id' => $noteType->id,
            'lesson_id' => $lesson->id,
            'name' => $name,
            'slug' => $slug,
            'language' => 'sa',
            'visibility' => 'private',
        ]);
    }
}
