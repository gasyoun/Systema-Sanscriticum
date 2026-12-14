<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use App\Support\FlagshipLanding;
use Database\Seeders\BuhlerLessonPagesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Русские страницы занятий Бюлера (XXX, XXXI) в кабинете.
 *
 * Проверяется три вещи, которые легко сломать незаметно:
 *  1. Санитайзер не вырезает вёрстку — таблица вердиктов и inline-стили
 *     должны дожить до `content_html` (мутатор модели их гоняет).
 *  2. Повторный запуск не плодит уроки.
 *  3. Страница реально открывается по кабинетному маршруту и содержит
 *     разбор OVERSTATED — если он пропадёт, студент получит сглаженную
 *     версию, а это ровно то, чего страница не должна делать.
 */
class BuhlerLessonPagesSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.club_membership', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_three_tier_offer', true);
    }

    private function seedCourse(): Course
    {
        return Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG,
            'title' => 'Грамматика по Бюлеру',
            'is_visible' => true,
            'is_active' => true,
        ]);
    }

    private function giveMembership(User $student): void
    {
        $club = Course::factory()->create(['slug' => 'club']);

        Payment::create([
            'user_id' => $student->id,
            'course_id' => $club->id,
            'amount' => 2000,
            'tariff' => 'membership_club_1m',
            'status' => 'paid',
        ]);

        $this->assertTrue(
            ClubMembership::query()
                ->where('user_id', $student->id)
                ->where('tier_code', MembershipTier::Club)
                ->exists(),
        );
    }

    /** @test */
    public function course_slug_matches_the_canonical_flagship_slug(): void
    {
        // Реальный прод-курс — `grammatika` (две m). Рукописная копия с одной
        // m прошла все тесты сидера, потому что фикстура брала тот же slug,
        // а на проде сидер молча не нашёл бы курс. Канонический источник —
        // FlagshipLanding; равенство фиксируем явно.
        $this->assertSame(FlagshipLanding::SMOKE_SLUGS['buhler'], BuhlerLessonPages::COURSE_SLUG);
        $this->assertSame('grammatika-po-biulleru-gr27', BuhlerLessonPages::COURSE_SLUG);
    }

    /** @test */
    public function seeds_two_lesson_pages_with_rich_body(): void
    {
        $course = $this->seedCourse();

        $this->seed(BuhlerLessonPagesSeeder::class);

        $lessons = Lesson::where('course_id', $course->id)->orderBy('block_number')->get();

        $this->assertCount(2, $lessons);
        $this->assertSame(
            ['Урок XXX — Инфинитив и причастие долженствования', 'Урок XXXI — Имена числительные'],
            $lessons->pluck('title')->all()
        );
        $this->assertTrue($lessons->every(fn (Lesson $l) => filled($l->content_html)));
        $this->assertTrue($lessons->every(fn (Lesson $l) => $l->is_published));

        // Материал курса не бесплатный и не preview — иначе он утечёт гостю.
        $this->assertTrue($lessons->every(fn (Lesson $l) => ! $l->is_free && ! $l->is_preview));

        // textbook_lesson — номер занятия Кочергиной, к Бюлеру не относится.
        $this->assertTrue($lessons->every(fn (Lesson $l) => $l->textbook_lesson === null));
    }

    /** @test */
    public function sanitizer_keeps_the_layout_and_the_verdict_table(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);

        $xxx = Lesson::where('course_id', $course->id)
            ->where('title', 'like', 'Урок XXX —%')
            ->firstOrFail();

        $html = (string) $xxx->content_html;

        // Таблица вердиктов пережила allowSafeElements().
        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('HB-234', $html);

        // Inline-вёрстка не вырезана.
        $this->assertStringContainsString('style="', $html);

        // Разбор OVERSTATED на месте — это смысл страницы, а не украшение.
        $this->assertStringContainsString('HB-244', $html);
        $this->assertStringContainsString('OVERSTATED', $html);
        $this->assertStringContainsString('MISLEADING', $html);

        // Ничего опасного не просочилось.
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    /** @test */
    public function all_source_claims_for_both_lessons_are_present(): void
    {
        // 22 клейма из BuhlerLeitfaden_1923/claims.yml для уроков XXX/XXXI.
        // HB-235 и HB-238 долгое время отсутствовали: правила были в прозе,
        // но ссылок на проверенные утверждения студент не видел. Список
        // фиксируем явно, чтобы потеря ID ловилась тестом, а не ревью.
        $expected = [
            'HB-43', 'HB-44', 'HB-45', 'HB-46',
            'HB-234', 'HB-235', 'HB-236', 'HB-237', 'HB-238', 'HB-239',
            'HB-240', 'HB-241', 'HB-242', 'HB-243', 'HB-244', 'HB-245',
            'HB-246', 'HB-247', 'HB-248', 'HB-249', 'HB-250', 'HB-251',
        ];

        $html = implode("\n", array_map(
            fn (array $page): string => $page['html'],
            BuhlerLessonPages::pages(),
        ));

        foreach ($expected as $id) {
            $this->assertStringContainsString($id, $html, $id.' missing from the student pages');
        }
    }

    /** @test */
    public function lesson_xxxi_has_no_overstated_block_but_keeps_its_gaps(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);

        $xxxi = Lesson::where('course_id', $course->id)
            ->where('title', 'like', 'Урок XXXI —%')
            ->firstOrFail();

        $html = (string) $xxxi->content_html;

        $this->assertStringContainsString('HB-247', $html);
        $this->assertStringNotContainsString('OVERSTATED', $html);
        // Лакуна про Зализняка-1975 названа, а не спрятана.
        $this->assertStringContainsString('Чего здесь нет', $html);
        $this->assertStringContainsString('Зализняк-1975', $html);
    }

    /** @test */
    public function seeder_is_idempotent(): void
    {
        $course = $this->seedCourse();

        $this->seed(BuhlerLessonPagesSeeder::class);
        $this->seed(BuhlerLessonPagesSeeder::class);

        $this->assertSame(2, Lesson::where('course_id', $course->id)->count());
    }

    /** @test */
    public function seeder_does_not_create_the_flagship_course(): void
    {
        // Курса нет — сидер молчит и ничего не создаёт.
        $this->seed(BuhlerLessonPagesSeeder::class);

        $this->assertSame(0, Course::where('slug', BuhlerLessonPages::COURSE_SLUG)->count());
        $this->assertSame(0, Lesson::count());
    }

    /** @test */
    public function pages_render_on_the_cabinet_lesson_route(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);

        $lesson = Lesson::where('course_id', $course->id)->firstOrFail();

        // Гейт урока — платежный, админского обхода у него нет: студент должен
        // реально оплатить блок. Оплачиваем тот блок, в котором лежит урок.
        // Конспекты XXX/XXXI сверх этого требуют живую «Шикшу» или «Арий».
        $student = User::factory()->create();
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 4800,
            'tariff' => 'block_'.$lesson->block_number,
            'status' => 'paid',
            'start_block' => $lesson->block_number,
            'end_block' => $lesson->block_number,
        ]);
        $this->giveMembership($student);

        $response = $this->actingAs($student)
            ->get(route('student.lesson', ['slug' => $course->slug, 'lessonId' => $lesson->id]));

        $response->assertOk();
        $response->assertSee('Маршрут чтения', false);
        $response->assertSee('Проверка утверждений учебника', false);
        // Полный текст доехал до страницы — не обрезан санитайзером.
        $response->assertSee('HB-244', false);
        $response->assertSee('Чего здесь нет', false);
    }

    /** @test */
    public function a_student_without_access_does_not_get_the_page(): void
    {
        $course = $this->seedCourse();
        $this->seed(BuhlerLessonPagesSeeder::class);

        $lesson = Lesson::where('course_id', $course->id)->firstOrFail();

        // Урок платный и не preview: посторонний студент уходит на страницу курса.
        $this->actingAs(User::factory()->create())
            ->get(route('student.lesson', ['slug' => $course->slug, 'lessonId' => $lesson->id]))
            ->assertRedirect(route('student.course', $course->slug));
    }
}
