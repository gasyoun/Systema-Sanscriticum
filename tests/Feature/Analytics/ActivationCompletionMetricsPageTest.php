<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Filament\Pages\ActivationCompletionMetrics;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonView;
use App\Models\Payment;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H3764 — gate + flag + rendered values. The gate is RoleGate::accounting()
 * (MG ruling 30-08-2026): an ordinary admin does NOT pass, unlike the finance
 * dashboards.
 */
class ActivationCompletionMetricsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-06-01 12:00:00'));
        config(['features.activation_completion_metrics' => true]);
        config(['activation_metrics.min_denominator' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedOneCohort(): void
    {
        $course = Course::factory()->create(['title' => 'Санскрит-1']);
        $student = User::factory()->create(['login_count' => 3]);

        Payment::withoutEvents(function () use ($student, $course): void {
            Payment::create([
                'user_id' => $student->id,
                'course_id' => $course->id,
                'tariff' => 'block_1',
                'amount' => 5000,
                'status' => 'paid',
                'is_conditional' => false,
                'created_at' => Carbon::parse('2026-01-10 12:00:00'),
            ]);
        });

        $lesson = Lesson::factory()->create(['course_id' => $course->id]);
        LessonView::create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'course_id' => $course->id,
            'first_opened_at' => Carbon::parse('2026-01-15 12:00:00'),
            'last_opened_at' => Carbon::parse('2026-01-15 12:00:00'),
            'is_completed' => true,
        ]);

        DB::table('course_user')->insert([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @test */
    public function accountant_sees_both_metric_blocks_with_their_denominators(): void
    {
        $this->seedOneCohort();
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));

        $this->assertTrue(ActivationCompletionMetrics::canAccess());

        $this->get('/admin/activation-completion-metrics')
            ->assertSuccessful()
            ->assertSee('O2 · Активация по когортам')
            ->assertSee('C4 · Завершаемость по курсам')
            ->assertSee('C4 · Завершаемость по потокам')
            ->assertSee('Знаменатели — читать до процентов')
            ->assertSee('config/activation_metrics.php')
            ->assertSee('2026-01')
            ->assertSee('Санскрит-1');
    }

    /**
     * Рулинг MG 01-09-2026: доходимость учеников нужна и куратору, и админу,
     * не только бухгалтеру. Пин по всем ролям сразу, чтобы сужение гейта
     * обратно не прошло молча.
     *
     * @test
     */
    public function admin_accountant_manager_and_super_admin_all_pass_the_gate(): void
    {
        $this->seedOneCohort();

        foreach ([Roles::ADMIN, Roles::ACCOUNTANT, Roles::MANAGER, Roles::SUPER_ADMIN] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));

            $this->assertTrue(
                ActivationCompletionMetrics::canAccess(),
                "роль {$role} должна проходить гейт"
            );
            $this->assertTrue(
                ActivationCompletionMetrics::shouldRegisterNavigation(),
                "роль {$role} должна видеть пункт меню"
            );
            $this->get('/admin/activation-completion-metrics')->assertSuccessful();
        }
    }

    /** @test */
    public function curator_sees_the_same_numbers_as_the_accountant(): void
    {
        // Страница агрегатная: ни денег, ни персональных данных — сужать
        // куратору нечего, и он должен видеть ровно то же самое.
        $this->seedOneCohort();

        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));
        $asAccountant = $this->get('/admin/activation-completion-metrics')->getContent();

        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        $asManager = $this->get('/admin/activation-completion-metrics')->getContent();

        foreach (['Санскрит-1', '2026-01', 'O2 · Активация по когортам'] as $needle) {
            $this->assertStringContainsString($needle, $asAccountant);
            $this->assertStringContainsString($needle, $asManager);
        }
    }

    /** @test */
    public function teacher_and_student_cannot_open_the_page(): void
    {
        // Преподавателю нужна доходимость СВОЕГО курса, а не школы — это
        // отдельная задача с другим знаменателем, а не расширение этого гейта.
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));
        $this->assertFalse(ActivationCompletionMetrics::canAccess());
        $this->get('/admin/activation-completion-metrics')->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => null]));
        $this->assertFalse(ActivationCompletionMetrics::canAccess());
        $this->get('/admin/activation-completion-metrics')->assertForbidden();
    }

    /** @test */
    public function empty_database_renders_no_data_wording_not_zero_percent(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));

        $this->get('/admin/activation-completion-metrics')
            ->assertSuccessful()
            ->assertSee('Нет данных');
    }

    public function test_course_completion_reads_only_pairs_in_the_displayed_denominator(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['activation_metrics.completion_lesson_ratio' => 0.75]);

        $course = Course::factory()->create(['title' => 'Курс для проверки прогресса']);
        $parallel = Course::factory()->create(['title' => 'Параллельный курс']);
        $lessons = Lesson::factory()->count(4)->create(['course_id' => $course->id]);
        $parallelLesson = Lesson::factory()->create(['course_id' => $parallel->id]);
        $finished = User::factory()->create(['role' => null]);
        $partial = User::factory()->create(['role' => null]);
        $staff = User::factory()->create(['role' => Roles::TEACHER]);
        $other = User::factory()->create(['role' => null]);
        $visitors = User::factory()->count(12)->create(['role' => null]);

        DB::table('course_user')->insert([
            ['course_id' => $course->id, 'user_id' => $finished->id, 'status' => 'Записался'],
            ['course_id' => $course->id, 'user_id' => $partial->id, 'status' => 'Завершил'],
            ['course_id' => $course->id, 'user_id' => $staff->id, 'status' => 'Записался'],
            ['course_id' => $parallel->id, 'user_id' => $other->id, 'status' => 'Записался'],
        ]);

        foreach ($lessons->take(3) as $index => $lesson) {
            DB::table('lesson_user')->insert([
                ['lesson_id' => $lesson->id, 'user_id' => $finished->id, 'is_completed' => true],
                ['lesson_id' => $lesson->id, 'user_id' => $partial->id, 'is_completed' => $index < 2],
                ['lesson_id' => $lesson->id, 'user_id' => $staff->id, 'is_completed' => true],
                ['lesson_id' => $lesson->id, 'user_id' => $other->id, 'is_completed' => true],
            ]);
        }
        foreach ($visitors->chunk(100) as $batch) {
            DB::table('lesson_user')->insert($batch->map(fn (User $user): array => [
                'lesson_id' => $lessons[0]->id,
                'user_id' => $user->id,
                'is_completed' => true,
            ])->all());
        }
        DB::table('lesson_user')->insert([
            ['lesson_id' => $parallelLesson->id, 'user_id' => $other->id, 'is_completed' => true],
            ['lesson_id' => $parallelLesson->id, 'user_id' => $finished->id, 'is_completed' => true],
        ]);

        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get('/admin/activation-completion-metrics')->assertOk();
            $completions = array_values(array_filter(DB::getQueryLog(), static function (array $entry): bool {
                $sql = strtolower(str_replace(['"', chr(96)], '', $entry['query']));

                return str_contains($sql, 'from lesson_user')
                    && str_contains($sql, 'group by lessons.course_id, lesson_user.user_id');
            }));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $page = new Crawler($response->getContent());
        $courseRows = $page->filter('[data-testid="completion-courses"] tbody tr')
            ->each(fn (Crawler $row): array => $row->filter('td')->each(fn (Crawler $cell): string => $cell->text()));
        $this->assertSame([
            ['Курс для проверки прогресса', '2', '0', '4', '50,0 % (1 / 2, порог 3 ур.)', '0,0 % (0 / 2)'],
            ['Параллельный курс', '1', '0', '1', '100,0 % (1 / 1, порог 1 ур.)', '0,0 % (0 / 1)'],
        ], $courseRows);
        $this->assertCount(1, $completions);

        // Replay the captured read outside the request log to verify what SQL returned to PHP.
        $rows = DB::select($completions[0]['query'], $completions[0]['bindings']);
        $this->assertEqualsCanonicalizing([
            $course->id.':'.$finished->id.':3',
            $course->id.':'.$partial->id.':2',
            $parallel->id.':'.$other->id.':1',
        ], array_map(static fn (object $row): string => $row->course_id.':'.$row->user_id.':'.$row->c, $rows));
    }

    /** @test */
    public function blade_does_not_hardcode_thresholds(): void
    {
        $blade = file_get_contents(resource_path('views/filament/pages/activation-completion-metrics.blade.php'));

        $this->assertIsString($blade);
        $this->assertStringNotContainsString('0.8', $blade);
        $this->assertStringNotContainsString('80 %', $blade);
        $this->assertStringContainsString('config_source', $blade);
        $this->assertStringContainsString('lesson_ratio', $blade);
    }
}
