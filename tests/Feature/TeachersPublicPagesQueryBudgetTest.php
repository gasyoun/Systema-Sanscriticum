<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseDesignAsset;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Support\AdminQueryBudget;
use Tests\TestCase;

/**
 * H9303 — guest read budget of the public teacher page /prepodavately/{slug}
 * at 2 and 8 courses (PR 5360 control).
 *
 * Deliberately NOT part of the 60 admin rows (AdminQueryBudgetTest). Pinned per
 * size: total SQL, exactly ONE query to course_design_assets with the 4:3
 * filter among its bindings, and per course card exactly one <img> inside the
 * course link with the expected href and src. This is a query / model-volume
 * measurement — not a speed benchmark and not HTTP traffic.
 *
 * Re-pin after an INTENTIONAL query change:
 *   H9303_LIMITS_WRITE=1 vendor/bin/phpunit --filter TeachersPublicPagesQueryBudgetTest
 */
class TeachersPublicPagesQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    public const SIZES = [2, 8];

    public const LIMITS_FILE = __DIR__.'/../fixtures/query_budget/h9303_guest_limits.json';

    #[Test]
    public function guest_teacher_page_stays_within_the_banner_budget_at_2_and_8_courses(): void
    {
        Storage::fake('public');
        $teacher = Teacher::factory()->create(['page_enabled' => true, 'page_slug' => 'h9303-guest-budget']);
        $route = route('teachers.show', $teacher->page_slug);

        $courses = [];
        $expectedSrc = [];
        $rows = [];
        foreach (range(1, max(self::SIZES)) as $i) {
            $courses[$i] = Course::factory()->create([
                'teacher_id' => $teacher->id,
                'title' => 'Синтетический курс '.$i,
                'format' => 'recorded',
                'image_path' => "covers/fixture-{$i}.jpg",
                'is_active' => true, 'is_visible' => true,
            ]);
            CourseDesignAsset::create([
                'course_id' => $courses[$i]->id, 'format' => '16:9', 'disk' => 'public',
                'path' => "course-design/wide-{$i}.jpg",
            ]);
            if ($i % 2 === 0) {
                CourseDesignAsset::create([
                    'course_id' => $courses[$i]->id, 'format' => '4:3', 'disk' => 'public',
                    'path' => "course-design/badge-{$i}.jpg",
                ]);
                $expectedSrc[$i] = Storage::disk('public')->url("course-design/badge-{$i}.jpg");
            } else {
                $expectedSrc[$i] = Storage::url("covers/fixture-{$i}.jpg");
            }

            if (! in_array($i, self::SIZES, true)) {
                continue;
            }

            $this->assertGuest();
            $html = '';
            $log = [];
            $measured = AdminQueryBudget::measure(function () use ($route, &$html) {
                $response = $this->get($route)->assertOk();
                $html = (string) $response->getContent();

                return $response;
            }, $log);

            $bannerQueries = array_values(array_filter(
                $log,
                static fn (array $query): bool => str_contains((string) $query['query'], 'course_design_assets'),
            ));
            $this->assertCount(1, $bannerQueries, "Banner queries at {$i} courses");
            $this->assertContains('4:3', $bannerQueries[0]['bindings']);

            $list = (new Crawler($html))->filter('#teacher-courses');
            $this->assertStringNotContainsString('course-design/wide-', $list->html());
            foreach ($courses as $n => $course) {
                if ($n > $i) {
                    continue;
                }
                $image = $list->filter('a[href="'.route('shop.course.show', $course->slug).'"] img');
                $this->assertCount(1, $image, "One <img> inside the course link — course {$n}");
                $this->assertSame($expectedSrc[$n], $image->attr('src'));
            }

            $rows[$i] = ['courses' => $i] + $measured + ['banner_queries' => count($bannerQueries)];
        }

        self::report(['type' => 'guest_measure', 'route' => '/prepodavately/{slug}', 'rows' => array_values($rows)]);

        $limits = self::limits();
        if (getenv('H9303_LIMITS_WRITE') === '1') {
            $limits['teachers.show'] = self::pin($rows);
            self::storeLimits($limits);
        }
        $this->assertArrayHasKey('teachers.show', $limits, 'No guest budget row — re-pin with H9303_LIMITS_WRITE=1.');

        $budget = $limits['teachers.show'];
        $this->assertSame($budget['banner_queries_max'], $rows[2]['banner_queries'], 'Banner queries at 2 courses');
        $this->assertSame($budget['banner_queries_max'], $rows[8]['banner_queries'], 'Banner queries at 8 courses');
        $this->assertLessThanOrEqual($budget['queries_max_at_2'], $rows[2]['queries'], 'SQL ceiling at 2 courses exceeded');
        $this->assertLessThanOrEqual($budget['growth_max_2_to_8'], $rows[8]['queries'] - $rows[2]['queries'], 'SQL grew 2→8 courses');
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private static function pin(array $rows): array
    {
        return [
            'route' => '/prepodavately/{slug}',
            'banner_queries_max' => 1,
            'queries_at_2' => $rows[2]['queries'],
            'queries_at_8' => $rows[8]['queries'],
            'queries_max_at_2' => (int) ceil($rows[2]['queries'] * 1.2) + 2,
            'growth_max_2_to_8' => max(0, $rows[8]['queries'] - $rows[2]['queries']) + 1,
        ];
    }

    private static function limits(): array
    {
        $json = file_exists(self::LIMITS_FILE) ? (string) file_get_contents(self::LIMITS_FILE) : '';

        return $json === '' ? [] : (json_decode($json, true) ?? []);
    }

    private static function storeLimits(array $limits): void
    {
        ksort($limits);
        file_put_contents(self::LIMITS_FILE, json_encode($limits, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    private static function report(array $line): void
    {
        $path = getenv('H9303_REPORT');
        if ($path === false || $path === '') {
            return;
        }
        file_put_contents($path, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
    }
}
