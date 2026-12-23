<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Filament\Resources\LessonResource\Pages\ListLessons;
use App\Jobs\DispatchLectureClipExtractionJob;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Копировать в курс…» в /admin/lessons.
 *
 * Боевой повод (21-09-2026): эфир клуба лежал уроком курса вебинара «Грамматика
 * санскрита (2026)», и метку `club_efir` поставили ему прямо там — фильтр
 * «Курс = Клуб» его не видит, подписчик тоже. Правильный ход — копия в курсе
 * «Клуб» с меткой эфира, а оригинал вебинара остаётся покупным уроком.
 */
class LessonCopyToCourseTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
    }

    private function webinarLesson(Course $webinar, array $overrides = []): Lesson
    {
        return Lesson::factory()->for($webinar)->create(array_merge([
            'title' => 'Грамматика санскрита — эфир 1',
            'slug' => 'grammatika-efir-1',
            'block_number' => 1,
            'is_published' => true,
            'youtube_url' => 'https://www.youtube.com/embed/efir1',
            'rutube_url' => 'https://rutube.ru/play/embed/efir1/',
            'recording_kind' => 'course_lesson',
        ], $overrides));
    }

    /** @test */
    public function single_lesson_is_copied_into_the_club_with_efir_tag_and_original_untouched(): void
    {
        $webinar = Course::factory()->create(['title' => 'Вебинар «Грамматика санскрита» (2026)']);
        $club = Course::factory()->create(['title' => 'Клуб']);
        $existing = Lesson::factory()->for($club)->create(['sort_order' => 7, 'group_id' => null]);
        $lesson = $this->webinarLesson($webinar, ['is_preview' => true, 'homework_enabled' => true, 'textbook_lesson' => 5]);

        $this->actingAsAdmin();

        Livewire::test(ListLessons::class)
            ->callTableAction('copyToCourse', $lesson, data: [
                'target_course_id' => $club->id,
                'recording_kind' => 'club_efir',
            ])
            ->assertHasNoTableActionErrors();

        $copy = Lesson::query()->where('course_id', $club->id)->whereKeyNot($existing->id)->sole();

        $this->assertSame('Грамматика санскрита — эфир 1', $copy->title);
        $this->assertNull($copy->content_html);
        $this->assertSame('https://www.youtube.com/embed/efir1', $copy->youtube_url);
        $this->assertSame('https://rutube.ru/play/embed/efir1/', $copy->rutube_url);
        $this->assertSame('club_efir', $copy->recording_kind);
        $this->assertTrue($copy->isClubStreamRecording());
        $this->assertSame(8, $copy->sort_order, 'копия встаёт в конец курса-приёмника');
        $this->assertSame('grammatika-efir-1-k'.$club->id, $copy->slug);
        $this->assertFalse($copy->is_preview, 'пробный урок — один на курс, не переносится');
        $this->assertFalse($copy->homework_enabled);
        $this->assertNull($copy->textbook_lesson, 'номер занятия = вход в автооткрытие ДЗ, не переносится');
        $this->assertNotNull($copy->recording_attached_at);

        $lesson->refresh();
        $this->assertSame($webinar->id, (int) $lesson->course_id);
        $this->assertSame('course_lesson', $lesson->recording_kind);
        $this->assertTrue($lesson->is_preview);
    }

    public function test_copied_lesson_keeps_its_rich_body_when_reopened(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::fake('public');

        $source = Course::factory()->create(['slug' => 'fixture-copy-source']);
        $target = Course::factory()->create(['slug' => 'fixture-copy-target']);
        $group = Group::factory()->create();
        $source->groups()->attach($group->id);
        $target->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        $body = '<h2 style="color: navy">Разбор учебного примера</h2>'
            .'<p>Читаем <strong>गुरु</strong> и śiṣya.</p>'
            .'<p><a href="/c/fixture-copy-source">Сведения о курсе-источнике</a></p>';
        $attachments = ['materials/fixture-handout.txt'];
        $homeworkAttachments = ['materials/fixture-homework.txt'];
        Storage::disk('public')->put($attachments[0], 'Synthetic handout');
        Storage::disk('public')->put($homeworkAttachments[0], 'Synthetic homework reference');
        $cards = [['front' => 'गुरु', 'back' => 'учитель'], ['front' => 'śiṣya', 'back' => 'ученик']];

        $lesson = Lesson::factory()->free()->for($source)->create([
            'group_id' => $group->id,
            'topic' => 'Краткая тема',
            'content_html' => $body,
            'attachments' => $attachments,
            'homework_prompt' => 'Перечитайте учебный пример.',
            'homework_attachments' => $homeworkAttachments,
            'flash_cards' => $cards,
        ]);
        $storedBody = $lesson->fresh()->content_html;
        $this->assertNotEmpty($storedBody);

        $this->actingAsAdmin();
        Livewire::test(ListLessons::class)
            ->callTableAction('copyToCourse', $lesson, data: [
                'target_course_id' => $target->id,
                'group_id' => $group->id,
                'recording_kind' => 'keep',
            ])
            ->assertHasNoTableActionErrors();

        $copy = Lesson::query()->where('course_id', $target->id)->sole();
        $this->actingAs($student)
            ->get(route('student.lesson', [$source->slug, $lesson->id]))
            ->assertOk()
            ->assertSee($storedBody, false);
        $this->actingAs($student)
            ->get(route('student.lesson', [$target->slug, $copy->id]))
            ->assertOk()
            ->assertSee($storedBody, false);

        $this->assertSame($storedBody, $copy->fresh()->content_html);
        $this->assertSame($storedBody, $lesson->fresh()->content_html);
        $this->assertSame($attachments, $copy->attachments);
        $this->assertSame($homeworkAttachments, $copy->homework_attachments);
        $this->assertSame('Synthetic handout', Storage::disk('public')->get($copy->attachments[0]));
        $this->assertSame('Synthetic homework reference', Storage::disk('public')->get($copy->homework_attachments[0]));
        $this->assertSame($lesson->homework_prompt, $copy->homework_prompt);
        $this->assertSame($cards, $copy->flash_cards);
        $this->assertCount(2, $copy->srsDeck->cards);
        $this->assertSame($lesson->srsDeck->cards->pluck('fields')->all(), $copy->srsDeck->cards->pluck('fields')->all());
        $this->assertFalse($copy->homework_enabled);
    }

    /** @test */
    public function bulk_copy_keeps_order_and_appends_after_target_lessons_of_the_chosen_group(): void
    {
        $source = Course::factory()->create();
        $target = Course::factory()->create();
        $group = Group::factory()->create();
        $target->groups()->attach($group->id);
        Lesson::factory()->for($target)->create(['group_id' => $group->id, 'sort_order' => 3]);
        // Урок другой группы не должен сдвигать нумерацию выбранной.
        Lesson::factory()->for($target)->create(['group_id' => null, 'sort_order' => 40]);

        $lessons = collect([3, 1, 2])->map(fn (int $i) => Lesson::factory()->for($source)->create([
            'title' => "Урок {$i}",
            'content_html' => "<p>Учебный текст {$i}</p>",
            'block_number' => 1,
            'sort_order' => $i,
            'recording_kind' => 'course_lesson',
        ]));

        $this->actingAsAdmin();

        Livewire::test(ListLessons::class)
            ->callTableBulkAction('copyToCourse', $lessons, data: [
                'target_course_id' => $target->id,
                'group_id' => $group->id,
                'recording_kind' => 'keep',
            ])
            ->assertHasNoTableBulkActionErrors();

        $copies = Lesson::query()->where('course_id', $target->id)->where('group_id', $group->id)
            ->where('sort_order', '>', 3)->orderBy('sort_order')->get();

        $this->assertSame(['Урок 1', 'Урок 2', 'Урок 3'], $copies->pluck('title')->all());
        $this->assertSame([4, 5, 6], $copies->pluck('sort_order')->all());
        $this->assertSame(
            $lessons->sortBy('sort_order')->pluck('content_html')->values()->all(),
            $copies->pluck('content_html')->all(),
        );
        $this->assertSame(['course_lesson'], $copies->pluck('recording_kind')->unique()->values()->all());
        $this->assertSame(3, Lesson::query()->where('course_id', $source->id)->count(), 'оригиналы на месте');
    }

    /** @test */
    public function copy_does_not_trigger_clip_extraction_or_carry_the_transcript(): void
    {
        config(['features.content_from_lectures' => true, 'features.clip_marketing' => true]);
        Queue::fake();

        $source = Course::factory()->create();
        $target = Course::factory()->create();
        $lesson = $this->webinarLesson($source, ['transcript_file' => 'transcripts/efir1.txt']);
        // Оригинал со стенограммой законно заказал нарезку — считаем только копию.
        Queue::fake();

        $this->actingAsAdmin();

        Livewire::test(ListLessons::class)
            ->callTableAction('copyToCourse', $lesson, data: [
                'target_course_id' => $target->id,
                'recording_kind' => 'keep',
            ]);

        $copy = Lesson::query()->where('course_id', $target->id)->sole();
        $this->assertNull($copy->transcript_file);
        Queue::assertNotPushed(DispatchLectureClipExtractionJob::class);
    }

    /** @test */
    public function block_override_places_the_copy_into_the_chosen_target_block(): void
    {
        $source = Course::factory()->create();
        $target = Course::factory()->create();
        CourseBlock::factory()->for($target)->create(['number' => 2]);
        $lesson = $this->webinarLesson($source, ['block_number' => 1]);

        $this->actingAsAdmin();

        Livewire::test(ListLessons::class)
            ->callTableAction('copyToCourse', $lesson, data: [
                'target_course_id' => $target->id,
                'block_number' => 2,
                'recording_kind' => 'keep',
            ]);

        $this->assertSame(2, Lesson::query()->where('course_id', $target->id)->sole()->block_number);
    }

    /** @test */
    public function refusals_write_nothing(): void
    {
        $source = Course::factory()->create();
        $withBlocks = Course::factory()->create();
        CourseBlock::factory()->for($withBlocks)->create(['number' => 1]);
        $foreignGroup = Group::factory()->create();
        $lesson = $this->webinarLesson($source, ['block_number' => 3]);

        $this->actingAsAdmin();
        $before = Lesson::query()->count();

        // Приёмник = свой же курс.
        Livewire::test(ListLessons::class)
            ->callTableAction('copyToCourse', $lesson, data: ['target_course_id' => $source->id, 'recording_kind' => 'keep']);
        // У приёмника нет блока 3 — купившие не увидели бы копию.
        Livewire::test(ListLessons::class)
            ->callTableAction('copyToCourse', $lesson, data: ['target_course_id' => $withBlocks->id, 'recording_kind' => 'keep']);
        // Группа не из курса-приёмника.
        Livewire::test(ListLessons::class)
            ->callTableAction('copyToCourse', $lesson, data: [
                'target_course_id' => $withBlocks->id,
                'block_number' => 1,
                'group_id' => $foreignGroup->id,
                'recording_kind' => 'keep',
            ]);

        $this->assertSame($before, Lesson::query()->count());
    }

    /** @test */
    public function teacher_does_not_see_the_copy_actions(): void
    {
        $teacher = Teacher::create(['name' => 'Препод', 'email' => 'copy-teacher@example.test']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $lesson = Lesson::factory()->for($course)->create();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));

        Livewire::test(ListLessons::class)
            ->assertTableActionHidden('copyToCourse', $lesson)
            ->assertTableBulkActionHidden('copyToCourse');
    }
}
