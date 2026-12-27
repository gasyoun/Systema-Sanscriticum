<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicScheduleKocherginaNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_return_link_is_identifiable_for_an_empty_list(): void
    {
        config(['features.schedule_full_post' => true]);

        $html = $this->get('/raspisanie/kochergina')
            ->assertOk()
            ->assertSeeText('Сейчас нет идущих групп с предстоящими занятиями.')
            ->getContent();

        $this->assertRecognisableReturnLink($html);
    }

    public function test_schedule_return_link_is_identifiable_when_only_a_finished_group_exists(): void
    {
        config(['features.schedule_full_post' => true]);

        $course = Course::factory()->create([
            'title' => 'Грамматика по Кочергиной 987',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $group = Group::factory()->create(['name' => 'Синтетическая завершённая группа']);
        $course->groups()->attach($group->id);
        Schedule::create([
            'title' => 'Синтетическое завершённое занятие',
            'course_id' => $course->id,
            'group_id' => $group->id,
            'start' => now()->subDays(30),
        ]);

        $html = $this->get('/raspisanie/kochergina')
            ->assertOk()
            ->assertSeeText('Сейчас нет идущих групп с предстоящими занятиями.')
            ->assertDontSeeText($group->name)
            ->getContent();

        $this->assertRecognisableReturnLink($html);
    }

    public function test_schedule_inflects_remaining_textbook_lessons(): void
    {
        config(['features.schedule_full_post' => true]);
        $expectations = [
            39 => '1 урок',
            37 => '3 урока',
            29 => '11 уроков',
            19 => '21 урок',
            40 => '0 уроков',
            0 => null,
        ];

        foreach (array_keys($expectations) as $cursor) {
            $course = Course::factory()->create([
                'title' => 'Грамматика по Кочергиной '.(980 + $cursor),
                'is_active' => true,
                'is_visible' => true,
            ]);
            $group = Group::factory()->create(['name' => 'Синтетическая группа '.$cursor]);
            $course->groups()->attach($group->id);
            Lesson::create([
                'title' => 'Синтетическое занятие',
                'course_id' => $course->id,
                'lesson_date' => now()->subDay(),
                'textbook_lesson' => $cursor ?: null,
            ]);
        }

        $html = $this->get('/raspisanie/kochergina')->assertOk()->getContent();
        $page = new Crawler($html);
        foreach ($expectations as $cursor => $expected) {
            $canvas = $page->filter('[data-kg-group="Синтетическая группа '.$cursor.'"] .kg-canvas');
            $this->assertCount(1, $canvas);
            $this->assertSame($cursor > 0 ? 'Урок '.$cursor.' из 40' : 'Урок —', $canvas->filter('strong')->text());
            if ($expected === null) {
                $this->assertStringNotContainsString('до конца учебника', $canvas->text());
            } else {
                $this->assertStringContainsString('· '.$expected.' до конца учебника', $canvas->text());
            }
        }
    }

    private function assertRecognisableReturnLink(string $html): void
    {
        $link = (new Crawler($html))->selectLink('на странице «Расписание»');
        $this->assertCount(1, $link);
        $this->assertSame('/raspisanie', $link->attr('href'));
        $this->assertContains('underline', explode(' ', (string) $link->attr('class')));
    }
}
