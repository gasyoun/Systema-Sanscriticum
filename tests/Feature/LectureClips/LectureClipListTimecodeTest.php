<?php

declare(strict_types=1);

namespace Tests\Feature\LectureClips;

use App\Filament\Resources\LectureClipResource;
use App\Filament\Resources\LectureClipResource\Pages\ListLectureClips;
use App\Models\Course;
use App\Models\LectureClip;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class LectureClipListTimecodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_preserves_the_hour_in_absolute_clip_offsets(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['features.clip_marketing' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $lesson = Lesson::factory()->for(Course::factory())->create(['title' => 'Fixture lesson title', 'topic' => str_repeat('x', 8192)]);
        $clip = fn (string $title, int $start, int $end): LectureClip => LectureClip::create([
            'lesson_id' => $lesson->id,
            'title' => $title,
            'start_seconds' => $start,
            'end_seconds' => $end,
        ]);
        $early = $clip('Учебный клип в начале', 0, 65);
        $boundary = $clip('Учебный клип на границе часа', 3599, 3600);
        $late = $clip('Учебный клип после часа', 3661, 4200);

        $loaded = [];
        Lesson::retrieved(static function (Lesson $row) use ($lesson, &$loaded): void {
            if ($row->id === $lesson->id) {
                $loaded[] = array_keys($row->getAttributes());
            }
        });
        $this->get(LectureClipResource::getUrl('index'))
            ->assertOk()
            ->assertSee($late->title)
            ->assertSee('01:01:01')
            ->assertSee('01:10:00')
            ->assertSee('Fixture lesson title');
        $this->assertContains(['id', 'title'], $loaded);
        foreach ($loaded as $fields) {
            $this->assertEmpty(array_diff($fields, ['id', 'title']));
        }

        Livewire::test(ListLectureClips::class)
            ->assertTableColumnFormattedStateSet('start_seconds', '00:00', $early)
            ->assertTableColumnFormattedStateSet('end_seconds', '01:05', $early)
            ->assertTableColumnFormattedStateSet('start_seconds', '59:59', $boundary)
            ->assertTableColumnFormattedStateSet('end_seconds', '01:00:00', $boundary)
            ->assertTableColumnFormattedStateSet('start_seconds', '01:01:01', $late)
            ->assertTableColumnFormattedStateSet('end_seconds', '01:10:00', $late);
        Queue::assertNothingPushed();
    }
}
