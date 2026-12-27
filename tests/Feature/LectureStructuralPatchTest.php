<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LectureDraft;
use App\Models\User;
use App\Services\Lecture\LectureStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase B: структурная правка через HTTP-эндпоинт редактора применяется к data.json
 * на диске (с бэкапом). rebuild=false — не дёргаем Python-сборщик.
 */
class LectureStructuralPatchTest extends TestCase
{
    use RefreshDatabase;

    private function draftWithData(): LectureDraft
    {
        Storage::fake('local');

        $draft = LectureDraft::create([
            'title' => 'Лекция',
            'status' => LectureDraft::STATUS_BUILT,
        ]);

        Storage::disk('local')->put("lectures/{$draft->id}/data.json", json_encode([
            'sections' => [[
                'id' => 's1',
                'content' => [
                    ['type' => 'speech', 'paragraphs' => [['text' => 'Первый', 't' => 1]]],
                    ['type' => 'figure', 'src' => 'a.jpg', 'caption' => 'К'],
                    ['type' => 'speech', 'paragraphs' => [['text' => 'Второй']]],
                ],
            ]],
        ], JSON_UNESCAPED_UNICODE));

        return $draft;
    }

    private function dataOnDisk(LectureDraft $draft): array
    {
        return json_decode(Storage::disk('local')->get("lectures/{$draft->id}/data.json"), true);
    }

    public function test_successive_saves_keep_each_rollback_version(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        $this->travelTo(now()->startOfSecond());

        $editor = User::factory()->create(['is_lecture_editor' => true]);
        $draft = $this->draftWithData();
        $draft->update(['created_by' => $editor->id]);
        $storage = app(LectureStorage::class);
        $disk = Storage::disk('local');
        $backupDir = "lectures/{$draft->id}/backups/";
        $legacy = '20200101_120000.json';
        $legacyRestore = now()->format('Ymd_His').'_pre_restore.json';
        $original = $disk->get("lectures/{$draft->id}/data.json");
        $disk->put($backupDir.$legacy, $original);
        $disk->put($backupDir.$legacyRestore, $original);

        $save = fn (string $text) => $this->actingAs($editor)->postJson(route('editor.lecture.patch', $draft), [
            'patches' => [['section_id' => 's1', 'block_index' => 0, 'para_index' => 0, 'field' => 'text', 'value' => $text]],
            'rebuild' => false,
        ])->assertOk()->assertJson(['ok' => true, 'rebuilt' => false])->json('backup');

        $first = $save('synthetic first edit');
        $firstState = $disk->get("lectures/{$draft->id}/data.json");
        $second = $save('synthetic second edit');

        $this->assertNotSame($first, $second, 'Each acknowledged save must have its own backup.');
        $this->assertSame($original, $disk->get($backupDir.$first));
        $this->assertSame($firstState, $disk->get($backupDir.$second));
        $this->assertSame('synthetic second edit', $this->dataOnDisk($draft)['sections'][0]['content'][0]['paragraphs'][0]['text']);
        $listed = $storage->listBackups($draft);
        $this->assertSame([$second, $first, $legacyRestore, $legacy], array_column($listed, 'file'));
        $this->assertNotSame($listed[0]['label'], $listed[1]['label']);
        $this->assertSame(now()->format('d.m.Y H:i:s').' (перед откатом)', $listed[2]['label']);
        $this->assertSame('01.01.2020 12:00:00', $listed[3]['label']);

        // Saves and restores share the same ordered version sequence.
        $secondState = $disk->get("lectures/{$draft->id}/data.json");
        $storage->restoreBackup($draft, $first);
        $this->assertSame($original, $disk->get("lectures/{$draft->id}/data.json"));
        $undo = $storage->listBackups($draft)[0]['file'];
        $this->assertStringContainsString('_pre_restore', $undo);
        $this->assertSame($secondState, $disk->get($backupDir.$undo));
        $third = $save('synthetic after restore');
        $this->assertSame([$third, $undo, $second, $first, $legacyRestore, $legacy], array_column($storage->listBackups($draft), 'file'));
        $this->assertSame($original, $disk->get($backupDir.$third));
        Queue::assertNothingPushed();
    }

    public function test_successive_restores_preserve_every_state_for_undo(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        $this->travelTo(now()->startOfSecond());

        $draft = $this->draftWithData();
        $storage = app(LectureStorage::class);
        $disk = Storage::disk('local');
        $backupDir = "lectures/{$draft->id}/backups/";
        $dataPath = "lectures/{$draft->id}/data.json";
        $original = $disk->get($dataPath);
        $older = str_replace('Первый', 'synthetic older', $original);
        $newer = str_replace('Первый', 'synthetic newer', $original);
        $disk->put($backupDir.'20200101_120000.json', $older);
        $disk->put($backupDir.'20200102_120000.json', $newer);

        $storage->restoreBackup($draft, '20200101_120000.json');
        $this->assertSame($older, $disk->get($dataPath));
        $storage->restoreBackup($draft, '20200102_120000.json');
        $this->assertSame($newer, $disk->get($dataPath));

        $undos = array_values(array_filter($storage->listBackups($draft), fn (array $backup) => str_contains($backup['file'], '_pre_restore')));
        $this->assertCount(2, $undos, 'Each restore must preserve the state immediately before it.');
        $this->assertNotSame($undos[0]['label'], $undos[1]['label']);
        $this->assertSame($older, $disk->get($backupDir.$undos[0]['file']));
        $this->assertSame($original, $disk->get($backupDir.$undos[1]['file']));

        $storage->restoreBackup($draft, $undos[1]['file']);
        $this->assertSame($original, $disk->get($dataPath));
        $listed = $storage->listBackups($draft);
        $this->assertCount(5, $listed);
        $this->assertSame($newer, $disk->get($backupDir.$listed[0]['file']));
        $this->assertSame($original, $disk->get($backupDir.$undos[1]['file']));
        Queue::assertNothingPushed();
    }

    /** @test */
    public function delete_block_op_mutates_data_json_on_disk(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $draft = $this->draftWithData();

        $this->actingAs($admin)
            ->postJson(route('editor.lecture.patch', $draft), [
                'patches' => [
                    ['section_id' => 's1', 'op' => 'delete_block', 'block_index' => 1],
                ],
                'rebuild' => false,
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'count' => 1]);

        $content = $this->dataOnDisk($draft)['sections'][0]['content'];
        $this->assertCount(2, $content);
        $this->assertSame(['speech', 'speech'], array_column($content, 'type'));
    }

    /** @test */
    public function insert_block_op_adds_a_block_on_disk(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $draft = $this->draftWithData();

        $this->actingAs($admin)
            ->postJson(route('editor.lecture.patch', $draft), [
                'patches' => [['section_id' => 's1', 'op' => 'insert_block', 'block_index' => 0]],
                'rebuild' => false,
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $content = $this->dataOnDisk($draft)['sections'][0]['content'];
        $this->assertCount(4, $content); // было 3
        $this->assertSame('speech', $content[1]['type']);
    }

    /** @test */
    public function invalid_op_returns_422(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $draft = $this->draftWithData();

        // op не из белого списка → отсекается валидацией.
        $this->actingAs($admin)
            ->postJson(route('editor.lecture.patch', $draft), [
                'patches' => [['section_id' => 's1', 'op' => 'drop_database', 'block_index' => 0]],
            ])
            ->assertStatus(422);
    }

    /** @test */
    public function out_of_range_block_index_returns_422_from_patcher(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $draft = $this->draftWithData();

        $this->actingAs($admin)
            ->postJson(route('editor.lecture.patch', $draft), [
                'patches' => [['section_id' => 's1', 'op' => 'delete_block', 'block_index' => 99]],
                'rebuild' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['ok' => false]);
    }

    /** @test */
    public function non_editor_is_forbidden(): void
    {
        $student = User::factory()->create(['is_admin' => false, 'is_lecture_editor' => false]);
        $draft = $this->draftWithData();

        $this->actingAs($student)
            ->postJson(route('editor.lecture.patch', $draft), [
                'patches' => [['section_id' => 's1', 'op' => 'delete_block', 'block_index' => 0]],
            ])
            ->assertStatus(403);
    }
}
