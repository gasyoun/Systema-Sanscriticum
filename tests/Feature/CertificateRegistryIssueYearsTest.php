<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CertificateRegistryIssueYearsTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_fetches_only_distinct_years_and_keeps_filter_and_pagination(): void
    {
        $course = Course::factory()->create(['slug' => 'registry-year-fixture']);
        $other = Course::factory()->create();
        $student = User::factory()->create();

        $rows = [];
        for ($i = 1; $i <= 51; $i++) {
            $rows[] = [
                'user_id' => $student->id,
                'course_id' => $course->id,
                'number' => 'YEAR-FIXTURE-'.$i,
                'issued_at' => $i === 1 ? '2025-01-01' : '2025-12-31',
            ];
        }
        foreach (['2024-12-31', '2026-01-01'] as $date) {
            $rows[] = [
                'user_id' => $student->id,
                'course_id' => $other->id,
                'number' => 'YEAR-OTHER-'.$date,
                'issued_at' => $date,
            ];
        }
        DB::table('certificates')->insert($rows);

        DB::enableQueryLog();
        try {
            $response = $this->get(route('certificate.registry', [
                'course' => $course->slug,
                'year' => '2025',
            ]))->assertOk()->assertViewHas('years', fn ($years) => $years->all() === [2026, 2025, 2024]);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $page = new Crawler($response->getContent());
        $this->assertSame(['', '2026', '2025', '2024'], $page->filter('select[name="year"] option')->extract(['value']));
        $this->assertSame(['2025'], $page->filter('select[name="year"] option[selected]')->extract(['value']));
        $this->assertCount(50, $page->filter('tbody tr'));
        $response->assertSee('YEAR-FIXTURE-51')->assertDontSee('YEAR-OTHER-');

        // Re-run the exact menu query recorded by the guest GET to count the rows it returns, not just the rendered options.
        $menu = collect($queries)->sole(static function (array $entry): bool {
            $sql = strtolower(str_replace(['"', chr(96)], '', $entry['query']));

            return str_contains($sql, 'from certificates where issued_at is not null');
        });
        $this->assertCount(3, DB::select($menu['query'], $menu['bindings']));

        $next = $page->filter('a[rel="next"]')->first()->attr('href');
        parse_str((string) parse_url($next, PHP_URL_QUERY), $params);
        $this->assertEquals(['course' => $course->slug, 'year' => '2025', 'page' => '2'], $params);

        $this->get($next)
            ->assertOk()
            ->assertSee(route('certificate.verify', 'YEAR-FIXTURE-1'), false)
            ->assertDontSee('YEAR-FIXTURE-51')
            ->assertDontSee('YEAR-OTHER-');
    }
}
