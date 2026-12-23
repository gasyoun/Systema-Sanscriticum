<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\TeacherLoad as TeacherLoadPage;
use App\Filament\Widgets\TeacherLoadByDirectionChart;
use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Js;
use Livewire\Livewire;
use ReflectionMethod;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class TeacherLoadReportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Two teachers, two directions, three groups spread across them:
     * Teacher A leads a grammar group + a vedic group (2 total, both directions);
     * Teacher B leads one grammar group (1 total, grammar only).
     *
     * @return array{teacherA: Teacher, teacherB: Teacher, grammar: Category, vedic: Category}
     */
    private function seedScenario(): array
    {
        $grammar = Category::factory()->create(['name' => 'Грамматика', 'sort_order' => 1]);
        $vedic = Category::factory()->create(['name' => 'Ведийская литература', 'sort_order' => 2]);

        $teacherA = Teacher::create(['name' => 'Teacher A', 'email' => 'a@example.test']);
        $teacherB = Teacher::create(['name' => 'Teacher B', 'email' => 'b@example.test']);

        $courseGrammarA = Course::factory()->create(['teacher_id' => $teacherA->id]);
        $courseGrammarA->categories()->attach($grammar);

        $courseVedicA = Course::factory()->create(['teacher_id' => $teacherA->id]);
        $courseVedicA->categories()->attach($vedic);

        $courseGrammarB = Course::factory()->create(['teacher_id' => $teacherB->id]);
        $courseGrammarB->categories()->attach($grammar);

        $groupGrammarA = Group::factory()->create();
        $groupGrammarA->courses()->attach($courseGrammarA);

        $groupVedicA = Group::factory()->create();
        $groupVedicA->courses()->attach($courseVedicA);

        $groupGrammarB = Group::factory()->create();
        $groupGrammarB->courses()->attach($courseGrammarB);

        return compact('teacherA', 'teacherB', 'grammar', 'vedic');
    }

    /** @test */
    public function teacher_group_counts_and_directions_match_seeded_data(): void
    {
        $scenario = $this->seedScenario();

        $this->assertSame(2, $scenario['teacherA']->groupsLed()->count());
        $this->assertSame(1, $scenario['teacherB']->groupsLed()->count());

        $directionsA = $scenario['teacherA']->groupsLed()
            ->flatMap(fn (Group $group) => $group->directions())
            ->unique('id')
            ->pluck('name')
            ->sort()
            ->values()
            ->all();
        $this->assertSame(['Ведийская литература', 'Грамматика'], $directionsA);

        $directionsB = $scenario['teacherB']->groupsLed()
            ->flatMap(fn (Group $group) => $group->directions())
            ->unique('id')
            ->pluck('name')
            ->all();
        $this->assertSame(['Грамматика'], $directionsB);
    }

    /** @test */
    public function chart_dataset_matches_seeded_counts_per_direction(): void
    {
        $this->seedScenario();

        $widget = new TeacherLoadByDirectionChart;
        $method = new ReflectionMethod($widget, 'getData');
        $method->setAccessible(true);

        /** @var array{datasets: array<int, array{label: string, data: array<int, int>}>, labels: array<int, string>} $data */
        $data = $method->invoke($widget);

        $this->assertSame(['Teacher A', 'Teacher B'], $data['labels']);

        $byLabel = collect($data['datasets'])->keyBy('label');
        $this->assertSame([1, 1], $byLabel['Грамматика']['data']);
        $this->assertSame([1, 0], $byLabel['Ведийская литература']['data']);
    }

    public function test_chart_counts_distinct_groups_with_co_teaching_in_bounded_queries(): void
    {
        $grammar = Category::factory()->create(['name' => 'Grammar', 'sort_order' => 1]);
        $vedic = Category::factory()->create(['name' => 'Vedic', 'sort_order' => 2]);
        $a = Teacher::create(['name' => 'A', 'email' => 'a@example.test']);
        $b = Teacher::create(['name' => 'B', 'email' => 'b@example.test']);
        $c = Teacher::create(['name' => 'C', 'email' => 'c@example.test']);
        Teacher::create(['name' => 'D', 'email' => 'd@example.test']);

        $first = Course::factory()->create(['teacher_id' => $a->id]);
        $first->teachers()->attach($b);
        $first->categories()->attach($grammar);
        $second = Course::factory()->create(['teacher_id' => $b->id]);
        $second->teachers()->attach($c);
        $second->categories()->attach([$grammar->id, $vedic->id]);
        Group::factory()->create()->courses()->attach([$first->id, $second->id]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $widget = new TeacherLoadByDirectionChart;
            $data = (new ReflectionMethod($widget, 'getData'))->invoke($widget);
            $queryCount = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        // Every teacher of the shared group gets *all* its directions, once.
        $this->assertSame(['A', 'B', 'C', 'D'], $data['labels']);
        $byLabel = collect($data['datasets'])->keyBy('label');
        $this->assertSame([1, 1, 1, 0], $byLabel['Grammar']['data']);
        $this->assertSame([1, 1, 1, 0], $byLabel['Vedic']['data']);
        $this->assertSame(3, $queryCount);
    }

    public function test_teacher_load_chart_renders_batched_group_counts_on_get(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Livewire::withoutLazyLoading();

        $vedic = Category::factory()->create(['name' => 'Vedic', 'sort_order' => 3]);
        $grammar = Category::factory()->create(['name' => 'Grammar', 'sort_order' => 1]);
        Category::factory()->create(['name' => 'Unused', 'sort_order' => 2]);

        $zero = Teacher::create(['name' => 'Zed', 'email' => 'zed@example.test']);
        $a = Teacher::create(['name' => 'Alpha', 'email' => 'alpha@example.test']);
        $b = Teacher::create(['name' => 'Beta', 'email' => 'beta@example.test']);
        $c = Teacher::create(['name' => 'Gamma', 'email' => 'gamma@example.test']);

        $first = Course::factory()->create(['teacher_id' => $a->id]);
        $first->teachers()->attach($b);
        $first->categories()->attach($grammar);
        $second = Course::factory()->create(['teacher_id' => $b->id]);
        $second->teachers()->attach($c);
        $second->categories()->attach([$grammar->id, $vedic->id]);

        for ($i = 0; $i < 30; $i++) {
            Group::factory()->create()->courses()->attach([$first->id, $second->id]);
        }

        $cOnly = Course::factory()->create(['teacher_id' => null]);
        $cOnly->teachers()->attach($c);
        $cOnly->categories()->attach($vedic);
        Group::factory()->create()->courses()->attach($cOnly);

        Course::factory()->create(['teacher_id' => $zero->id])->categories()->attach($grammar);
        $noDirection = Course::factory()->create(['teacher_id' => $a->id]);
        Group::factory()->create()->courses()->attach($noDirection);
        Group::factory()->create();

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(TeacherLoadPage::getUrl(panel: 'admin'))->assertOk();
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertSee('Нагрузка по направлениям');
        $page = new Crawler($response->getContent());
        $chartState = $page->filter('[x-data^="chart({"]');
        $this->assertCount(1, $chartState);
        $this->assertStringContainsString('cachedData: '.Js::from([
            'datasets' => [
                ['label' => 'Grammar', 'data' => [30, 30, 30, 0], 'backgroundColor' => '#3b82f6'],
                ['label' => 'Unused', 'data' => [0, 0, 0, 0], 'backgroundColor' => '#10b981'],
                ['label' => 'Vedic', 'data' => [30, 30, 31, 0], 'backgroundColor' => '#f59e0b'],
            ],
            'labels' => ['Alpha', 'Beta', 'Gamma', 'Zed'],
        ])->toHtml(), $chartState->attr('x-data'));

        $this->assertCount(1, preg_grep('/\bcount\(\*\) as group_count\b/i', $queries));
        $this->assertCount(0, preg_grep('/\bselect ["\x60]?id["\x60]? from ["\x60]?groups["\x60]?$/i', $queries));
        Queue::assertNothingPushed();
    }

    /** @test */
    public function page_renders_with_table_and_chart_for_admin(): void
    {
        $this->seedScenario();
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $this->assertTrue(TeacherLoadPage::canAccess());

        Livewire::test(TeacherLoadPage::class)
            ->assertOk()
            ->assertSee('Teacher A')
            ->assertSee('Teacher B')
            ->assertSee('Грамматика');
    }

    public function test_teacher_load_table_reuses_groups_for_the_count_and_directions(): void
    {
        Http::preventStrayRequests();
        $this->seedScenario();
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(TeacherLoadPage::getUrl(panel: 'admin'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $page = new Crawler($response->getContent());
        $rows = [];
        foreach ($page->filter('table tr') as $row) {
            $record = new Crawler($row);
            if ($record->filter('td.fi-table-cell-name')->count() !== 1) {
                continue;
            }

            $rows[$record->filter('td.fi-table-cell-name')->text()] = [
                $record->filter('td.fi-table-cell-groups-led-count')->text(),
                $record->filter('td.fi-table-cell-directions')->text(),
            ];
        }
        $this->assertSame('2', $rows['Teacher A'][0]);
        $this->assertStringContainsString('Грамматика', $rows['Teacher A'][1]);
        $this->assertStringContainsString('Ведийская литература', $rows['Teacher A'][1]);
        $this->assertSame(['1', 'Грамматика'], $rows['Teacher B']);

        $groupReads = array_filter($queries, static function (array $query): bool {
            $sql = strtolower(str_replace(['"', chr(96)], '', $query['query']));

            return str_starts_with($sql, 'select * from groups where exists');
        });
        $this->assertCount(2, $groupReads);
    }

    /** @test */
    public function teacher_role_sees_only_their_own_row(): void
    {
        $scenario = $this->seedScenario();
        $teacherUser = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $scenario['teacherA']->id]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);

        Livewire::test(TeacherLoadPage::class)
            ->assertOk()
            ->assertSee('Teacher A')
            ->assertDontSee('Teacher B');
    }

    public function test_direction_filter_matches_directions_shown_for_shared_groups(): void
    {
        $grammar = Category::factory()->create(['name' => 'Грамматика', 'sort_order' => 1]);
        $vedic = Category::factory()->create(['name' => 'Ведийская литература', 'sort_order' => 2]);
        $teacher = static fn (string $id): Teacher => Teacher::create([
            'name' => 'Teacher '.$id,
            'email' => $id.'@example.test',
        ]);
        $a = $teacher('a');
        $b = $teacher('b');
        $co = $teacher('co');
        $ungrouped = $teacher('ungrouped');

        $courseA = Course::factory()->create(['teacher_id' => $a->id]);
        $courseA->categories()->attach($grammar);
        $courseB = Course::factory()->create(['teacher_id' => $b->id]);
        $courseB->categories()->attach($vedic);
        $courseB->teachers()->attach($co);
        Group::factory()->create()->courses()->attach([$courseA->id, $courseB->id]);
        Course::factory()->create(['teacher_id' => $ungrouped->id])->categories()->attach($vedic);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        $page = Livewire::test(TeacherLoadPage::class)
            ->assertCountTableRecords(4)
            ->filterTable('direction', $vedic->id)
            ->assertCanSeeTableRecords([$a, $b, $co])
            ->assertCanNotSeeTableRecords([$ungrouped])
            ->assertCountTableRecords(3);

        $page->filterTable('direction', $grammar->id)
            ->assertCanSeeTableRecords([$a, $b, $co])
            ->assertCanNotSeeTableRecords([$ungrouped])
            ->assertCountTableRecords(3);
    }
}
