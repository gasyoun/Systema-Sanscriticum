<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Http\Controllers\GatedAssetController;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\BuhlerPupilSupplements;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesBuhlerPrivateDisk;
use Tests\TestCase;

/**
 * H9174 — сверка доступа к платному материалу (конспект Бюлера XXXI) по трём
 * поверхностям: карточка кабинета, прямой маршрут, API. Только локальная
 * фикстура: никакого Dot, продовых данных и изменения сервиса.
 *
 * Политика материала — BuhlerPupilSupplements::releasesFor(): флаг
 * buhler_pupil_supplements.runtime_enabled → готовый маркер → курс →
 * PaidShikshaEligibility::confirms() → когорта → окно главы → проверенные байты.
 * Карточка (cardsFor) и маршрут (downloadFor) читают один предикат, поэтому
 * скрытая карточка не считается доказательством запрета: каждая строка
 * дополнительно обращается к прямому маршруту.
 *
 * Колонка API — N/A: маршрута выдачи материала в API нет (проверяет отдельный
 * тест по живому списку маршрутов). Она исключена из PASS; остаётся только
 * защита от утечки: API-листинг не называет файл.
 */
final class MaterialAccessParityMatrixTest extends TestCase
{
    use RefreshDatabase;
    use UsesBuhlerPrivateDisk;

    private const FIXTURE = 'FIXTURE_PRIVATE_PDF';

    /** role => [метка, карточка при включённом флаге, HTTP прямого маршрута при включённом флаге] */
    private const FLAG_ON = [
        'guest' => ['Гость', false, 302],
        'no_purchase' => ['Пользователь без покупки', false, 404],
        'right_purchase' => ['Нужная покупка', true, 200],
        'foreign_purchase' => ['Чужая покупка (оплачен block_7 того же курса)', false, 404],
        'expired' => ['Истёкший доступ (grace ещё идёт)', false, 404],
        'revoked' => ['Отозванный доступ', false, 404],
        'unconfirmed' => ['Неподтверждённая оплата (pending)', false, 404],
        'manual' => ['Ручной доступ (SOURCE_MANUAL без платежа)', false, 404],
    ];

    private Course $club;

    private Course $buhler;

    private Group $group;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.club_membership', true);
        config()->set('membership.club.course_slug', 'club');
        Storage::fake('local', ['visibility' => 'private', 'directory_visibility' => 'private']);
        Storage::fake('public');

        $this->club = Course::factory()->create(['slug' => 'club']);
        $this->buhler = Course::factory()->create([
            'id' => 343, 'slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true,
        ]);
        $this->group = $this->stateGroup(81, 30);
        $this->lesson = Lesson::factory()->create([
            'course_id' => $this->buhler->id,
            'id' => BuhlerPupilSupplements::LESSON_ID,
            'title' => 'Урок XXXI — Имена числительные',
            'is_published' => true,
        ]);
    }

    public function test_flag_on_matrix_eight_roles_by_cabinet_and_direct_route(): void
    {
        $this->needsPosixDisk();
        $this->enableRelease();

        $rows = $this->measure();
        $this->export('matrix-flag-on', $rows);
        $this->assertMatrix($rows, self::FLAG_ON);
    }

    public function test_flag_off_closes_every_role_including_a_valid_purchase(): void
    {
        // Флаг — единственная переменная: на POSIX файл и маркер готовы.
        if (function_exists('posix_geteuid')) {
            $this->enableRelease();
        }
        config()->set('buhler_pupil_supplements.runtime_enabled', false);

        $rows = $this->measure();
        $this->export('matrix-flag-off', $rows);
        $closed = array_map(static fn (array $row): array => [$row[0], false, $row[2] === 302 ? 302 : 404], self::FLAG_ON);
        $this->assertMatrix($rows, $closed);
    }

    public function test_api_column_is_not_applicable_no_api_route_delivers_material(): void
    {
        $delivery = [];
        $apiMaterial = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $action = $route->getActionName();
            if (is_string($action) && str_contains($action, GatedAssetController::class)) {
                $delivery[$route->getName() ?: '(без имени)'] = $uri;
            }
            // Выдача — только чтение (GET/HEAD). api/lessons/{lesson}/transcript —
            // POST-приём стенограммы от n8n по секрету (LessonController::storeTranscript),
            // это не выдача материала и не точка входа для ролей матрицы.
            $reads = array_intersect($route->methods(), ['GET', 'HEAD']) !== [];
            if ($reads && str_starts_with($uri, 'api/') && preg_match('~material|homework-files|transcript|conditions|supplement~i', $uri) === 1) {
                $apiMaterial[] = $uri;
            }
        }

        // Точки входа — только веб-кабинет (routes/web/03-student-cabinet.php).
        $this->assertSame('c/{slug}/u/{lessonId}/materials/{file}', $delivery['student.lesson.material'] ?? null);
        $this->assertSame('dvaram/buhler/chapters/{chapter}/conditions', $delivery['student.buhler.pupil-supplement'] ?? null);
        $this->assertSame([], array_values(array_filter($delivery, static fn (string $uri): bool => str_starts_with($uri, 'api/'))));
        // routes/api.php: маршрута материала нет — если он появится, матрицу нужно дополнить.
        $this->assertSame([], $apiMaterial, 'В API появился маршрут материала: колонка API перестала быть N/A — дополни матрицу H9174.');

        $this->export('api-census', ['entry' => [
            'label' => 'Маршруты GatedAssetController', 'ui' => implode('; ', array_map(static fn ($uri, $name): string => "$name = $uri", $delivery, array_keys($delivery))),
            'card' => false, 'route' => 0, 'api' => 'N/A', 'leak' => false,
        ]]);
    }

    public function test_post_payment_navigation_is_not_a_right_to_the_material(): void
    {
        $this->needsPosixDisk();
        $this->enableRelease();
        $uri = $this->uri();

        // Страница возврата после оплаты (PaymentController::success) только читает
        // платёж и ведёт в кабинет/на курс. Право на материал она не выдаёт.
        foreach (['right_purchase', 'foreign_purchase', 'unconfirmed'] as $role) {
            $user = User::factory()->create();
            $this->role($user, $role);
            $receipt = $this->actingAs($user)->get('/payment/success');
            if ($receipt->getStatusCode() === 200) {
                $receipt->assertDontSee($uri);
            }
            $expected = self::FLAG_ON[$role][2];
            $this->assertSame($expected, $this->actingAs($user->fresh())->get($uri)->getStatusCode(), "После страницы возврата: $role");
        }
    }

    private function needsPosixDisk(): void
    {
        if (! function_exists('posix_geteuid')) {
            $this->markTestSkipped('Приватная выдача проверяет маски 0700/0600 и posix_geteuid: нужен POSIX (Linux/macOS/CI); на Windows — пропуск.');
        }
    }

    private function enableRelease(): void
    {
        $this->fakeBuhlerPrivateDisk();
        $this->bindFixtureRelease();
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::READY, hash('sha256', self::FIXTURE));
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::PATH, self::FIXTURE);
        config()->set('buhler_pupil_supplements.runtime_enabled', true);
    }

    /** @return array<string, array{label:string, ui:string, card:bool, route:int, api:string, leak:bool}> */
    private function measure(): array
    {
        $uri = $this->uri();
        $rows = [];

        foreach (self::FLAG_ON as $role => [$label]) {
            $user = $role === 'guest' ? null : tap(User::factory()->create(), function (User $fresh) use ($role): void {
                $this->role($fresh, $role);
            });

            // Интерфейс: настоящая главная кабинета; если она не 200 — та же карточка через partial.
            $page = $this->acting($user)->get('/dvaram');
            $basis = 'GET /dvaram → HTTP '.$page->getStatusCode();
            $html = (string) $page->getContent();
            if ($page->getStatusCode() !== 200) {
                $html = $user instanceof User ? view('student.partials.membership-status')->render() : '';
                $basis .= $user instanceof User ? ', карточка по partial' : ', редирект на вход';
            }
            $card = str_contains($html, $uri);

            // Прямой маршрут: обращение идёт напрямую, вывод не выводится из скрытой карточки.
            $response = $this->acting($user)->get($uri);
            $status = $response->getStatusCode();
            if ($status === 200) {
                $response->assertDownload(BuhlerPupilSupplements::FILENAME)->assertStreamedContent(self::FIXTURE);
            } else {
                $response->assertDontSee(self::FIXTURE);
            }

            // API: маршрута материала нет (N/A). Замер только фиксирует, что листинг не называет файл.
            $headers = $user instanceof User
                ? ['Authorization' => 'Bearer '.$user->createToken('h9174-parity')->plainTextToken]
                : [];
            $listing = $this->acting($user)->withHeaders($headers)->getJson('/api/v1/courses/'.$this->buhler->slug.'/lessons');
            $body = (string) $listing->getContent();
            $leak = str_contains($body, BuhlerPupilSupplements::FILENAME) || str_contains($body, $uri);

            $rows[$role] = [
                'label' => $label,
                'ui' => $basis,
                'card' => $card,
                'route' => $status,
                'api' => 'N/A; GET /api/v1/courses/'.$this->buhler->slug.'/lessons → HTTP '.$listing->getStatusCode().', файл не упомянут: '.($leak ? 'НЕТ' : 'да'),
                'leak' => $leak,
            ];
        }

        return $rows;
    }

    private function assertMatrix(array $rows, array $expected): void
    {
        $this->assertSame(['guest', 'no_purchase', 'right_purchase', 'foreign_purchase', 'expired', 'revoked', 'unconfirmed', 'manual'], array_keys($rows));

        foreach ($rows as $role => $row) {
            $this->assertSame($expected[$role][1], $row['card'], "Карточка кабинета: $role");
            $this->assertSame($expected[$role][2], $row['route'], "Прямой маршрут: $role");
            $this->assertFalse($row['leak'], "API не называет файл: $role");
        }
    }

    /** Матрица на диск — только по MATERIAL_ACCESS_PARITY_EXPORT_DIR (отчёт H9174), иначе тест ничего не пишет. */
    private function export(string $name, array $rows): void
    {
        $dir = (string) getenv('MATERIAL_ACCESS_PARITY_EXPORT_DIR');
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }

        $md = '| Роль | Интерфейс (карточка кабинета) | Прямой маршрут | API |'."\n".'|---|---|---|---|'."\n";
        foreach ($rows as $row) {
            $md .= sprintf("| %s | %s | %s | HTTP %d | %s |\n", $row['label'], $row['ui'], $row['card'] ? 'показана' : 'скрыта', $row['route'], $row['api']);
        }
        file_put_contents(rtrim($dir, '/\\').'/'.$name.'.md', $md."\n");
    }

    private function acting(?User $user): static
    {
        return $user instanceof User ? $this->actingAs($user) : $this;
    }

    private function uri(): string
    {
        return route('student.lesson.material', [$this->buhler->slug, $this->lesson->id, BuhlerPupilSupplements::FILENAME]);
    }

    private function role(User $user, string $role): void
    {
        $user->groups()->syncWithoutDetaching([$this->group->id]);

        if ($role === 'no_purchase') {
            return;
        }

        $payment = $role === 'manual' ? null : Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id,
            'course_id' => $role === 'foreign_purchase' ? $this->buhler->id : $this->club->id,
            'amount' => 1,
            'tariff' => $role === 'foreign_purchase' ? 'block_7' : 'membership_club_1m',
            'claim_meta' => ['membership_offer' => true],
            'status' => $role === 'unconfirmed' ? 'pending' : 'paid',
        ]));

        if ($role === 'foreign_purchase') {
            return;
        }

        ClubMembership::create([
            'user_id' => $user->id,
            'payment_id' => $payment?->id,
            'tier_code' => MembershipTier::Club,
            'source' => $role === 'manual' ? ClubMembership::SOURCE_MANUAL : ClubMembership::SOURCE_OFFER_PAYMENT,
            'term_months' => 1,
            'grace_days' => 3,
            'starts_at' => now()->subDays(2),
            'ends_at' => $role === 'expired' ? now()->subDay() : now()->addWeek(),
            'grace_until' => now()->addWeeks(2),
            'revoked_at' => $role === 'revoked' ? now()->subMinute() : null,
        ]);
    }

    private function stateGroup(int $id, int $frontier): Group
    {
        $group = Group::unguarded(fn () => Group::create([
            'id' => $id, 'name' => 'Test Buhler '.$id, 'status' => Group::STATUS_ACTIVE,
        ]));
        $this->buhler->groups()->attach($group->id);
        DB::table('buhler_cohort_release_states')->insert([
            'course_id' => $this->buhler->id, 'group_id' => $group->id, 'live_course_id' => $this->buhler->id,
            'live_group_id' => $group->id, 'edition_key' => 'buhler-ru-1923',
            'last_completed_chapter' => $frontier, 'generation' => 1, 'enabled' => true,
            'confirmed_at' => now(), 'evidence_ref' => 'test-fixture', 'actor_id' => User::factory()->create()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $group;
    }

    private function bindFixtureRelease(): void
    {
        $this->app->instance(BuhlerPupilSupplements::class, $this->app->makeWith(BuhlerPupilSupplements::class, [
            'commercialPackageVersion' => null,
            'signatures' => [
                31 => [strlen(self::FIXTURE), hash('sha256', self::FIXTURE)],
                32 => [strlen('FIXTURE_PUPIL_XXXII'), hash('sha256', 'FIXTURE_PUPIL_XXXII')],
            ],
        ]));
    }
}
