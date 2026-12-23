<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\HindiAgentDrillsReview;
use App\Models\Category;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H3206 — teacher cabinet list of agent Hindi drills.
 */
class HindiAgentDrillsReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_teacher_sees_fixture_cloze_on_the_review_page(): void
    {
        $hindi = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $staff = Teacher::create(['name' => 'Kostina']);
        $course = Course::factory()->create([
            'title' => 'Хинди гр. 1',
            'slug' => 'hindi-gr1-agent-review',
            'teacher_id' => $staff->id,
        ]);
        $course->categories()->attach($hindi->id);
        $lesson = Lesson::factory()->for($course)->create([
            'title' => 'Начальная №1',
            'sort_order' => 1,
            'is_published' => true,
            'transcript_file' => 'transcripts/lesson-agent-review.json',
        ]);
        Storage::disk('public')->put(
            $lesson->transcript_file,
            (string) file_get_contents(base_path('tests/fixtures/hindi_transcript/hindi_lesson_sample.json')),
        );

        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $staff->id,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacher);

        $disk = Storage::disk('public');
        $lastModifiedReads = 0;
        $instrumented = \Mockery::mock($disk);
        $instrumented->shouldReceive('lastModified')
            ->with($lesson->transcript_file)
            ->andReturnUsing(function (string $path) use ($disk, &$lastModifiedReads): int {
                $lastModifiedReads++;

                return $disk->lastModified($path);
            });
        Storage::set('public', $instrumented);

        $this->assertTrue(HindiAgentDrillsReview::canAccess());
        $this->get(HindiAgentDrillsReview::getUrl())
            ->assertOk()
            ->assertSee('data-testid="hindi-agent-drills-review"', false)
            ->assertSee('data-testid="hindi-agent-drills-item"', false)
            ->assertSee('Как по-русски: kitāb', false)
            ->assertSee('источник: zoom-or-n8n');
        // Cold parsing checks the stored transcript separately from the drill cache.
        $this->assertSame(2, $lastModifiedReads);
        $lastModifiedReads = 0;
        $this->get(HindiAgentDrillsReview::getUrl())
            ->assertOk()
            ->assertSee('Как по-русски: kitāb', false)
            ->assertSee('источник: zoom-or-n8n');
        $this->assertSame(1, $lastModifiedReads);
    }

    public function test_review_loads_only_lesson_fields_needed_by_the_extractors(): void
    {
        $hindi = Category::factory()->create(['name' => 'Хинди', 'slug' => 'hindi']);
        $staff = Teacher::create(['name' => 'Синтетический преподаватель']);
        $course = Course::factory()->create([
            'title' => 'Хинди гр. 1', 'slug' => 'hindi-gr1-projection',
            'teacher_id' => $staff->id,
        ]);
        $course->categories()->attach($hindi->id);
        $lessons = [];
        foreach (['attachments', 'homework_attachments'] as $index => $field) {
            $path = "lesson_materials/fixture-{$index}.txt";
            Storage::disk('public')->put($path, (string) file_get_contents(base_path('tests/fixtures/hindi_attachments/handout.txt')));
            $lessons[] = Lesson::factory()->for($course)->create([
                'title' => 'Синтетическое занятие '.($index + 1),
                'sort_order' => $index + 1,
                'content_html' => '<p>'.str_repeat('Unused body ', 1000).'</p>',
                $field => [$path],
            ]);
        }
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $staff->id]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(HindiAgentDrillsReview::getUrl())->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $reads = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'lessons') && str_contains($query['query'], 'sort_order'));
        $this->assertNotEmpty($reads);
        foreach ($reads as $query) {
            $sql = strtolower(str_replace(['"', chr(96)], '', $query['query']));
            $this->assertStringStartsWith('select id, course_id, title, sort_order, transcript_file, attachments, homework_attachments from lessons', $sql);
        }

        $crawler = new Crawler($response->getContent());
        $sections = $crawler->filter('[data-testid="hindi-agent-drills-lesson"]');
        $this->assertCount(2, $sections);
        foreach ($lessons as $index => $lesson) {
            $section = $sections->eq($index);
            $this->assertSame((string) $lesson->id, $section->attr('data-lesson-id'));
            $this->assertStringContainsString($lesson->title, $section->text());
            $this->assertStringContainsString('Как по-русски: kitāb', $section->text());
        }
    }

    public function test_manager_is_forbidden(): void
    {
        $manager = User::factory()->create(['role' => Roles::MANAGER]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($manager);

        $this->assertFalse(HindiAgentDrillsReview::canAccess());
        $this->get(HindiAgentDrillsReview::getUrl())->assertForbidden();
    }
}
