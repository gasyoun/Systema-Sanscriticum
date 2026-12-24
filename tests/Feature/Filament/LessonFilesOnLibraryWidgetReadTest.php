<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseMaterialResource\LessonFilesOnLibraryWidget;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class LessonFilesOnLibraryWidgetReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_widget_reads_only_rendered_fields_for_latest_forty_lessons_with_files(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $course = Course::factory()->create(['title' => 'Fixture course files']);
        $ids = [];
        for ($i = 1; $i <= 42; $i++) {
            $paths = $i % 2 === 0 ? ['fixture/file-'.$i.'.pdf'] : [['path' => 'fixture/file-'.$i.'.pdf']];
            $ids[] = Lesson::factory()->create([
                'course_id' => $course->id,
                'title' => 'Fixture lesson '.$i,
                'lesson_date' => now()->subDays(100 - $i),
                'attachments' => $paths,
            ])->id;
        }
        Lesson::factory()->create(['course_id' => $course->id, 'title' => 'Empty attachment fixture', 'lesson_date' => now(), 'attachments' => []]);

        $loaded = [];
        Lesson::retrieved(static function (Lesson $lesson) use ($ids, &$loaded): void {
            if (in_array($lesson->id, $ids, true)) {
                $loaded[$lesson->id] = array_keys($lesson->getAttributes());
            }
        });

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        Livewire::withoutLazyLoading()->test(LessonFilesOnLibraryWidget::class)
            ->assertSuccessful()
            ->assertSee('Fixture course files')
            ->assertSee('file-42.pdf')
            ->assertSee('file-3.pdf')
            ->assertDontSee('file-2.pdf')
            ->assertDontSee('file-1.pdf')
            ->assertDontSee('Empty attachment fixture');

        $this->assertCount(40, $loaded);
        foreach ($loaded as $attributes) {
            $this->assertSame(['id', 'course_id', 'title', 'lesson_date', 'attachments'], $attributes);
        }
        Queue::assertNothingPushed();
    }
}
