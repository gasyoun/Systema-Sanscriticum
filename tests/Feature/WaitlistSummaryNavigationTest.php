<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class WaitlistSummaryNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_identical_course_names_in_the_summary_link_to_different_waitlist_cards(): void
    {
        config(['features.waitlist_voting' => true]);
        $teachers = ['writing-morning' => 'Елена Трефилова', 'writing-evening' => 'Ольга Литвиненко'];
        foreach ($teachers as $slug => $teacher) {
            CourseWaitlistItem::create([
                'slug' => $slug,
                'course_title' => 'Начальный санскрит',
                'teacher_name' => $teacher,
                'min_payers' => 8,
                'kind' => 'grammar',
            ]);
        }

        $page = $this->waitlistPage();
        $links = $this->summaryLinks($page);
        $this->assertSame(['#wl-writing-morning', '#wl-writing-evening'], $links->each(fn (Crawler $a) => $a->attr('href')));
        foreach (array_keys($teachers) as $index => $slug) {
            $this->assertStringContainsString($teachers[$slug], $links->eq($index)->text());
            $card = $page->filter('#wl-'.$slug);
            $this->assertCount(1, $card);
            $this->assertSame('-1', $card->attr('tabindex'));
            $this->assertSame('Начальный санскрит', $card->filter('h3')->text());
            $this->assertCount(0, $card->filter('h3 a'));
            $this->assertStringContainsString($teachers[$slug], $card->text());
            $this->assertCount(1, $card->filter('[data-waitlist-vote="'.$slug.'"]'));
        }
    }

    public function test_published_course_link_stays_intact_and_hidden_course_links_to_its_waitlist_card(): void
    {
        config(['features.waitlist_voting' => true]);
        $visible = Course::factory()->create(['slug' => 'published-course', 'title' => 'Опубликованный курс']);
        $hidden = Course::factory()->hidden()->create(['slug' => 'hidden-course', 'title' => 'Будущий курс']);
        foreach ([$visible, $hidden] as $course) {
            CourseWaitlistItem::create([
                'slug' => $course->slug,
                'course_title' => $course->title,
                'teacher_name' => 'Учебный преподаватель',
                'course_id' => $course->id,
                'min_payers' => 8,
                'kind' => 'grammar',
            ]);
        }

        $page = $this->waitlistPage();
        $links = $this->summaryLinks($page);
        $visibleUrl = route('shop.course.show', $visible->slug);
        $this->assertSame([$visibleUrl, '#wl-'.$hidden->slug], $links->each(fn (Crawler $a) => $a->attr('href')));
        $this->assertSame($visibleUrl, $page->filter('#wl-'.$visible->slug.' h3 a')->attr('href'));
        $hiddenCard = $page->filter('#wl-'.$hidden->slug);
        $this->assertCount(1, $hiddenCard);
        $this->assertSame('Будущий курс', $hiddenCard->filter('h3')->text());
        $this->assertCount(0, $hiddenCard->filter('h3 a'));
        $this->assertCount(1, $hiddenCard->filter('[data-waitlist-vote="'.$hidden->slug.'"]'));
        $this->get($visibleUrl)->assertOk();
    }

    private function waitlistPage(): Crawler
    {
        return new Crawler($this->get(route('shop.waitlist'))->assertOk()->getContent());
    }

    private function summaryLinks(Crawler $page): Crawler
    {
        return $page->filter('main header ol')->first()->filter('a');
    }
}
