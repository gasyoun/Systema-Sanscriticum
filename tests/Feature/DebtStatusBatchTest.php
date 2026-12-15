<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Пакетная смена статуса обучения (debts:status-batch).
 *
 * Это единственное действие контура, которое снимает долг с человека, поэтому
 * тесты держат три обещания: без --apply ничего не пишется; битая строка
 * отменяет ВЕСЬ прогон (fail-closed, а не «применили что смогли»); применение
 * оставляет журнал, по которому видно, кто и когда снял долг.
 */
class DebtStatusBatchTest extends TestCase
{
    use RefreshDatabase;

    private string $csv;

    private string $journalDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->csv = storage_path('app/testing/status-batch.csv');
        $this->journalDir = storage_path('app/testing/status-journal');
        @mkdir(dirname($this->csv), 0775, true);
        @mkdir($this->journalDir, 0775, true);
        @unlink($this->csv);
        foreach (glob($this->journalDir.'/*.json') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** Пара (студент, курс) со строкой course_user. */
    private function pair(string $status = 'Записался', ?int $left = null): array
    {
        $course = Course::factory()->create(['is_active' => true, 'slug' => 'batch-'.fake()->unique()->numerify('####')]);
        $user = User::factory()->create();
        $user->courses()->attach($course->id, [
            'status' => $status,
            'left_after_block' => $left,
        ]);

        return [$user, $course];
    }

    private function writeCsv(string $body): void
    {
        file_put_contents($this->csv, "uid,cid,status,left_after_block\n".$body);
    }

    private function pivot(int $uid, int $cid): array
    {
        $row = DB::table('course_user')->where('user_id', $uid)->where('course_id', $cid)->first(['status', 'left_after_block']);

        return ['status' => $row?->status, 'left' => $row?->left_after_block !== null ? (int) $row->left_after_block : null];
    }

    private function runBatch(bool $apply = false): int
    {
        return $this->artisan('debts:status-batch', [
            '--file' => $this->csv,
            '--journal' => $this->journalDir,
            '--apply' => $apply,
        ])->run();
    }

    /** @test */
    public function it_does_not_write_without_apply(): void
    {
        [$user, $course] = $this->pair();
        $this->writeCsv("{$user->id},{$course->id},Покинул,3\n");

        $this->assertSame(0, $this->runBatch());

        $this->assertSame(['status' => 'Записался', 'left' => null], $this->pivot($user->id, $course->id));
        $this->assertSame([], glob($this->journalDir.'/*.json') ?: []);
    }

    /** @test */
    public function it_applies_status_and_exit_block_and_keeps_a_journal(): void
    {
        [$user, $course] = $this->pair();
        $this->writeCsv("{$user->id},{$course->id},Покинул,11\n");

        $this->assertSame(0, $this->runBatch(true));

        $this->assertSame(['status' => 'Покинул', 'left' => 11], $this->pivot($user->id, $course->id));

        $files = glob($this->journalDir.'/*.json') ?: [];
        $this->assertCount(1, $files);
        $journal = json_decode((string) file_get_contents($files[0]), true);
        $this->assertSame($user->id, $journal['changes'][0]['uid']);
        $this->assertSame('Записался', $journal['changes'][0]['from_status']);
        $this->assertSame('Покинул', $journal['changes'][0]['to_status']);
    }

    /** @test */
    public function it_refuses_the_whole_file_on_an_unknown_status(): void
    {
        [$good, $goodCourse] = $this->pair();
        [$bad, $badCourse] = $this->pair();

        $this->writeCsv("{$good->id},{$goodCourse->id},Покинул,3\n{$bad->id},{$badCourse->id},Исключен,2\n");

        $this->assertSame(1, $this->runBatch(true));

        // Ни одна строка не применена — включая валидную.
        $this->assertSame(['status' => 'Записался', 'left' => null], $this->pivot($good->id, $goodCourse->id));
        $this->assertSame(['status' => 'Записался', 'left' => null], $this->pivot($bad->id, $badCourse->id));
        $this->assertSame([], glob($this->journalDir.'/*.json') ?: []);
    }

    /** @test */
    public function it_can_roll_back_to_the_active_status(): void
    {
        [$user, $course] = $this->pair('Покинул', 5);
        $this->writeCsv("{$user->id},{$course->id},Записался,\n");

        $this->assertSame(0, $this->runBatch(true));

        // Откат: человек снова в выборке должников, блок выхода снят.
        $this->assertSame(['status' => 'Записался', 'left' => null], $this->pivot($user->id, $course->id));
    }

    /** @test */
    public function it_is_idempotent_and_skips_pairs_without_a_pivot_row(): void
    {
        [$user, $course] = $this->pair('Приостановка', 4);
        $stranger = User::factory()->create();

        $this->writeCsv("{$user->id},{$course->id},Приостановка,4\n{$stranger->id},{$course->id},Покинул,2\n");

        $this->assertSame(0, $this->runBatch(true));

        // «Уже так» и «нет строки course_user» не пишутся и не падают.
        $this->assertSame(['status' => 'Приостановка', 'left' => 4], $this->pivot($user->id, $course->id));
        $this->assertNull(DB::table('course_user')->where('user_id', $stranger->id)->first());
    }
}
