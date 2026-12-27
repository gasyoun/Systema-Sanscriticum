<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Lecture\ClipSpanPlanner;
use App\Support\TranscriptParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * Расшифровка Deepgram из n8n-сценария записи занятия.
 *
 * Нарезка клипов читает единственный источник границ — `lesson.transcript_file`
 * (`ClipSpanPlanner`). На проде он был пуст у всех уроков: Deepgram-ответ уходил
 * в Google Drive и субтитры Rutube, а в LMS не попадал, поэтому «Нарезать
 * лекцию» всегда давала пустой список спанов.
 */
class LessonTranscriptIngestTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-key';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.lesson_sync.secret', self::SECRET);
        Storage::fake('public');
        Storage::fake('local');
    }

    private function lesson(): Lesson
    {
        return Lesson::factory()->create([
            'course_id' => Course::factory()->create()->id,
            'title' => 'Грамматика санскрита №53',
            'is_published' => true,
        ]);
    }

    /**
     * Слова Deepgram: пары «слово + таймкод», из них парсер собирает предложения.
     *
     * @return array<string, mixed>
     */
    private function deepgram(int $words = 240): array
    {
        $list = [];
        for ($i = 0; $i < $words; $i++) {
            $last = ($i % 12) === 11; // каждое 12-е слово закрывает предложение
            $list[] = [
                'word' => 'слово'.$i,
                'punctuated_word' => 'слово'.$i.($last ? '.' : ''),
                'start' => $i * 2.0,
                'end' => $i * 2.0 + 1.5,
            ];
        }

        return ['results' => ['channels' => [['alternatives' => [['words' => $list]]]]]];
    }

    public function test_it_rejects_a_request_without_the_secret(): void
    {
        $lesson = $this->lesson();

        $this->postJson("/api/lessons/{$lesson->id}/transcript", $this->deepgram())
            ->assertStatus(401);

        $this->assertNull($lesson->fresh()->transcript_file);
    }

    public function test_it_stores_the_transcript_and_makes_the_lesson_cuttable(): void
    {
        $lesson = $this->lesson();

        $response = $this->withHeaders(['X-Secret-Key' => self::SECRET])
            ->postJson("/api/lessons/{$lesson->id}/transcript", $this->deepgram());

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'lesson_id' => $lesson->id,
                'transcript_file' => "transcripts/lesson-{$lesson->id}.json",
            ]);

        $this->assertGreaterThan(0, $response->json('sentences'));

        $lesson->refresh();
        $this->assertSame("transcripts/lesson-{$lesson->id}.json", $lesson->transcript_file);
        Storage::disk('local')->assertExists($lesson->transcript_file);

        // Ради этого всё и делается: спаны для нарезки перестают быть пустыми.
        $this->assertNotEmpty(ClipSpanPlanner::planSpans($lesson));
    }

    /** n8n оборачивает item-ы в массив — парсер это понимает, ручка тоже. */
    public function test_it_accepts_the_n8n_item_wrapper(): void
    {
        $lesson = $this->lesson();

        $this->withHeaders(['X-Secret-Key' => self::SECRET])
            ->postJson("/api/lessons/{$lesson->id}/transcript", [
                'transcript' => [['json' => $this->deepgram()]],
            ])
            ->assertOk();

        $this->assertNotEmpty(ClipSpanPlanner::planSpans($lesson->fresh()));
    }

    /**
     * Пустой транскрипт хуже отказа: урок выглядел бы готовым к нарезке,
     * а спанов бы не было.
     */
    public function test_it_refuses_a_payload_without_words(): void
    {
        $lesson = $this->lesson();

        $this->withHeaders(['X-Secret-Key' => self::SECRET])
            ->postJson("/api/lessons/{$lesson->id}/transcript", ['results' => ['channels' => []]])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');

        $this->assertNull($lesson->fresh()->transcript_file);
    }

    /** Повторная заливка перезаписывает тот же файл, дублей не плодит. */
    public function test_reposting_overwrites_the_same_file(): void
    {
        $lesson = $this->lesson();

        $this->withHeaders(['X-Secret-Key' => self::SECRET])
            ->postJson("/api/lessons/{$lesson->id}/transcript", $this->deepgram(120))
            ->assertOk();

        $second = $this->withHeaders(['X-Secret-Key' => self::SECRET])
            ->postJson("/api/lessons/{$lesson->id}/transcript", $this->deepgram(360))
            ->assertOk();

        $this->assertSame(
            "transcripts/lesson-{$lesson->id}.json",
            $second->json('transcript_file'),
        );

        $stored = json_decode(Storage::disk('local')->get("transcripts/lesson-{$lesson->id}.json"), true);
        $this->assertCount(360, $stored['results']['channels'][0]['alternatives'][0]['words']);
    }

    public function test_same_mtime_reposting_refreshes_the_student_transcript_without_discarding_it_on_a_failed_write(): void
    {
        Bus::fake();
        Http::preventStrayRequests();
        Mail::fake();
        config(['cache.default' => 'array']);

        $course = Course::factory()->create(['slug' => 'fixture-transcript-course']);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);
        $lesson = Lesson::factory()->free()->for($course)->create(['group_id' => $group->id]);

        $path = "transcripts/lesson-{$lesson->id}.json";
        $local = Storage::disk('local');
        $writes = 0;
        $reads = 0;
        $sameMtimeDisk = Mockery::mock($local);
        $sameMtimeDisk->shouldReceive('put')->with($path, Mockery::type('string'))
            ->andReturnUsing(function (string $file, string $contents) use ($local, &$writes): bool {
                if (++$writes === 3) {
                    return false;
                }

                $written = $local->put($file, $contents);
                if ($written) {
                    // Model two uploads inside one filesystem timestamp tick,
                    // without making the test depend on the machine's speed.
                    touch($local->path($file), 1700000000);
                    clearstatcache(true, $local->path($file));
                }

                return $written;
            });
        $sameMtimeDisk->shouldReceive('get')->with($path)
            ->andReturnUsing(function (string $file) use ($local, &$reads): string {
                $reads++;

                return $local->get($file);
            });
        Storage::set('local', $sameMtimeDisk);

        $payload = static fn (array $words): array => [
            'results' => ['channels' => [['alternatives' => [['words' => $words]]]]],
        ];
        $first = $payload([
            ['word' => 'Первый', 'punctuated_word' => 'Первый', 'start' => 0, 'end' => 0.4],
            ['word' => 'текст', 'punctuated_word' => 'текст.', 'start' => 0.4, 'end' => 1],
        ]);
        $second = $payload([
            ['word' => 'Новый', 'punctuated_word' => 'Новый.', 'start' => 2, 'end' => 3],
            ['word' => 'Точный', 'punctuated_word' => 'Точный.', 'start' => 4, 'end' => 5],
        ]);
        $upload = fn (array $data) => $this->postJson(
            "/api/lessons/{$lesson->id}/transcript",
            ['transcript' => $data, 'quiet' => true],
            ['X-Secret-Key' => self::SECRET],
        );

        $upload($first)->assertOk()->assertJsonPath('sentences', 1);
        $this->assertSame(1700000000, $local->lastModified($path));
        $this->assertSame($first, json_decode($local->get($path), true));
        $url = route('student.lesson', [$course->slug, $lesson->id]);
        $this->actingAs($student)->get($url)->assertOk()
            ->assertSee('Первый текст.');

        $response = $upload($second)->assertOk();
        $this->assertSame(1700000000, $local->lastModified($path));
        $secondBytes = $local->get($path);
        $this->assertSame($second, json_decode($secondBytes, true));
        $page = $this->get($url)->assertOk();
        $this->assertSame(
            [2, ['Новый.', 'Точный.']],
            [$response->json('sentences'), array_column($page->viewData('transcriptSentences'), 'text')],
        );
        $page->assertSeeInOrder(['Новый.', 'Точный.'])->assertDontSee('Первый текст.');
        $this->assertSame([2.0, 4.0], array_column(TranscriptParser::sentencesFromStoredFile($path), 'start'));

        // The third fake upload leaves the existing file untouched. This
        // change must not evict the good cached parse on an unsuccessful put.
        $readsBeforeFailure = $reads;
        $upload($first);
        $this->assertSame($secondBytes, $local->get($path));
        $this->assertSame(['Новый.', 'Точный.'], array_column(TranscriptParser::sentencesFromStoredFile($path), 'text'));
        $this->assertSame($readsBeforeFailure, $reads);
        $this->assertSame(3, $writes);
    }

    /** Неизвестный урок — 404, а не тихое создание файла в пустоту. */
    public function test_unknown_lesson_is_a_404(): void
    {
        $this->withHeaders(['X-Secret-Key' => self::SECRET])
            ->postJson('/api/lessons/999999/transcript', $this->deepgram())
            ->assertStatus(404);
    }
}
