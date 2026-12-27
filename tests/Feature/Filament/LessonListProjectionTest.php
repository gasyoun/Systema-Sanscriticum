<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\LessonResource;
use App\Filament\Resources\LessonResource\Pages\ListLessons;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class LessonListProjectionTest extends TestCase
{
    use RefreshDatabase;

    private const DISPLAY_FIELDS = [
        'id', 'course_id', 'group_id', 'title', 'block_number',
        'block_half', 'sort_order', 'is_free', 'show_on_main', 'transcript_file',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::shouldReceive('disk')->never();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_admin_lesson_list_only_hydrates_displayed_fields(): void
    {
        $course = Course::factory()->create(['title' => 'Учебный курс, проекция']);
        $group = Group::create(['name' => 'Группа для проверки списка']);
        $course->groups()->attach($group);
        $lessons = [];
        for ($number = 8; $number >= 1; $number--) {
            $lessons[$number] = Lesson::factory()->for($course)->create([
                'group_id' => $group->id,
                'title' => 'Учебный урок '.$number,
                'sort_order' => $number,
                'block_number' => 2,
                'block_half' => 1,
                'is_free' => $number === 1,
                'show_on_main' => $number === 1,
                'transcript_file' => $number === 1 ? 'transcripts/metadata-only.json' : null,
                'content_html' => '<p>'.str_repeat('Синтетическое содержимое.', 800).'</p>',
                'homework_prompt' => 'Синтетическая инструкция, не нужна списку',
            ]);
        }
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $hydrated = [];
        Lesson::retrieved(function (Lesson $lesson) use (&$hydrated): void {
            $hydrated[$lesson->id] = array_keys($lesson->getAttributes());
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(LessonResource::getUrl())->assertOk();
            $sql = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
        }

        $response->assertSeeText($course->title)
            ->assertSeeText($group->name)
            ->assertSeeText('1-я половина')
            ->assertSee(LessonResource::getUrl('edit', ['record' => $lessons[1]]), false)
            ->assertSee(route('admin.lesson.transcript', $lessons[1]), false)
            ->assertDontSee(route('admin.lesson.transcript', $lessons[2]), false);
        $titles = (new Crawler($response->getContent()))->filter('tbody .fi-table-cell-title')
            ->each(fn (Crawler $cell): string => $cell->text());
        $this->assertSame(array_map(fn (int $number): string => 'Учебный урок '.$number, range(1, 8)), $titles);
        $this->assertSame([], array_values(array_filter($sql, fn (string $query): bool => preg_match('/^\s*(insert|update|delete|replace)\b/i', $query) === 1)));

        foreach ($lessons as $lesson) {
            $this->assertEqualsCanonicalizing(self::DISPLAY_FIELDS, $hydrated[$lesson->id]);
        }
    }

    public function test_fresh_component_still_resolves_full_row_and_selection_for_staff(): void
    {
        $primary = Teacher::create(['name' => 'Преподаватель фикстуры']);
        $coTeacher = Teacher::create(['name' => 'Сопреподаватель фикстуры']);
        $course = Course::factory()->create(['teacher_id' => $primary->id]);
        $course->teachers()->attach($coTeacher);
        $lesson = Lesson::factory()->for($course)->create([
            'group_id' => null,
            'title' => 'Учебный урок, совпадение',
            'content_html' => '<p>Полное тестовое содержание</p>',
            'homework_prompt' => 'Полное тестовое задание',
        ]);
        Lesson::factory()->for($course)->create(['title' => 'Другое занятие']);
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $coTeacher->id]));

        $page = $this->newListComponent($course);
        $row = $page->getTableRecords()->getCollection()->sole();
        $this->assertSame($lesson->id, $row->id);
        $this->assertTrue(LessonResource::canEdit($row));
        $this->assertSame(LessonResource::getUrl('edit', ['record' => $lesson]), $page->getTable()->getRecordUrl($row));

        // Replay only key-based state in a fresh component and resolve the models.
        // No action, edit form, export or upload is mounted or called.
        $later = $this->newListComponent($course);
        $later->mountedTableActionRecord = (string) $lesson->id;
        $later->selectedTableRecords = [(string) $lesson->id];
        $exportQuery = $later->getTableQueryForExport()->whereKey($lesson->id);
        foreach ([
            $later->getMountedTableActionRecord(),
            $later->getSelectedTableRecords()->sole(),
            $exportQuery->firstOrFail(),
        ] as $full) {
            $this->assertSame($lesson->content_html, $full->content_html);
            $this->assertSame($lesson->homework_prompt, $full->homework_prompt);
        }
        $this->assertEqualsCanonicalizing(self::DISPLAY_FIELDS, array_keys($row->getAttributes()));
    }

    private function newListComponent(Course $course): ListLessons
    {
        $page = new ListLessons;
        $page->setId('synthetic-lesson-list');
        $page->tableFilters = ['course_id' => ['value' => $course->id], 'group_id' => ['value' => 'none']];
        $page->tableSearch = 'совпадение';
        $page->mount();
        $page->mountInteractsWithTable();
        $page->bootedInteractsWithTable();

        return $page;
    }
}
