<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;

/**
 * H9129 — практика-матрица доступа к архиву Ария (PR #4837, 14-12-2026).
 *
 * Воспроизводит исходную регрессию «Арий открыл 0 из 52 курсов» и проверяет
 * восемь комбинаций через НАСТОЯЩИЙ маршрут видеопейлоада
 * (student.recording.gate): тир × курс в allowlist × club_included.
 *
 * Ожидания выведены из текущих правил членства (three_tier_offer = ON):
 *  - Арий (Top): явный allowlist — источник правды. Курс из списка открыт
 *    даже off-shelf (club_included = false); курс вне списка закрыт даже
 *    на полке (club_included = true).
 *  - Шикша (Club, младший тир того же предложения): архив записей —
 *    только у Ария, поэтому все четыре клетки закрыты; курс, открытый
 *    allowlist'ом Ария, младшему тиру не наследуется.
 *
 * Прочие права изолированы: у синтетических аккаунтов нет групп матричных
 * курсов, нет оплат обычных курсов и нет грантов на уроки.
 */
final class ArchiveAccessMatrixPracticeTest extends MembershipTestCase
{
    private const EMBED = 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0';

    /** @var list<string> */
    private const ALLOWLISTED_SLUGS = [
        'matrix-allowed-on-shelf',
        'matrix-allowed-off-shelf',
    ];

    /** @var array<string, array{Course, Lesson, Group}> */
    private array $matrixCourses = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'features.membership_three_tier_offer' => true,
            'features.membership_tiered' => true,
            'features.membership_top' => true,
            'features.membership_advanced_features' => true,
            'features.membership_recording_enforce' => true,
            'features.membership_recording_shadow' => false,
            'features.membership_recording_pilot' => false,
            'features.staff_archive_access' => false,
        ]);
        config()->set('membership.top_archive.course_slugs', self::ALLOWLISTED_SLUGS);

        $matrix = [
            'allowed|on_shelf' => ['matrix-allowed-on-shelf', true],
            'allowed|off_shelf' => ['matrix-allowed-off-shelf', false],
            'unlisted|on_shelf' => ['matrix-unlisted-on-shelf', true],
            'unlisted|off_shelf' => ['matrix-unlisted-off-shelf', false],
        ];

        foreach ($matrix as $key => [$slug, $clubIncluded]) {
            $this->matrixCourses[$key] = $this->matrixCourse($slug, $clubIncluded);
        }
    }

    public function test_archive_access_matrix_over_eight_combinations(): void
    {
        // Ожидания зафиксированы ДО запуска запросов — это и есть answer key.
        $expected = [
            'top|allowed|on_shelf' => 'open',
            'top|allowed|off_shelf' => 'open',
            'top|unlisted|on_shelf' => 'denied',
            'top|unlisted|off_shelf' => 'denied',
            'club|allowed|on_shelf' => 'denied',
            'club|allowed|off_shelf' => 'denied',
            'club|unlisted|on_shelf' => 'denied',
            'club|unlisted|off_shelf' => 'denied',
        ];

        $tiers = [
            'top' => MembershipTier::Top,
            'club' => MembershipTier::Club,
        ];

        $observed = [];

        foreach ($tiers as $tierKey => $tier) {
            $user = $this->isolatedMember($tier);

            foreach ($this->matrixCourses as $courseKey => [$course, $lesson]) {
                $rowKey = "{$tierKey}|{$courseKey}";

                $response = $this->actingAs($user)->get(
                    route('student.recording.gate', [$course->slug, $lesson->id, 'youtube'])
                );

                $isOpen = $response->isRedirect(self::EMBED);
                $isDenied = $response->isNotFound();

                $this->assertTrue(
                    $isOpen || $isDenied,
                    "Клетка {$rowKey}: ожидался 302 на embed или 404, получен HTTP {$response->getStatusCode()}"
                );

                $observed[$rowKey] = $isOpen ? 'open' : 'denied';

                $this->assertSame(
                    $expected[$rowKey],
                    $observed[$rowKey],
                    "Клетка {$rowKey}: ожидалось «{$expected[$rowKey]}», наблюдается «{$observed[$rowKey]}»"
                );

                app()->forgetInstance(ClubEntitlement::class);
            }
        }

        $this->assertCount(8, $observed);
        $this->assertSame($expected, $observed, 'Матрица из восьми исходов должна совпасть с ожиданиями');
    }

    /**
     * Синтетический курс матрицы со своей группой и уроком; группа нужна,
     * чтобы видимость по группе не открывала урок случайно.
     *
     * @return array{Course, Lesson, Group}
     */
    private function matrixCourse(string $slug, bool $clubIncluded): array
    {
        $course = Course::factory()->create([
            'slug' => $slug,
            'title' => 'Матрица H9129 — '.$slug,
            'club_included' => $clubIncluded,
            'is_active' => true,
        ]);

        $group = Group::create(['name' => 'Матрица H9129 — '.$slug]);
        $course->groups()->attach($group->id);

        $lesson = Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'block_number' => 1,
            'sort_order' => 1,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ]);

        return [$course, $lesson, $group];
    }

    /** Синтетический аккаунт только с членством своего тира. */
    private function isolatedMember(MembershipTier $tier): User
    {
        $user = User::factory()->create();

        $this->payClub($user, 1, $tier);
        $user = $user->fresh();

        $matrixGroupIds = array_map(
            static fn (array $entry): int => (int) $entry[2]->id,
            array_values($this->matrixCourses)
        );

        $this->assertSame(
            0,
            $user->groups()->whereIn('groups.id', $matrixGroupIds)->count(),
            'У аккаунта не должно быть групп матричных курсов'
        );
        $this->assertSame(
            0,
            Payment::query()
                ->where('user_id', $user->id)
                ->whereNotNull('course_id')
                ->where('course_id', '!=', $this->clubCourse->id)
                ->count(),
            'У аккаунта не должно быть оплат обычных курсов'
        );
        $this->assertSame(
            0,
            LessonAccessGrant::query()->where('user_id', $user->id)->count(),
            'У аккаунта не должно быть грантов на уроки'
        );

        return $user;
    }
}
