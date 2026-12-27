<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\HindiAgentDrillsReview;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Services\HindiTranscriptDrills;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class HindiAgentDrillsReviewQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $teacher = Teacher::create(['name' => 'Синтетический преподаватель']);
        $this->teacherId = $teacher->id;
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
    }

    private int $teacherId;

    public function test_lesson_read_is_batched_without_changing_review_order_or_sources(): void
    {
        // IDs and lesson ranks deliberately differ from the programme's order.
        $next = Course::factory()->create(['title' => 'Продолжение', 'continues_from_lesson' => 80]);
        $first = Course::factory()->create(['title' => 'Первая часть', 'continues_from_lesson' => 1]);
        $next->update(['predecessor_course_id' => $first->id]);
        $parallel = Course::factory()->create(['title' => 'Параллельная группа', 'continues_from_lesson' => 100]);
        $empty = Course::factory()->count(3)->create()->modelKeys();
        $inactive = Course::factory()->create(['is_active' => false]);
        $other = Course::factory()->create();
        Course::query()
            ->whereIn('id', [$first->id, $next->id, $parallel->id, $inactive->id, $other->id, ...$empty])
            ->update(['teacher_id' => $this->teacherId]);
        $this->configureSeeds([$parallel->id, $next->id, ...$empty, $inactive->id]);

        $text = 'lesson_materials/review-query-fixture.txt';
        $transcript = 'transcripts/review-query-fixture.json';
        $files = [
            $text => '«pānī» — вода.',
            $transcript => json_encode([
                'metadata' => ['source' => HindiTranscriptDrills::SOURCE_YOUTUBE_NOVA3],
                'results' => ['channels' => [['alternatives' => [['words' => [
                    ['punctuated_word' => '«kitāb»', 'start' => 0, 'end' => 1],
                    ['punctuated_word' => '—', 'start' => 1, 'end' => 2],
                    ['punctuated_word' => 'книга.', 'start' => 2, 'end' => 3],
                ]]]]]],
            ], JSON_THROW_ON_ERROR),
        ];
        $public = Mockery::mock(FilesystemAdapter::class);
        $public->shouldReceive('fileExists')->andReturnUsing(fn (string $path): bool => isset($files[$path]));
        $public->shouldReceive('lastModified')->andReturn(1);
        $public->shouldReceive('get')->andReturnUsing(fn (string $path): string => $files[$path]);
        $local = Mockery::mock(FilesystemAdapter::class);
        $local->shouldReceive('fileExists')->andReturn(false);
        Storage::shouldReceive('disk')->with('public')->andReturn($public);
        Storage::shouldReceive('disk')->with('local')->andReturn($local);

        $late = Lesson::factory()->for($first)->create(['title' => 'Поздний урок', 'sort_order' => 7, 'attachments' => [$text]]);
        $combined = Lesson::factory()->for($first)->create([
            'title' => 'Урок с двумя источниками', 'sort_order' => 2, 'transcript_file' => $transcript, 'attachments' => [$text],
        ]);
        $tie = Lesson::factory()->for($first)->create(['title' => 'Урок с тем же номером', 'sort_order' => 2, 'homework_attachments' => [$text]]);
        Lesson::factory()->for($first)->create(['sort_order' => 1]); // No drills.
        $continued = Lesson::factory()->for($next)->create(['title' => 'Продолжение занятий', 'sort_order' => 1, 'attachments' => [$text]]);
        $standalone = Lesson::factory()->for($parallel)->create(['title' => 'Отдельное занятие', 'sort_order' => 1, 'attachments' => [$text]]);
        foreach ([$inactive, $other] as $course) {
            Lesson::factory()->for($course)->create(['sort_order' => 1, 'attachments' => [$text]]);
        }

        [$response, $reads] = $this->getReview();
        $sections = (new Crawler($response->getContent()))->filter('[data-testid="hindi-agent-drills-lesson"]');
        $this->assertSame(
            array_map(fn (Lesson $lesson): string => (string) $lesson->id, [$combined, $tie, $late, $continued, $standalone]),
            $sections->each(fn (Crawler $section): ?string => $section->attr('data-lesson-id')),
        );
        $this->assertStringContainsString('источник: deepgram-nova-3', $sections->eq(0)->text());
        $this->assertStringContainsString('источник: attachment', $sections->eq(1)->text());
        $this->assertSame(
            ['translate Как по-русски: kitāb ответ: книга', 'translate Как по-русски: pānī ответ: вода'],
            $sections->eq(0)->filter('[data-testid="hindi-agent-drills-item"]')->each(fn (Crawler $item): string => $item->text()),
        );

        $this->assertCount(1, $reads, 'One projected lesson SELECT for the full selected programme.');
        $this->assertStringStartsWith(
            'select id, course_id, title, sort_order, transcript_file, attachments, homework_attachments from lessons',
            $reads[0],
        );
    }

    public function test_no_matching_shells_keep_the_empty_state_and_skip_lesson_reads(): void
    {
        $this->configureSeeds([]);
        Storage::shouldReceive('disk')->never();

        [$response, $reads] = $this->getReview();
        $response->assertSee('Сейчас нет ни одного агентского задания на хинди-потоках.');
        $this->assertSame([], $reads);
    }

    /** @param list<int> $ids */
    private function configureSeeds(array $ids): void
    {
        config(['programme.hindi' => [
            'category_slug' => 'review-query-test-only',
            'course_ids' => $ids,
            'title_likes' => ['review-query-test-only'],
            'slug_likes' => ['review-query-test-only'],
        ]]);
    }

    /** @return array{TestResponse, list<string>} */
    private function getReview(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(HindiAgentDrillsReview::getUrl())->assertOk();
            $reads = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
        }

        $reads = array_map(fn (string $sql): string => strtolower(str_replace(['"', chr(96)], '', $sql)), $reads);

        return [$response, array_values(array_filter($reads, fn (string $sql): bool => str_contains($sql, ' from lessons') && str_contains($sql, 'sort_order')))];
    }
}
