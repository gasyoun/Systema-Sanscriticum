<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AdminQueryBudget;
use Tests\TestCase;

/**
 * H9303 — SQL read budget of 20 admin GET pages at 1 / 10 / 100 rows per page.
 *
 * Synthetic data only (in-memory SQLite). The budget file pins, per route, an
 * absolute SQL ceiling at 1 row and the allowed SQL growth 1→10 and 10→100.
 * Growth over the budget = a query per row (N+1) or a newly added per-row query.
 *
 * Regenerate the 60-row measurement (JSON lines):
 *   H9303_REPORT=/tmp/h9303.json vendor/bin/phpunit --filter AdminQueryBudgetTest
 * Re-pin limits after an INTENTIONAL query change:
 *   H9303_LIMITS_WRITE=1 H9303_REPORT=/tmp/h9303.json vendor/bin/phpunit --filter AdminQueryBudgetTest
 */
class AdminQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    public const SIZES = [1, 10, 100];

    public const LIMITS_FILE = __DIR__.'/../../fixtures/query_budget/h9303_limits.json';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        Http::preventStrayRequests();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        AdminQueryBudget::resetFixtures();
    }

    /**
     * resource short name => column overrides (array or per-row closure).
     *
     * Excluded on evidence (H9303 report, base d04496c4f): segments,
     * message-templates, partners, books, campaigns answer 403 to every role
     * under the test config; homework-submissions and course-quizzes carry a
     * composite UNIQUE constraint the generic seeder does not model; leads
     * shows 0 rows for seeder rows at every size (list filter not modelled).
     */
    public static function pages(): array
    {
        return [
            'articles' => ['Article', []],
            'announcements' => ['Announcement', ['is_published' => true, 'preview' => 'H9303 preview']],
            'story_publications' => ['TelegramBusinessStoryPublication', static fn (int $i): array => ['source_chat_id' => '-100'.(990000000 + $i), 'source_message_id' => $i]],
            'users' => ['User', static fn (int $i): array => ['email' => "h9303-{$i}@example.test", 'password' => 'h9303-synthetic-not-a-login-hash']],
            'teachers' => ['Teacher', []],
            'courses' => ['Course', []],
            'groups' => ['Group', []],
            'lessons' => ['Lesson', []],
            'payments' => ['Payment', []],
            'course_interest_requests' => ['CourseInterestRequest', []],
            'certificates' => ['Certificate', []],
            'tariffs' => ['Tariff', []],
            'categories' => ['Category', []],
            'dictionary_words' => ['DictionaryWord', []],
            'product_docs' => ['ProductDoc', []],
            'promo_codes' => ['PromoCode', []],
            'testimonials' => ['Testimonial', []],
            'inbound_emails' => ['InboundEmail', []],
            'payment_audits' => ['PaymentAudit', []],
            'course_materials' => ['CourseMaterial', []],
        ];
    }

    public static function pagesProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::pages()) as $key) {
            $cases[$key] = [$key];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('pagesProvider')]
    public function sql_growth_stays_within_the_route_budget(string $key): void
    {
        [$pageClass, $route, $model, $overrides] = self::resolve($key);
        $admin = User::factory()->create(['role' => Roles::SUPER_ADMIN, 'is_admin' => true]);

        // The first request in a process pays one-off discovery / static-cache
        // costs. It is deliberately unmeasured so that all three sizes are
        // compared in the same warm state. It runs with one synthetic row
        // because an empty table renders no pagination controls at all, and it
        // tells us the table's own page-size ceiling: a page shows as many rows
        // as its selector allows.
        $probe = AdminQueryBudget::seed($model, 1, $overrides);
        $warm = $this->actingAs($admin)->get($route)->assertOk();
        AdminQueryBudget::forgetSeeded($model, $probe);
        $limit = self::maxPageOption((string) $warm->getContent());
        $perPage = $limit === null ? [] : ['tables.'.md5($pageClass).'_per_page' => $limit];

        $rows = [];
        foreach (self::SIZES as $n) {
            $ids = AdminQueryBudget::seed($model, $n, $overrides);
            Cache::flush();
            $row = AdminQueryBudget::measure(fn () => $this->actingAs($admin)->withSession($perPage)->get($route));
            AdminQueryBudget::forgetSeeded($model, $ids);
            $rows[$n] = ['size' => $n] + $row;
        }

        self::report(['type' => 'measure', 'key' => $key, 'route' => $route, 'model' => $model, 'page_limit' => $limit, 'rows' => array_values($rows)]);

        $this->assertSame([200, 200, 200], array_column($rows, 'status'), "HTTP status per size for {$route}");
        $limits = self::limits();
        if (getenv('H9303_LIMITS_WRITE') === '1') {
            $limits['routes'][$key] = self::pin($route, $limit, $rows);
            self::storeLimits($limits);
        }
        $this->assertArrayHasKey($key, $limits['routes'], "No budget row for {$route} — re-pin with H9303_LIMITS_WRITE=1.");

        $budget = $limits['routes'][$key];
        $this->assertSame($budget['rows_at_100'], $rows[100]['rows'], "Rows actually displayed at 100 seeded — {$route}");
        $this->assertLessThanOrEqual($budget['queries_max_at_1'], $rows[1]['queries'], "SQL ceiling at 1 row exceeded — {$route}");
        $this->assertLessThanOrEqual($budget['growth_max_1_to_10'], $rows[10]['queries'] - $rows[1]['queries'], "SQL grew 1→10 rows — {$route}");
        $this->assertLessThanOrEqual($budget['growth_max_10_to_100'], $rows[100]['queries'] - $rows[10]['queries'], "SQL grew 10→100 rows — {$route}");
    }

    #[Test]
    public function every_route_is_reachable_by_super_admin_and_the_role_matrix_is_recorded(): void
    {
        $users = [];
        foreach ([Roles::SUPER_ADMIN, Roles::ADMIN, Roles::MANAGER, Roles::ACCOUNTANT, Roles::TEACHER, null] as $role) {
            $users[$role ?? 'default'] = User::factory()->create(array_filter(
                ['role' => $role, 'is_admin' => in_array($role, [Roles::SUPER_ADMIN, Roles::ADMIN], true)],
                static fn ($value): bool => $value !== null,
            ));
        }

        $matrix = [];
        foreach (array_keys(self::pages()) as $key) {
            [, $route] = self::resolve($key);
            foreach ($users as $label => $user) {
                Cache::flush();
                $matrix[$route][$label] = $this->actingAs($user)->get($route)->getStatusCode();
            }
        }

        self::report(['type' => 'roles', 'matrix' => $matrix]);

        foreach ($matrix as $route => $byRole) {
            $this->assertSame(200, $byRole['super_admin'], "super_admin must open {$route}");
        }
    }

    /** @return array{0: string, 1: string, 2: class-string, 3: array|callable} */
    private static function resolve(string $key): array
    {
        [$short, $overrides] = self::pages()[$key];
        $resource = 'App\\Filament\\Resources\\'.$short.'Resource';
        $files = glob(dirname(__DIR__, 3)."/app/Filament/Resources/{$short}Resource/Pages/List*.php");
        $pageClass = $resource.'\\Pages\\'.basename((string) ($files[0] ?? ''), '.php');

        return [$pageClass, (string) parse_url((string) $resource::getUrl('index'), PHP_URL_PATH), $resource::getModel(), $overrides];
    }

    private static function pin(string $route, ?int $limit, array $rows): array
    {
        return [
            'route' => $route,
            'page_limit' => $limit,
            'rows_at_100' => $rows[100]['rows'],
            'queries_at_1' => $rows[1]['queries'],
            'queries_at_10' => $rows[10]['queries'],
            'queries_at_100' => $rows[100]['queries'],
            'queries_max_at_1' => (int) ceil($rows[1]['queries'] * 1.2) + 2,
            'growth_max_1_to_10' => max(0, $rows[10]['queries'] - $rows[1]['queries']) + 1,
            'growth_max_10_to_100' => max(0, $rows[100]['queries'] - $rows[10]['queries']) + 1,
        ];
    }

    /** Largest value of the table's own page-size selector; null when the page has none. */
    private static function maxPageOption(string $html): ?int
    {
        if (preg_match('/wire:model[^>]*="tableRecordsPerPage".*?<\/select>/s', $html, $select) !== 1) {
            return null;
        }
        preg_match_all('/<option value="(\d+)"/', $select[0], $options);

        return $options[1] === [] ? null : (int) max(array_map('intval', $options[1]));
    }

    private static function limits(): array
    {
        $json = file_exists(self::LIMITS_FILE) ? (string) file_get_contents(self::LIMITS_FILE) : '';

        return $json === '' ? ['routes' => []] : (json_decode($json, true) ?? ['routes' => []]);
    }

    private static function storeLimits(array $limits): void
    {
        ksort($limits['routes']);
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
