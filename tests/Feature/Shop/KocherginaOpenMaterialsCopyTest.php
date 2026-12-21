<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class KocherginaOpenMaterialsCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_kochergina_courses_describe_the_public_materials_the_cta_opens(): void
    {
        foreach ([61, 64, 65] as $group) {
            $course = Course::factory()->live()->create([
                'slug' => 'grammatika-po-kocerginoi-gr'.$group,
                'title' => 'Грамматика по Кочергиной гр.'.$group,
            ]);

            $response = $this->get(route('shop.course.show', $course->slug))->assertOk();
            $step = (new Crawler($response->getContent()))->filter('#flagship-free-step');
            $this->assertCount(1, $step);
            $this->assertSame('Открытые видео о грамматике и деванагари', $step->filter('h2')->text());
            $this->assertStringNotContainsString('Первые уроки Кочергиной', $step->text());
            $cta = $step->selectLink('Открытые материалы');
            $this->assertCount(1, $cta);
            $this->assertSame(route('shop.materials'), $cta->attr('href'));
        }

        $this->get(route('shop.materials'))->assertOk();
    }
}
