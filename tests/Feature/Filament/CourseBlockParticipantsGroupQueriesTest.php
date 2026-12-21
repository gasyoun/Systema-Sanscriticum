<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\CourseBlockParticipants;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseBlockParticipantsGroupQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_reuses_group_rows_to_count_unique_participants(): void
    {
        Http::preventStrayRequests();
        $course = Course::factory()->create(['title' => 'Синтетический курс']);
        $alpha = Group::factory()->create(['name' => 'Учебная группа Альфа']);
        $beta = Group::factory()->create(['name' => 'Учебная группа Бета']);
        $course->groups()->attach([$alpha->id, $beta->id]);

        $shared = User::factory()->create();
        $shared->groups()->attach([$alpha->id, $beta->id]);
        User::factory()->create()->groups()->attach($alpha);
        User::factory()->create()->groups()->attach($beta);

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(CourseBlockParticipants::getUrl())->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $html = new Crawler($response->getContent());
        $this->assertSame('3', $html->filterXPath('//div[normalize-space(.) = "Участников в группах курса"]/following-sibling::div[1]')->text());
        $this->assertCount(1, $html->filterXPath('//span[starts-with(normalize-space(.), "Учебная группа Альфа")]/b[normalize-space(.) = "2"]'));
        $this->assertCount(1, $html->filterXPath('//span[starts-with(normalize-space(.), "Учебная группа Бета")]/b[normalize-space(.) = "2"]'));

        $idOnlyReads = array_filter($queries, static function (array $query): bool {
            $sql = strtolower(str_replace(['"', chr(96)], '', $query['query']));

            return str_starts_with($sql, 'select groups.id from groups inner join course_group');
        });
        $this->assertCount(0, $idOnlyReads);
    }
}
