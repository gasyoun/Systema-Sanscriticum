<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicTeacherCardPortraitNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_portrait_and_initial_do_not_repeat_the_teacher_card_name(): void
    {
        $fixtures = [
            ['name' => 'Синтетический Учитель', 'slug' => 'synthetic-portrait', 'photo' => 'invented/portrait.png'],
            ['name' => 'Тестовый Наставник', 'slug' => 'synthetic-initial', 'photo' => null],
        ];

        foreach ($fixtures as $fixture) {
            Teacher::factory()->create([
                'name' => $fixture['name'],
                'page_enabled' => true,
                'page_slug' => $fixture['slug'],
                'photo_path' => $fixture['photo'],
                'page_role' => 'Роль для теста',
                'page_excerpt' => 'Описание для теста',
            ]);
        }

        $response = $this->get('/prepodavately')->assertOk();
        $crawler = new Crawler($response->getContent());
        $schema = $crawler->filter('script[type="application/ld+json"]')->each(
            fn (Crawler $node) => json_decode($node->text(), true)
        );
        $list = collect($schema)->firstWhere('@type', 'ItemList');
        $this->assertNotNull($list);

        foreach ($fixtures as $fixture) {
            $href = route('teachers.show', $fixture['slug']);
            $card = $crawler->filter('a[href="'.$href.'"]');
            $this->assertCount(1, $card);
            $this->assertSame($fixture['name'], $card->filter('h2')->text());
            $this->assertStringContainsString('Роль для теста', $card->text());
            $this->assertStringContainsString('Описание для теста', $card->text());
            $this->assertStringContainsString('Страница преподавателя', $card->text());
            $item = collect($list['itemListElement'])->pluck('item')->firstWhere('url', $href);
            $this->assertSame($fixture['name'], $item['name']);
            $this->assertSame('Роль для теста', $item['jobTitle']);
            if ($fixture['photo']) {
                $this->assertSame(Storage::url($fixture['photo']), $card->filter('img')->attr('src'));
                $this->assertSame(url(Storage::url($fixture['photo'])), $item['image']);
            } else {
                $this->assertCount(0, $card->filter('img'));
                $this->assertArrayNotHasKey('image', $item);
            }

            // Name-from-content contribution: skip hidden subtrees, use image
            // alternatives instead of image contents, retain visible text.
            $name = preg_replace('/\s+/u', ' ', trim($this->nameFromContent($card->getNode(0))));
            $this->assertSame('Роль для теста '.$fixture['name'].' Описание для теста Страница преподавателя', $name);
            $this->assertSame('true', $card->filter('div')->first()->attr('aria-hidden'));
            if ($fixture['photo']) {
                $this->assertSame('', $card->filter('img')->attr('alt'));
            }
        }
    }

    private function nameFromContent(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            return $node->nodeValue;
        }
        if ($node instanceof \DOMElement) {
            if ($node->getAttribute('aria-hidden') === 'true') {
                return '';
            }
            if ($node->tagName === 'img') {
                return $node->getAttribute('alt');
            }
        }
        $parts = [];
        foreach ($node->childNodes as $child) {
            $parts[] = $this->nameFromContent($child);
        }

        return implode(' ', $parts);
    }
}
