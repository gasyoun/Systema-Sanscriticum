<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class GrammarLadderProgressPercentTest extends TestCase
{
    use RefreshDatabase;

    public function test_incomplete_station_does_not_show_full_progress(): void
    {
        config([
            'features.cabinet_hybrid' => true,
            'grammar_ladder.stations' => [
                ['key' => 'letters', 'title' => 'Письмо', 'pattern' => 'Ladder-percent-fixture'],
                ['key' => 'grammar', 'title' => 'Грамматика', 'pattern' => 'Ladder-next-fixture'],
            ],
        ]);

        $user = User::factory()->create();
        $group = Group::create(['name' => 'Ladder-percent-fixture']);
        $user->groups()->attach($group);
        $course = Course::factory()->create(['title' => 'Ladder-percent-fixture', 'is_active' => true]);
        $course->groups()->attach($group);
        $nextCourse = Course::factory()->create(['title' => 'Ladder-next-fixture', 'is_active' => true]);
        $nextCourse->groups()->attach($group);
        $lessons = Lesson::factory()->count(200)->create([
            'course_id' => $course->id, 'group_id' => $group->id, 'is_free' => true,
        ]);
        $user->completedLessons()->attach($lessons->take(199)->pluck('id')->all());

        $response = $this->actingAs($user)->get(route('student.progress'))->assertOk()
            ->assertDontSee('data-offer-kind="ladder"', false);
        $station = (new Crawler($response->getContent()))->filter('[data-station="letters"]');
        $this->assertSame('current', $station->attr('data-station-status'));
        $this->assertStringContainsString('199 из 200 (99%)', $station->text());
        $this->assertCount(1, $station->filter('[style="width: 99%"]'));

        $user->completedLessons()->attach($lessons->last()->id);
        $response = $this->get(route('student.progress'))->assertOk()
            ->assertSee('data-offer-kind="ladder"', false);
        $station = (new Crawler($response->getContent()))->filter('[data-station="letters"]');
        $this->assertSame('completed', $station->attr('data-station-status'));
        $this->assertStringContainsString('200 из 200 (100%)', $station->text());
        $this->assertCount(1, $station->filter('[style="width: 100%"]'));
    }
}
