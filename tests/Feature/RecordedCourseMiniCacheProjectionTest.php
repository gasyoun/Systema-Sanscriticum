<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\LandingPage;
use App\Models\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class RecordedCourseMiniCacheProjectionTest extends TestCase
{
    use RefreshDatabase;

    private function snapshot($courses): array
    {
        return $courses->map(function (Course $course): array {
            $category = $course->categories->first();

            return [
                $course->id,
                $course->title,
                $course->slug,
                $course->tariffs->where('is_active', true)->min('price'),
                $category?->name,
                $category->color ?? '#E85C24',
            ];
        })->all();
    }

    public function test_recorded_mini_cache_keeps_only_card_fields_and_preserves_guest_links(): void
    {
        Http::preventStrayRequests();
        foreach (range(1, 26) as $number) {
            $course = Course::factory()->create([
                'slug' => 'mini-cache-'.$number,
                'title' => 'Синтетический архив '.$number,
                'is_active' => $number % 2 === 0,
            ]);
            if ($number % 3 !== 0) {
                $category = Category::factory()->create(['color' => '#A94D1F']);
                $course->categories()->attach($category->id);
            }
            if ($number % 4 !== 0) {
                Tariff::factory()->create([
                    'course_id' => $course->id,
                    'price' => $number === 26 ? '1500.00' : ($number % 2 === 0 ? '0.00' : '1234.56'),
                    'is_active' => true,
                ]);
                Tariff::factory()->block(1)->create([
                    'course_id' => $course->id, 'price' => '2288.10', 'is_active' => true,
                ]);
                Tariff::factory()->block(2)->create([
                    'course_id' => $course->id, 'price' => '1.00', 'is_active' => false,
                ]);
            }
        }
        Course::factory()->hidden()->create(['slug' => 'mini-cache-hidden']);
        Course::factory()->live()->create(['slug' => 'mini-cache-live']);

        $reference = Course::query()
            ->where('is_visible', true)
            ->where('format', 'recorded')
            ->with([
                'tariffs' => fn ($q) => $q->where('is_active', true)->orderBy('price'),
                'categories:id,name,slug,color',
            ])
            ->latest('id')
            ->limit(24)
            ->get();
        $expected = $this->snapshot($reference);

        $page = LandingPage::create([
            'title' => 'Синтетические курсы в записи',
            'slug' => 'mini-cache-promo',
            'is_active' => true,
            'is_listed' => false,
            'content' => [['type' => 'recorded_courses_block', 'data' => ['title' => 'Синтетический архив']]],
        ]);
        Cache::forget('recorded_courses_mini_v2'); // Test cache only.

        $response = $this->get(route('promo.show', $page->slug))->assertOk();
        $html = new Crawler($response->getContent());
        foreach ([25 => '1 234,56 ₽', 26 => '1 500 ₽'] as $number => $expectedPrice) {
            $card = $html->filterXPath('//a[contains(@href,"/k/mini-cache-'.$number.'")]');
            $this->assertCount(1, $card);
            $this->assertStringContainsString($expectedPrice, $card->text());
        }

        $cached = Cache::get('recorded_courses_mini_v2');
        $this->assertCount(24, $cached);
        $this->assertSame($expected, $this->snapshot($cached));
        foreach ($cached as $course) {
            $this->assertEqualsCanonicalizing(['id', 'title', 'slug'], array_keys($course->getAttributes()));
            foreach ($course->tariffs as $tariff) {
                $this->assertEqualsCanonicalizing(['id', 'course_id', 'price', 'is_active'], array_keys($tariff->getAttributes()));
            }
        }

        $links = (new Crawler($response->getContent()))
            ->filterXPath('//a[contains(@href,"/k/mini-cache-")]')
            ->each(fn (Crawler $anchor): string => $anchor->attr('href'));
        $this->assertSame($reference->map(fn (Course $course) => route('shop.course.show', $course->slug))->all(), $links);

        $warm = $this->get(route('promo.show', $page->slug))->assertOk();
        $warmLinks = (new Crawler($warm->getContent()))
            ->filterXPath('//a[contains(@href,"/k/mini-cache-")]')
            ->each(fn (Crawler $anchor): string => $anchor->attr('href'));
        $this->assertSame($links, $warmLinks);
    }

    public function test_unrelated_promo_builder_does_not_load_recorded_mini_collection(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create([
            'slug' => 'mini-cache-conditional-course',
            'title' => 'Синтетический архив для проверки',
            'is_visible' => true,
            'format' => 'recorded',
        ]);
        $other = ['type' => 'format_block', 'data' => [
            'title' => 'Синтетический формат',
            'items' => [['label' => 'Проверка', 'value' => 'Фикстура']],
        ]];

        foreach ([
            'mini-cache-conditional-absent' => [$other],
            'mini-cache-conditional-malformed' => [
                $other, null, ['type' => 'recorded_courses_block'],
                ['type' => 'recorded_courses_block', 'data' => 'invalid'],
            ],
        ] as $slug => $content) {
            $page = LandingPage::create([
                'title' => 'Синтетический лендинг',
                'slug' => $slug,
                'is_active' => true,
                'is_listed' => false,
                'content' => $content,
            ]);
            Cache::forget('recorded_courses_mini_v2'); // isolated test cache
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get(route('promo.show', $page->slug))
                    ->assertOk()->assertSee('Синтетический формат')->assertSee('Фикстура');
                $queries = collect(DB::getQueryLog())->filter(fn ($entry) => in_array('recorded', $entry['bindings'], true)
                    && preg_match('/\\bfrom\\s+courses\\b/i', str_replace(['"', chr(96)], '', $entry['query'])) === 1);
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertCount(0, $queries);
            $this->assertFalse(Cache::has('recorded_courses_mini_v2'));
            $this->assertCount(0, (new Crawler($response->getContent()))
                ->filterXPath('//a[contains(@href,"/k/mini-cache-conditional-course")]'));
        }

        $valid = LandingPage::create([
            'title' => 'Синтетический лендинг с архивом',
            'slug' => 'mini-cache-conditional-valid',
            'is_active' => true,
            'is_listed' => false,
            'content' => [
                $other,
                ['type' => 'recorded_courses_block', 'data' => ['title' => 'Первый архив']],
                ['type' => 'recorded_courses_block', 'data' => ['title' => 'Второй архив']],
            ],
        ]);
        Cache::forget('recorded_courses_mini_v2');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('promo.show', $valid->slug))
                ->assertOk()->assertSee('Первый архив')->assertSee('Второй архив');
            $queries = collect(DB::getQueryLog())->filter(fn ($entry) => in_array('recorded', $entry['bindings'], true)
                && preg_match('/\\bfrom\\s+courses\\b/i', str_replace(['"', chr(96)], '', $entry['query'])) === 1);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $queries);
        $this->assertTrue(Cache::has('recorded_courses_mini_v2'));
        $links = (new Crawler($response->getContent()))
            ->filterXPath('//a[contains(@href,"/k/mini-cache-conditional-course")]')
            ->each(fn (Crawler $anchor): string => $anchor->attr('href'));
        $this->assertSame(array_fill(0, 2, route('shop.course.show', $course->slug)), $links);

        // Explicit view-data override remains authoritative even on a valid block.
        Cache::forget('recorded_courses_mini_v2');
        $supplied = collect();
        $view = View::make('promo.show', ['page' => $valid, 'recordedCoursesMini' => $supplied]);
        View::callComposer($view);
        $this->assertSame($supplied, $view->getData()['recordedCoursesMini']);
        $this->assertFalse(Cache::has('recorded_courses_mini_v2'));
    }
}
