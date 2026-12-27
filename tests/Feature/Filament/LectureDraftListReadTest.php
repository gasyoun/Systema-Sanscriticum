<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Course;
use App\Models\LectureDraft;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LectureDraftListReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_loads_list_columns_without_the_editor_payload(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $course = Course::factory()->create(['title' => 'Курс для списка лекций']);
        $lesson = Lesson::factory()->create(['course_id' => $course->id, 'title' => 'Урок для списка лекций']);
        $draft = LectureDraft::create([
            'slug' => 'list-probe-draft',
            'title' => 'Синтетическая лекция',
            'status' => LectureDraft::STATUS_BUILT,
            'created_by' => $admin->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'meta' => ['lecturer' => 'Синтетический лектор'],
            'data_json_path' => 'lectures/synthetic/data.json',
            'output_html_path' => 'lectures/synthetic/output.html',
            'slides_dir' => 'lectures/synthetic/slides',
            'error_log' => str_repeat('synthetic diagnostic ', 256),
        ]);
        $other = LectureDraft::create([
            'slug' => 'list-probe-other',
            'title' => 'Непривязанная лекция',
            'status' => LectureDraft::STATUS_DRAFT,
            'created_by' => $admin->id,
        ]);

        $seen = [];
        LectureDraft::retrieved(static function (LectureDraft $record) use (&$seen): void {
            $seen[$record->getKey()] = array_keys($record->getAttributes());
        });

        $this->actingAs($admin)->get('/editor/lecture-drafts')
            ->assertOk()
            ->assertSee($draft->title)
            ->assertSee($other->title)
            ->assertSee($course->title)
            ->assertSee($lesson->title)
            ->assertSee('Собрано')
            ->assertSee('Черновик');

        $this->assertCount(2, $seen);
        foreach ([$draft->id, $other->id] as $id) {
            $this->assertSame(['id', 'title', 'status', 'course_id', 'lesson_id', 'created_by', 'updated_at'], $seen[$id]);
        }
    }
}
