<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseContinuationBannerQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_page_reads_the_first_lesson_id_only_for_the_direct_link(): void
    {
        config(['features.cabinet_hybrid' => false]);
        $begin = Course::factory()->create(['title' => 'Синтетическое начало']);
        $continuation = Course::factory()->create([
            'predecessor_course_id' => $begin->id,
            'continues_from_lesson' => 13,
        ]);
        $beginGroup = Group::factory()->create();
        $continuationGroup = Group::factory()->create();
        $begin->groups()->attach($beginGroup);
        $continuation->groups()->attach($continuationGroup);

        Lesson::factory()->for($begin)->create(['sort_order' => 1, 'is_published' => false]);
        $firstLesson = Lesson::factory()->for($begin)->create(['sort_order' => 2, 'is_published' => true]);
        Lesson::factory()->for($begin)->create(['sort_order' => 3, 'is_published' => true]);
        Lesson::factory()->for($continuation)->create(['is_published' => true]);

        foreach ([false, true] as $hasBeginning) {
            $student = User::factory()->create();
            $student->groups()->attach($continuationGroup);
            if ($hasBeginning) {
                $student->groups()->attach($beginGroup);
            }
            $this->actingAs($student);
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get(route('student.course', $continuation->slug))->assertOk();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }

            $banner = (new Crawler($response->getContent()))->filter('[data-testid="course-continuation-banner"]');
            $links = $banner->filter('a')->each(fn (Crawler $anchor) => $anchor->attr('href'));
            $expected = $hasBeginning
                ? [route('student.lesson', [$begin->slug, $firstLesson->id]), route('student.course', $begin->slug)]
                : [route('shop.course.show', $begin->slug)];
            $this->assertSame($expected, $links);

            $firstLookups = array_values(array_filter($queries, static function (array $query) use ($begin): bool {
                $sql = str_replace(['"', chr(96)], '', $query['query']);

                return in_array($begin->id, $query['bindings'], true)
                    && str_contains($sql, 'from lessons where course_id = ?')
                    && str_contains($sql, 'is_published')
                    && str_contains($sql, 'order by sort_order asc, id asc limit 1');
            }));
            $this->assertCount($hasBeginning ? 1 : 0, $firstLookups);
            if ($hasBeginning) {
                $this->assertMatchesRegularExpression('/^select ["`]?id["`]? from /', $firstLookups[0]['query']);
            }
        }
    }
}
