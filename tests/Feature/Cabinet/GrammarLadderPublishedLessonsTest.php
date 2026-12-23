<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class GrammarLadderPublishedLessonsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_draft_only_counts_toward_the_station_after_publication(): void
    {
        Http::preventStrayRequests();
        config([
            'features.cabinet_hybrid' => true,
            'grammar_ladder.stations' => [
                ['key' => 'letters', 'title' => 'Письмо', 'pattern' => 'Ladder-publication-fixture'],
            ],
        ]);
        $student = User::factory()->create();
        $group = Group::create(['name' => 'Учебная группа']);
        $student->groups()->attach($group);
        $course = Course::factory()->create(['title' => 'Ladder-publication-fixture', 'is_active' => true]);
        $course->groups()->attach($group);
        $lesson = fn (string $title, bool $published): Lesson => Lesson::factory()->create([
            'course_id' => $course->id, 'group_id' => $group->id, 'title' => $title,
            'is_free' => true, 'is_published' => $published,
        ]);
        $first = $lesson('Первый открытый урок', true);
        $second = $lesson('Второй открытый урок', true);
        $draft = $lesson('Будущий учебный урок', false);
        $student->completedLessons()->attach([$first->id, $second->id]);
        $this->actingAs($student);
        $this->get(route('student.course', $course->slug))->assertOk()
            ->assertSeeText($first->title)->assertSeeText($second->title)->assertDontSeeText($draft->title);

        $readStation = function (): Crawler {
            $page = $this->get(route('student.progress'))->assertOk();

            return (new Crawler($page->getContent()))->filter('[data-station="letters"]');
        };
        $station = $readStation();
        $this->assertSame('completed', $station->attr('data-station-status'));
        $this->assertStringContainsString('2 из 2 (100%)', $station->text());

        $draft->forceFill(['is_published' => true])->saveQuietly();
        $this->get(route('student.course', $course->slug))->assertOk()->assertSeeText($draft->title);
        $station = $readStation();
        $this->assertSame('current', $station->attr('data-station-status'));
        $this->assertStringContainsString('2 из 3 (67%)', $station->text());
    }
}
