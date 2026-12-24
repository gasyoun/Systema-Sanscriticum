<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class ContinueLearningCardContrastTest extends TestCase
{
    public function test_next_step_cta_uses_readable_colors_without_changing_action(): void
    {
        foreach (['GET', 'POST', 'TAB'] as $method) {
            $action = [
                'kind' => 'lesson',
                'title' => 'Синтетический следующий шаг',
                'body' => 'Подсказка',
                'progress' => 40,
                'cta' => ['method' => $method, 'label' => 'Продолжить', 'url' => '/synthetic-only'],
            ];
            $html = view('student.partials.continue-learning-card', [
                'continueLearningAction' => $action,
            ])->render();
            $crawler = new Crawler($html);

            $node = $crawler->filter('[data-track-event="cabinet.continue.click"]');
            $this->assertCount(1, $node);
            $classes = preg_split('/\s+/', trim((string) $node->attr('class')));
            $this->assertContains('bg-[#A94D1F]', $classes);
            $this->assertContains('hover:bg-[#8B3E19]', $classes);
            $this->assertContains('text-white', $classes);
            $this->assertNotContains('bg-brand', $classes);
            $this->assertNotContains('hover:bg-brand-hover', $classes);
            $this->assertSame('Продолжить', $node->text());
            $this->assertSame('lesson', $node->attr('data-track-kind'));
            $this->assertSame('continue-card', $node->attr('data-track-surface'));
            $this->assertStringContainsString('40%', $crawler->filter('section')->text());

            if ($method === 'GET') {
                $this->assertSame('a', $node->nodeName());
                $this->assertSame('/synthetic-only', $node->attr('href'));
                $this->assertCount(0, $crawler->filter('form'));
            } elseif ($method === 'POST') {
                $this->assertSame('button', $node->nodeName());
                $this->assertSame('submit', $node->attr('type'));
                $this->assertSame('POST', $crawler->filter('form')->attr('method'));
                $this->assertSame('/synthetic-only', $crawler->filter('form')->attr('action'));
            } else {
                $this->assertSame('button', $node->nodeName());
                $this->assertSame('button', $node->attr('type'));
                $this->assertStringContainsString("@click=\"activeTab = 'debts'\"", $html);
                $this->assertCount(0, $crawler->filter('form'));
            }
        }

        $this->assertGreaterThanOrEqual(4.5, $this->whiteContrast('A94D1F'));
        $this->assertGreaterThanOrEqual(4.5, $this->whiteContrast('8B3E19'));
    }

    public function test_card_without_cta_does_not_render_an_action(): void
    {
        $crawler = new Crawler(view('student.partials.continue-learning-card', [
            'continueLearningAction' => ['kind' => 'lesson', 'title' => 'Синтетический следующий шаг'],
        ])->render());

        $this->assertCount(1, $crawler->filter('section'));
        $this->assertCount(0, $crawler->filter('[data-track-event]'));
        $this->assertCount(0, $crawler->filter('form'));
    }

    private function whiteContrast(string $hex): float
    {
        $linear = static function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };
        $luminance = 0.2126 * $linear(substr($hex, 0, 2))
            + 0.7152 * $linear(substr($hex, 2, 2))
            + 0.0722 * $linear(substr($hex, 4, 2));

        return 1.05 / ($luminance + 0.05);
    }
}
