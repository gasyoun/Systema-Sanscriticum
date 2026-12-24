<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\ExternalLearningProgress;
use App\Models\User;
use App\Models\VisualDcsRelease;
use App\Models\VisualDcsUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class VisualDcsNumericSearchPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_numeric_search_is_preserved_when_following_pagination_links(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        config([
            'features.visualdcs_passage' => true,
            'visualdcs.page_size' => 1,
            'visualdcs.preview_limit' => 5,
        ]);
        $release = VisualDcsRelease::query()->create([
            'release_id' => 'fixture-numeric-pagination',
            'contract_version' => 'v1',
            'manifest_hash' => str_repeat('a', 64),
            'status' => VisualDcsRelease::STATUS_PROMOTED,
            'storage_path' => 'fixture-numeric-pagination',
            'promoted_at' => now(),
        ]);
        foreach ([10, 21, 30, 42] as $position => $number) {
            $title = 'Синтетический отрывок '.$number;
            VisualDcsUnit::query()->create([
                'visualdcs_release_id' => $release->id,
                'surface' => 'passage',
                'unit_id' => 'fixture-passage-'.$number,
                'tier' => 'full',
                'title' => $title,
                'title_lower' => mb_strtolower($title, 'UTF-8'),
                'sort_order' => $position + 1,
                'summary' => [],
                'detail' => [],
            ]);
        }
        $this->actingAs(User::factory()->create());
        $url = route('student.visualdcs.index', 'passage');

        $first = $this->readPage($url.'?q=0');
        $this->assertSame(['0', 'Синтетический отрывок 10'], $this->visibleResult($first));
        $next = $this->follow($first, 'дальше →');

        $second = $this->readPage($url.'?q=0&page=2');
        $this->assertSame(['0', 'Синтетический отрывок 30'], $this->visibleResult($second));
        $previous = $this->follow($second, '← назад');

        $overflow = $this->readPage($url.'?q=0&page=99');
        $this->assertStringContainsString('На этой странице нет записей.', $overflow->filter('main')->text());
        $restart = $this->follow($overflow, 'К первой странице');

        $this->assertSame(['', 'Синтетический отрывок 21'], $this->visibleResult($this->follow($this->readPage($url), 'дальше →')));
        $word = 'отрывок';
        $this->assertSame([$word, 'Синтетический отрывок 21'], $this->visibleResult($this->follow($this->readPage($url.'?'.http_build_query(['q' => $word])), 'дальше →')));
        $this->assertSame(0, ExternalLearningProgress::query()->count());

        $this->assertSame([
            'next' => ['0', 'Синтетический отрывок 30'],
            'previous' => ['0', 'Синтетический отрывок 10'],
            'restart' => ['0', 'Синтетический отрывок 10'],
        ], [
            'next' => $this->visibleResult($next),
            'previous' => $this->visibleResult($previous),
            'restart' => $this->visibleResult($restart),
        ]);
    }

    private function readPage(string $url): Crawler
    {
        return new Crawler($this->get($url)->assertOk()->getContent());
    }

    private function follow(Crawler $page, string $label): Crawler
    {
        $link = $page->selectLink($label);
        $this->assertCount(1, $link);

        return $this->readPage($link->link()->getUri());
    }

    /** @return array{?string, string} */
    private function visibleResult(Crawler $page): array
    {
        $card = $page->filter('main a[href*="/dvaram/visualdcs/passage/"] .font-bold');
        $this->assertCount(1, $card);

        return [$page->filter('main input[name="q"]')->attr('value'), $card->text()];
    }
}
