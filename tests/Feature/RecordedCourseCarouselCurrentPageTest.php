<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use Illuminate\Support\Facades\Blade;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class RecordedCourseCarouselCurrentPageTest extends TestCase
{
    public function test_recorded_carousel_exposes_one_current_page_before_javascript(): void
    {
        $courses = collect(range(1, 12))->map(fn (int $number) => (new Course)
            ->forceFill(['title' => 'Учебный курс '.$number, 'slug' => 'fixture-'.$number])
            ->setRelation('categories', collect())
            ->setRelation('tariffs', collect()));
        foreach (['dark', 'light'] as $variant) {
            $page = new Crawler(Blade::render('<x-courses-recorded-mini :courses="$courses" :variant="$variant" />',
                ['courses' => $courses, 'variant' => $variant], deleteCachedView: true));
            $dots = $page->filterXPath('//button[starts-with(@aria-label,"Страница ")]');
            $this->assertCount(2, $dots);
            $this->assertSame('true', $dots->eq(0)->attr('aria-current'));
            $this->assertSame('false', $dots->eq(1)->attr('aria-current'));
            foreach ([0, 1] as $i) {
                $this->assertSame("slide === {$i} ? 'true' : 'false'", $dots->eq($i)->attr('x-bind:aria-current'));
            }
            $this->assertCount(12, $page->filterXPath('//a[contains(@href,"/k/fixture-")]'));
        }
    }
}
