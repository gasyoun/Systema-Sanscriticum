<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\ActivityEvent;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class GrammarLadderLinkNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_station_links_distinguish_the_target_courses_without_changing_destinations(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $group = Group::factory()->create();
        $user->groups()->attach($group);

        $stations = $expected = [];
        foreach ([
            ['letters', 'Синтетическое письмо', true],
            ['practice', 'Синтетическая практика', true],
            ['grammar', 'Синтетическая грамматика', false],
            ['texts', 'Синтетическое чтение', false],
        ] as [$key, $title, $owned]) {
            $course = Course::factory()->create(['title' => $title, 'slug' => 'ladder-links-'.$key, 'is_active' => true]);
            if ($owned) {
                $course->groups()->attach($group);
            }
            $stations[] = ['key' => $key, 'title' => $title, 'pattern' => $title];
            $expected[$key] = [
                'text' => $owned ? 'Открыть' : 'На витрине',
                'course' => $title,
                'url' => route($owned ? 'student.course' : 'shop.course.show', $course->slug),
            ];
        }
        $stations[] = ['key' => 'unmatched', 'title' => 'Без курса', 'pattern' => 'Несуществующий учебный план'];
        config(['features.cabinet_hybrid' => true, 'grammar_ladder.stations' => $stations]);

        // Keep this synthetic GET read-only at the existing activity insert boundary.
        $database = DB::getFacadeRoot();
        $events = Mockery::mock(Builder::class);
        $events->shouldReceive('insert')->once()
            ->withArgs(fn (array $row): bool => $row['event_type'] === ActivityEvent::PATH_STATION_VIEW)
            ->andReturn(true);
        $spy = Mockery::mock($database);
        $spy->shouldReceive('table')->once()->with('activity_events')->andReturn($events);
        DB::swap($spy);
        try {
            $response = $this->actingAs($user)->get(route('student.progress'))->assertOk();
        } finally {
            DB::swap($database);
        }
        $this->assertDatabaseCount('activity_events', 0);

        $ladder = (new Crawler($response->getContent()))->filter('[data-grammar-ladder]');
        $this->assertCount(1, $ladder);
        $this->assertCount(4, $ladder->filter('a'));
        $this->assertCount(0, $ladder->filter('[data-station="unmatched"] a'));
        foreach ($expected as $key => $item) {
            $link = $ladder->filter('[data-station="'.$key.'"] a');
            $this->assertCount(1, $link);
            $this->assertSame($item['text'], $link->text());
            $this->assertSame($item['url'], $link->attr('href'));
            $this->assertSame($item['text'].': '.$item['course'], $link->attr('aria-label'));
        }
    }
}
