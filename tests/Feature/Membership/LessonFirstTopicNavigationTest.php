<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class LessonFirstTopicNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_lesson_links_target_a_unique_focusable_heading_for_the_exact_topic(): void
    {
        Http::preventStrayRequests();
        View::share('errors', new ViewErrorBag);
        $this->actingAs(User::factory()->create());

        $key = 'saṃhitā & «падеж»';
        $title = 'Падеж после <условной формы> & примеры';
        $topic = ['key' => $key, 'title' => $title];
        $topicAgain = ['key' => $key, 'title' => 'Повтор темы в уроке'];
        $first = ['lesson' => 'I', 'title' => 'Первый урок', 'topics' => [$topic]];
        $second = ['lesson' => 'II', 'title' => 'Второй урок', 'topics' => [$topic, $topicAgain]];
        $lessonRefs = [['lesson' => 'I', 'title' => $first['title']], ['lesson' => 'II', 'title' => $second['title']]];
        $entry = $topic + ['lessons' => $lessonRefs];
        $reverse = new Crawler(view('dvaram.lesson-first-topics', [
            'q' => '', 'topics' => [$entry], 'totalLessons' => count($lessonRefs),
        ])->render());
        $source = $this->lessonView([$first], $key, $entry);
        $both = $this->lessonView([$first, $second], $key, $entry);

        $url = route('student.lesson-first', ['lesson' => 'II']);
        $fromReverse = $reverse->filter('a[href^="'.$url.'#"]');
        $fromSibling = $source->filter('a[href^="'.$url.'#"]');
        $this->assertCount(1, $fromReverse);
        $this->assertCount(1, $fromSibling);
        $this->assertSame($fromReverse->attr('href'), $fromSibling->attr('href'));

        $id = (string) parse_url($fromReverse->attr('href'), PHP_URL_FRAGMENT);
        $this->assertMatchesRegularExpression('/\Alesson-topic-[0-9a-f]+-[0-9a-f]+\z/', $id);
        $heading = $both->filter('h3[id="'.$id.'"]');
        $this->assertCount(1, $heading);
        $this->assertSame($title, $heading->text());
        $this->assertSame('-1', $heading->attr('tabindex'));
        $this->assertCount(2, $both->filter('h3[id^="lesson-topic-"]'));
        $this->assertSame($id, $this->lessonView([$second], $key, $entry)->filter('h3[id^="lesson-topic-"]')->attr('id'));
    }

    private function lessonView(array $lessons, string $key, array $entry): Crawler
    {
        return new Crawler(view('dvaram.lesson-first', [
            'canView' => true,
            'lessons' => $lessons,
            'allLessons' => $entry['lessons'],
            'topicSiblings' => [$key => $entry],
            'q' => '',
            'selectedLesson' => count($lessons) === 1 ? $lessons[0]['lesson'] : '',
            'guidedLessons' => 0,
        ])->render());
    }
}
