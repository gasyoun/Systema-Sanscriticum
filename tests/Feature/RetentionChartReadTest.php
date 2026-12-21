<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Widgets\RetentionChart;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class RetentionChartReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_chart_does_not_count_notes_as_completions_or_move_empty_points(): void
    {
        Http::preventStrayRequests();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $course = Course::factory()->create();
        [$first, $second] = Lesson::factory()->count(2)->create(['course_id' => $course->id])->all();
        [$reader, $finisher] = User::factory()->count(2)->create()->all();

        foreach ([
            [$first->id, $reader->id, false],
            [$second->id, $reader->id, false],
            [$second->id, $finisher->id, true],
            [$second->id, $finisher->id, true],
        ] as [$lessonId, $userId, $completed]) {
            DB::table('lesson_user')->insert([
                'lesson_id' => $lessonId,
                'user_id' => $userId,
                'is_completed' => $completed,
                'notes' => $completed ? null : 'Синтетический черновик',
            ]);
        }

        $this->get('/admin')->assertOk();
        $chart = Livewire::withoutLazyLoading()->test(RetentionChart::class)->assertSuccessful();
        $encoded = (new Crawler($chart->html()))->filter('[x-data*="cachedData"]')->attr('x-data');
        $this->assertIsString($encoded);
        $this->assertSame(1, preg_match("/cachedData:\s*JSON\.parse\('([^']*)'\)/", $encoded, $match));
        $data = json_decode(json_decode('"'.$match[1].'"', true, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['Урок 1', 'Урок 2'], $data['labels']);
        $this->assertSame([0, 1], array_map('intval', $data['datasets'][0]['data']));
    }
}
