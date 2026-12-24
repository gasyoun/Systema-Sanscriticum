<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;
use Symfony\Component\DomCrawler\Crawler;

class GrammarLabHistoryTest extends GrammarLabTestCase
{
    public function test_retired_topic_stays_visible_without_a_link_in_bookmarks_and_history(): void
    {
        $this->enableLab();
        $user = $this->student();
        GrammarLabEntitlement::query()->create([
            'user_id' => $user->id,
            'grant_kind' => 'pilot',
            'starts_at' => now()->subHour(),
        ]);
        $this->actingAs($user);

        $topics = [];
        foreach (['history-active' => 'Действующая тема', 'history-retired' => 'Архивная тема'] as $slug => $title) {
            $topics[$slug] = GrammarTopic::query()->create([
                'topic_id' => 'subject:grammar-lab:'.$slug,
                'slug' => $slug,
                'status' => 'published',
                'title_ru' => $title,
                'summary_ru' => 'Синтетическое содержание',
                'payload' => [],
                'content_hash' => hash('sha256', $slug),
            ]);

            $url = route('student.grammar-lab.show', $slug);
            $this->get($url)->assertOk();
            $this->from($url)
                ->post(route('student.grammar-lab.bookmark', $slug))
                ->assertRedirect($url);
        }

        $active = $topics['history-active'];
        $retired = $topics['history-retired'];
        $retired->update(['status' => 'retired', 'retired_at' => now()]);

        $response = $this->get(route('student.grammar-lab.history'))->assertOk();
        $crawler = new Crawler($response->getContent());

        foreach ([
            '//h2[normalize-space(.)="Закладки"]/following-sibling::ul[1]',
            '//h2[normalize-space(.)="Недавние темы"]/following-sibling::ol[1]',
        ] as $selector) {
            $list = $crawler->filterXPath($selector);
            $this->assertCount(1, $list);
            $this->assertCount(2, $list->filter('li'));

            $links = $list->filter('a');
            $this->assertCount(1, $links);
            $this->assertSame($active->title_ru, $links->text());
            $this->assertSame(route('student.grammar-lab.show', $active->slug), $links->attr('href'));

            foreach (['text-[#A94D1F]', 'hover:text-[#8B3E19]', 'focus-visible:ring-2', 'focus-visible:ring-[#A94D1F]'] as $class) {
                $this->assertContains($class, explode(' ', $links->attr('class')));
            }

            $retiredRows = $list->filter('li')->reduce(
                fn (Crawler $row): bool => str_contains($row->text(), $retired->title_ru)
            );
            $this->assertCount(1, $retiredRows);
            $this->assertCount(0, $retiredRows->filter('a'));
            $this->assertStringContainsString('Снято с публикации', $retiredRows->text());
        }

        $record = ['user_id' => $user->id, 'topic_id' => $retired->topic_id];
        $this->assertDatabaseHas('grammar_bookmarks', $record);
        $this->assertDatabaseHas('grammar_topic_views', $record);
        $this->get(route('student.grammar-lab.show', $retired->slug))->assertNotFound();
    }
}
