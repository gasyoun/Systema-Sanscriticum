<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Editor\Resources\LectureDraftResource;
use App\Filament\Editor\Resources\LectureDraftResource\Pages\ListLectureDrafts;
use App\Models\Course;
use App\Models\LectureDraft;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class LectureDraftListProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_editor_draft_index_loads_only_displayed_related_fields(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('editor'));
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $this->actingAs($admin);
        $course = Course::factory()->create(['title' => 'Синтетический курс', 'description' => str_repeat('synthetic description ', 500)]);
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Синтетический урок', 'content_html' => str_repeat('synthetic content ', 500)]);
        $draft = LectureDraft::create([
            'title' => 'Синтетический черновик',
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $admin->id,
            'status' => LectureDraft::STATUS_DRAFT,
        ]);
        $unlinked = LectureDraft::create(['title' => 'Черновик без привязки', 'status' => LectureDraft::STATUS_DRAFT]);

        $this->get(LectureDraftResource::getUrl('index', panel: 'editor'))
            ->assertOk()->assertSee('Синтетический черновик')->assertSee('Синтетический курс')->assertSee('Синтетический урок');

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            Livewire::test(ListLectureDrafts::class)
                ->assertSuccessful()
                ->assertCanSeeTableRecords([$draft, $unlinked])
                ->assertTableColumnStateSet('course.title', $course->title, $draft->getKey())
                ->assertTableColumnStateSet('lesson.title', $lesson->title, $draft->getKey());
            $queries = collect(DB::getQueryLog())->pluck('query')
                ->map(fn (string $sql): string => strtolower(str_replace(['"', '`'], '', $sql)));
            foreach (['select id, title from courses', 'select id, title from lessons', 'select id, name from users'] as $projection) {
                $this->assertTrue($queries->contains(fn (string $sql): bool => str_contains($sql, $projection)), $projection);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
