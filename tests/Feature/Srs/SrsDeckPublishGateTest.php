<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Resources\SrsDeckResource\Pages\CreateSrsDeck;
use App\Filament\Resources\SrsDeckResource\Pages\EditSrsDeck;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Srs\LessonFlashCardsSync;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsDeckPublishGateTest extends TestCase
{
    use RefreshDatabase;

    private SrsNoteType $noteType;

    protected function setUp(): void
    {
        parent::setUp();

        config(['srs.enabled' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->noteType = SrsNoteType::create([
            'key' => 'srs_publish_gate',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['front', 'back'],
        ]);
    }

    public function test_teacher_cannot_publish_a_students_private_deck(): void
    {
        $teacher = $this->teacherUser();
        $student = User::factory()->create(['name' => 'Ученик колоды']);
        $deck = $this->privateDeck($student, 'student-secret-deck', 'STUDENT_SECRET_FRONT');

        $this->get('/koloda/student-secret-deck')->assertNotFound();

        $this->actingAs($teacher);

        try {
            Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
                ->fillForm(['visibility' => 'public'])
                ->call('save');
        } catch (\Throwable) {
            // The edit page refuses a deck the teacher does not own.
        }

        $this->assertSame('private', $deck->fresh()->visibility);
        $this->get('/koloda/student-secret-deck')->assertNotFound();
    }

    public function test_teacher_cannot_publish_a_lesson_flashcard_deck(): void
    {
        [$teacher, $lesson] = $this->ownLessonDeck('LESSON_SECRET_FRONT');
        $deck = SrsDeck::query()->where('lesson_id', $lesson->id)->firstOrFail();

        $this->get('/koloda/'.$deck->slug)->assertNotFound();

        $this->actingAs($teacher);
        Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->fillForm(['visibility' => 'public'])
            ->call('save')
            ->assertHasFormErrors(['visibility']);

        $this->assertSame('private', $deck->fresh()->visibility);
        $this->get('/koloda/'.$deck->slug)->assertNotFound();
    }

    public function test_teacher_cannot_move_a_lesson_deck_onto_another_course(): void
    {
        [$teacher, $ownLesson] = $this->ownLessonDeck('OWN_CARD');
        $ownDeck = SrsDeck::query()->where('lesson_id', $ownLesson->id)->firstOrFail();

        $other = Teacher::query()->create(['name' => 'Чужой', 'email' => 'other-publish-gate@example.test']);
        $foreignCourse = Course::factory()->create([
            'teacher_id' => $other->id,
            'title' => 'Чужой курс колод',
            'is_active' => true,
        ]);
        $foreignLesson = Lesson::factory()->create([
            'course_id' => $foreignCourse->id,
            'title' => 'Чужой урок',
            'flash_cards' => [['front' => 'FOREIGN_CARD', 'back' => 'foreign']],
        ]);

        $this->actingAs($teacher);
        Livewire::test(EditSrsDeck::class, ['record' => $ownDeck->getRouteKey()])
            ->fillForm([
                'course_id' => $foreignCourse->id,
                'lesson_id' => $foreignLesson->id,
            ])
            ->call('save')
            ->assertHasFormErrors(['course_id', 'lesson_id']);

        $ownDeck->refresh();
        $this->assertSame($ownLesson->id, (int) $ownDeck->lesson_id);
        $this->assertSame('OWN_CARD', $ownDeck->cards()->first()?->fields['front'] ?? null);
        $this->assertSame(1, SrsDeck::query()->where('lesson_id', $foreignLesson->id)->count());
    }

    public function test_teacher_can_still_rename_a_catalog_deck_and_create_a_public_deck(): void
    {
        $teacher = $this->teacherUser();
        $deck = SrsDeck::create([
            'note_type_id' => $this->noteType->id,
            'name' => 'Каталог',
            'slug' => 'catalog-deck',
            'language' => 'sa',
            'visibility' => 'system',
        ]);

        $this->actingAs($teacher);
        Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->fillForm(['name' => 'Каталог обновлён'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Каталог обновлён', $deck->fresh()->name);
        $this->assertSame('system', $deck->fresh()->visibility);

        Livewire::test(CreateSrsDeck::class)
            ->fillForm([
                'name' => 'Новая публичная колода',
                'slug' => 'new-public-deck',
                'note_type_id' => $this->noteType->id,
                'language' => 'sa',
                'visibility' => 'public',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('srs_decks', [
            'slug' => 'new-public-deck',
            'visibility' => 'public',
        ]);
    }

    public function test_lesson_deck_stays_private_after_a_detach_and_a_later_publish(): void
    {
        [$teacher, $lesson] = $this->ownLessonDeck('DETACH_SECRET_FRONT');
        $deck = SrsDeck::query()->where('lesson_id', $lesson->id)->firstOrFail();
        $deckId = $deck->id;
        $cardId = $deck->cards()->value('id');
        $slug = $deck->slug;

        $this->actingAs($teacher);
        Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->fillForm([
                'lesson_id' => null,
                'course_id' => null,
            ])
            ->call('save')
            ->assertHasFormErrors(['lesson_id']);

        $deck->refresh();
        $this->assertSame($deckId, $deck->id);
        $this->assertSame($lesson->id, (int) $deck->lesson_id);
        $this->assertSame('private', $deck->visibility);
        $this->assertSame($cardId, $deck->cards()->value('id'));

        Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->fillForm(['visibility' => 'public'])
            ->call('save')
            ->assertHasFormErrors(['visibility']);

        $deck->refresh();
        $this->assertSame($lesson->id, (int) $deck->lesson_id);
        $this->assertSame('private', $deck->visibility);
        $this->assertSame($cardId, $deck->cards()->value('id'));
        $this->get('/koloda/'.$slug)->assertNotFound();

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $this->actingAs($admin);
        Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
            ->fillForm([
                'lesson_id' => null,
                'visibility' => 'public',
            ])
            ->call('save')
            ->assertHasFormErrors(['lesson_id', 'visibility']);

        $this->assertSame('private', $deck->fresh()->visibility);
        $this->get('/koloda/'.$slug)->assertNotFound();

        $other = $this->teacherUser();
        $this->actingAs($other);
        try {
            Livewire::test(EditSrsDeck::class, ['record' => $deck->getRouteKey()])
                ->fillForm(['visibility' => 'public'])
                ->call('save');
        } catch (\Throwable) {
            // Чужой преподаватель не открывает колоду чужого урока.
        }

        $this->assertSame('private', $deck->fresh()->visibility);
        $this->assertSame($lesson->id, (int) $deck->fresh()->lesson_id);
        $this->get('/koloda/'.$slug)->assertNotFound();
    }

    public function test_saving_a_bound_lesson_deck_cannot_drop_the_lesson_or_publish_it(): void
    {
        [, $lesson] = $this->ownLessonDeck('MODEL_GUARD_FRONT');
        $deck = SrsDeck::query()->where('lesson_id', $lesson->id)->firstOrFail();
        $cardId = $deck->cards()->value('id');

        $deck->lesson_id = null;
        $deck->course_id = null;
        $deck->visibility = 'public';
        $deck->save();

        $deck->refresh();
        $this->assertSame($lesson->id, (int) $deck->lesson_id);
        $this->assertSame('private', $deck->visibility);
        $this->assertSame($cardId, $deck->cards()->value('id'));
        $this->get('/koloda/'.$deck->slug)->assertNotFound();
    }

    public function test_admin_cannot_publish_a_lesson_deck_but_can_publish_a_catalog_deck(): void
    {
        [, $lesson] = $this->ownLessonDeck('ADMIN_LESSON_CARD');
        $lessonDeck = SrsDeck::query()->where('lesson_id', $lesson->id)->firstOrFail();
        $catalog = SrsDeck::create([
            'note_type_id' => $this->noteType->id,
            'name' => 'Черновик каталога',
            'slug' => 'catalog-draft',
            'language' => 'sa',
            'visibility' => 'private',
        ]);

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $this->actingAs($admin);

        Livewire::test(EditSrsDeck::class, ['record' => $lessonDeck->getRouteKey()])
            ->fillForm(['visibility' => 'public'])
            ->call('save')
            ->assertHasFormErrors(['visibility']);
        $this->assertSame('private', $lessonDeck->fresh()->visibility);

        Livewire::test(EditSrsDeck::class, ['record' => $catalog->getRouteKey()])
            ->fillForm(['visibility' => 'public'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('public', $catalog->fresh()->visibility);
    }

    private function teacherUser(): User
    {
        $teacher = Teacher::query()->create([
            'name' => 'Препод колод',
            'email' => 'publish-gate-'.uniqid().'@example.test',
        ]);

        return User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
    }

    /**
     * @return array{0: User, 1: Lesson}
     */
    private function ownLessonDeck(string $front): array
    {
        $teacher = $this->teacherUser();
        $course = Course::factory()->create([
            'teacher_id' => $teacher->teacher_id,
            'title' => 'Курс флешкарт',
            'is_active' => true,
        ]);
        $lesson = Lesson::factory()->create([
            'course_id' => $course->id,
            'title' => 'Урок с картами',
            'flash_cards' => [['front' => $front, 'back' => 'ответ']],
        ]);
        LessonFlashCardsSync::sync($lesson->fresh());

        return [$teacher, $lesson];
    }

    private function privateDeck(User $owner, string $slug, string $front): SrsDeck
    {
        $deck = SrsDeck::create([
            'user_id' => $owner->id,
            'note_type_id' => $this->noteType->id,
            'name' => 'Личная колода',
            'slug' => $slug,
            'language' => 'sa',
            'visibility' => 'private',
        ]);
        SrsCard::create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['front' => $front, 'back' => 'ответ'],
        ]);

        return $deck;
    }
}
