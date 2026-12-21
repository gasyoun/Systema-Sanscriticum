<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicScheduleNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_filtered_schedule_explains_the_filter_and_can_return_to_upcoming_courses(): void
    {
        config(['features.schedule_full_post' => true]);

        $emptyCategory = Category::factory()->create(['slug' => 'schedule-test-empty']);
        $course = Course::factory()->create([
            'title' => 'Синтетический курс с предстоящим занятием',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        Schedule::create([
            'title' => 'Синтетическое занятие',
            'start' => now()->addWeek(),
            'course_id' => $course->id,
            'group_id' => $group->id,
        ]);

        $filtered = $this->get('/raspisanie?direction='.$emptyCategory->slug)
            ->assertOk()
            ->assertSeeText('Сейчас нет курсов с предстоящими занятиями по выбранным фильтрам.')
            ->assertDontSeeText($course->title);
        $page = new Crawler($filtered->getContent());
        $reset = $page->filter('.sch-filter a')->attr('href');
        $this->assertSame('/raspisanie', $reset);

        $this->get($reset)
            ->assertOk()
            ->assertSeeText($course->title)
            ->assertDontSeeText('по выбранным фильтрам');
    }

    public function test_an_unfiltered_empty_schedule_keeps_the_general_message(): void
    {
        config(['features.schedule_full_post' => true]);

        $this->get('/raspisanie')
            ->assertOk()
            ->assertSeeText('Сейчас нет курсов с предстоящими занятиями.')
            ->assertDontSeeText('по выбранным фильтрам');
    }
}
