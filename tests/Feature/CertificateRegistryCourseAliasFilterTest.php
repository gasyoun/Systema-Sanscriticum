<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CertificateRegistryCourseAliasFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_bookmarked_filtered_page_survives_course_slug_rename_without_losing_filters(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create(['title' => 'Fixture course alpha', 'slug' => 'registry-alpha-before']);
        $other = Course::factory()->create(['title' => 'Fixture course beta', 'slug' => 'registry-beta']);
        $student = User::factory()->create(['name' => 'Synthetic registry participant']);
        $rows = [];
        for ($i = 1; $i <= 51; $i++) {
            $rows[] = $this->row($course, $student, 'ALPHA-FIXTURE-'.$i);
        }
        $rows[] = $this->row($course, $student, 'ALPHA-OTHER-YEAR', '2024-01-01');
        $rows[] = $this->row($other, $student, 'BETA-FIXTURE-ONLY');
        DB::table('certificates')->insert($rows);

        $filters = ['sort' => 'date', 'course' => $course->slug, 'year' => '2025'];
        $firstPage = $this->get(route('certificate.registry', $filters))->assertOk();
        $first = new Crawler($firstPage->getContent());
        $this->assertSame($course->slug, $first->filter('select[name="course"] option[selected]')->attr('value'));
        $this->assertCount(50, $this->certificateLinks($first));
        $bookmark = $first->filter('a[rel="next"]')->first()->attr('href');
        $before = new Crawler($this->get($bookmark)->assertOk()->getContent());
        $this->assertSame([['ALPHA-FIXTURE-1', route('certificate.verify', 'ALPHA-FIXTURE-1')]], $this->certificateLinks($before));

        $oldSlug = $course->slug;
        $course->update(['slug' => 'registry-alpha-after']);
        $this->assertSame($course->id, Course::resolveBySlug($oldSlug)?->id);
        $canonical = array_replace($filters, ['course' => $course->slug]) + ['page' => '2'];

        // A saved link should return to the same selection, never an unfiltered registry.
        $redirect = $this->from(route('certificate.registry'))->get($bookmark)->assertStatus(302);
        $destination = $redirect->headers->get('Location');
        $this->assertSame('/sertifikat', parse_url($destination, PHP_URL_PATH));
        parse_str((string) parse_url($destination, PHP_URL_QUERY), $params);
        $this->assertEquals($canonical, $params);

        $after = new Crawler($this->get($destination)->assertOk()->getContent());
        $direct = new Crawler($this->get(route('certificate.registry', $canonical))->assertOk()->getContent());
        $this->assertSame($this->certificateLinks($before), $this->certificateLinks($after));
        $this->assertSame($this->certificateLinks($direct), $this->certificateLinks($after));
        $this->assertSame($course->slug, $after->filter('select[name="course"] option[selected]')->attr('value'));
        $this->assertSame('2025', $after->filter('select[name="year"] option[selected]')->attr('value'));
        $this->assertSame('date', $after->filter('input[name="sort"]')->attr('value'));
    }

    public function test_reused_canonical_slug_still_selects_its_current_course(): void
    {
        Http::preventStrayRequests();
        $first = Course::factory()->create(['slug' => 'registry-reusable']);
        $second = Course::factory()->create(['slug' => 'registry-other']);
        $student = User::factory()->create(['name' => 'Synthetic registry participant']);
        DB::table('certificates')->insert([
            $this->row($first, $student, 'FIRST-FIXTURE'),
            $this->row($second, $student, 'SECOND-FIXTURE'),
        ]);
        $old = route('certificate.registry', ['course' => $first->slug, 'sort' => 'group', 'year' => '2025']);
        $first->update(['slug' => 'registry-renamed']);
        $this->get($old)->assertStatus(302);

        $second->update(['slug' => 'registry-reusable']);
        $this->assertSame($second->id, Course::resolveBySlug('registry-reusable')?->id);
        $current = new Crawler($this->get($old)->assertOk()->getContent());
        $this->assertSame([['SECOND-FIXTURE', route('certificate.verify', 'SECOND-FIXTURE')]], $this->certificateLinks($current));
        $this->assertSame('registry-reusable', $current->filter('select[name="course"] option[selected]')->attr('value'));
    }

    public function test_unknown_course_keeps_existing_validation_failure(): void
    {
        Http::preventStrayRequests();
        $registry = route('certificate.registry');
        $this->from($registry)->get(route('certificate.registry', ['course' => 'missing-registry-course', 'year' => '2025']))
            ->assertRedirect($registry)->assertSessionHasErrors('course');
        $this->from($registry)->get(route('certificate.registry', ['course' => '0']))
            ->assertRedirect($registry)->assertSessionHasErrors('course');
        $this->from($registry)->get(route('certificate.registry', ['course' => ['unexpected']]))
            ->assertRedirect($registry)->assertSessionHasErrors('course');
    }

    private function row(Course $course, User $student, string $number, string $date = '2025-03-04'): array
    {
        // Only synthetic stored rows, no issuance, PDF generation, or verify request.
        return [
            'user_id' => $student->id,
            'course_id' => $course->id,
            'number' => $number,
            'issued_at' => $date,
        ];
    }

    private function certificateLinks(Crawler $page): array
    {
        return $page->filter('tbody tr a')->each(fn (Crawler $link): array => [$link->text(), $link->attr('href')]);
    }
}
