<?php

declare(strict_types=1);

namespace Tests\Feature\Knowledge;

use App\Enums\MembershipTier;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\ClubMembership;
use App\Models\Consent;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAiEvent;
use App\Models\User;
use App\Services\Consent\ConsentRecorder;
use App\Services\Knowledge\LessonAiService;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * ИИ-помощник на странице занятия (features.lesson_ai).
 *
 * Пины контура: флаг ВЫКЛ — 404 и вкладки нет; без доступа к уроку — 404;
 * генерация ходит ТОЛЬКО на локальный узел (рулинг #1633), OpenRouter не
 * трогается; сырой HTML модели в ответ не попадает; окно узла. Лимит при
 * включённом флаге: подписчикам уровня Club и выше — дневной, остальным —
 * три пробных запроса один раз за аккаунт (решение Ивана 08-12-2026).
 */
class LessonAiTest extends TestCase
{
    use RefreshDatabase;

    private const NODE = 'http://gpu-node.test:11434';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-11-21 12:00:00', 'Europe/Moscow'));

        config([
            'features.lesson_ai' => true,
            'knowledge.generation_base_url' => self::NODE,
            'knowledge.tunnel_hours' => '09:30-20:30',
            'services.openrouter.api_key' => 'must-not-be-used',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_flag_off_hides_tab_and_routes(): void
    {
        config(['features.lesson_ai' => false]);
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertDontSee('data-testid="lesson-ai-tab"', false);

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'summary'])
            ->assertNotFound();
    }

    public function test_flag_off_still_opens_assistant_for_super_admin_only(): void
    {
        config(['features.lesson_ai' => false]);
        $this->fakeNode('Ответ для суперадмина [00:41].');
        [$course, $lesson, $student] = $this->openLesson();
        $admin = $this->studentInGroupOf($course);
        $admin->forceFill(['role' => Roles::SUPER_ADMIN])->save();

        $this->actingAs($admin)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('data-testid="lesson-ai-tab"', false);

        $this->actingAs($admin)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('status', 'done');

        // Обычный студент того же урока при выключенном флаге — ни вкладки, ни ручки.
        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertDontSee('data-testid="lesson-ai-tab"', false);
        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertNotFound();
    }

    public function test_flag_off_opens_assistant_for_assigned_ai_tester(): void
    {
        config(['features.lesson_ai' => false]);
        $this->fakeNode('Ответ тестировщику [00:41].');
        [$course, $lesson, $student] = $this->openLesson();
        $tester = $this->studentInGroupOf($course);
        $tester->forceFill(['lesson_ai_tester' => true])->save();

        $this->actingAs($tester)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('data-testid="lesson-ai-tab"', false);
        $this->actingAs($tester)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('left', 19)
            // Обкатка: у тестировщика полный дневной лимит, платного гейта нет.
            ->assertJsonPath('trial', false);

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertNotFound();
    }

    public function test_super_admin_assigns_and_removes_ai_testers_in_bulk(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $students = User::factory()->count(2)->create();
        $super = User::factory()->create(['role' => Roles::SUPER_ADMIN, 'is_admin' => true]);

        Livewire::actingAs($super)->test(ListUsers::class)
            ->callTableBulkAction('lessonAiTesterOn', $students->modelKeys())
            ->assertNotified('Тестировщики ИИ назначены');
        $this->assertSame(2, User::query()->where('lesson_ai_tester', true)->count());

        Livewire::actingAs($super)->test(ListUsers::class)
            ->callTableBulkAction('lessonAiTesterOff', [$students->first()->getKey()]);
        $this->assertSame([$students->last()->id], User::query()->where('lesson_ai_tester', true)->pluck('id')->all());

        // Обычный админ этих действий не видит.
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        Livewire::actingAs($admin)->test(ListUsers::class)
            ->assertTableBulkActionHidden('lessonAiTesterOn');
    }

    public function test_flag_on_shows_tab_on_lesson_page(): void
    {
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('data-testid="lesson-ai-tab"', false)
            ->assertSee('Спроси Сократа')
            ->assertSee('js/lesson-ai.js', false);
    }

    public function test_student_without_access_gets_404_and_model_is_not_called(): void
    {
        Http::fake();
        $course = Course::factory()->create();
        $lesson = $this->lessonWithTranscript($course, free: false);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'summary'])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_summary_goes_to_local_node_only_and_is_cached_for_the_lesson(): void
    {
        $this->fakeNode("## Кратко\nЗанятие о сандхи.\n\n## Оглавление\n- [00:41] Сандхи гласных");
        [$course, $lesson, $student] = $this->openLesson();

        $res = $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'summary'])
            ->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('task', 'summary');

        $this->assertStringContainsString('data-ts="41"', $res->json('html'), 'таймкод стал кнопкой перехода');
        Http::assertSent(fn (HttpRequest $r): bool => str_starts_with($r->url(), self::NODE));
        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'openrouter'));
        Http::assertSentCount(1);

        // Второй студент получает тот же пересказ из кэша занятия — без модели.
        $other = $this->studentInGroupOf($course);
        $this->actingAs($other)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'summary'])
            ->assertOk()
            ->assertJsonPath('cached', true);
        Http::assertSentCount(1);
    }

    public function test_quiz_parses_json_answer(): void
    {
        $this->fakeNode('```json
{"questions":[{"q":"Что такое сандхи?","a":"Слияние звуков на стыке слов.","t":"00:41"},{"q":"Без таймкода","a":"Ответ.","t":"потом"}]}
```');
        [$course, $lesson, $student] = $this->openLesson();

        $res = $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'quiz'])
            ->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonCount(2, 'questions')
            ->assertJsonPath('questions.0.q', 'Что такое сандхи?');

        $this->assertStringContainsString('data-ts="41"', $res->json('questions.0.a_html'));
        $this->assertStringNotContainsString('потом', $res->json('questions.1.a_html'), 'кривой таймкод отброшен');
    }

    public function test_raw_html_from_model_is_stripped(): void
    {
        $this->fakeNode('Объяснение <script>alert(1)</script> и <img src=x onerror=alert(2)> [01:02]');
        [$course, $lesson, $student] = $this->openLesson();

        $html = $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи висарги'])
            ->assertOk()
            ->json('html');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringContainsString('data-ts="62"', $html);
    }

    public function test_single_word_is_explained_as_a_term_with_lesson_context(): void
    {
        $this->fakeNode('Сандхи — слияние звуков.');
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk();

        // Одно слово — термин в кавычках + место из стенограммы, а не голый «Фрагмент: сандхи»
        // (модель отвечала «выделите текст на санскрите»).
        Http::assertSent(function (HttpRequest $r): bool {
            $user = (string) ($r->data()['messages'][1]['content'] ?? '');

            return str_contains($user, 'выражение «сандхи»') && str_contains($user, '[00:41]');
        });
    }

    public function test_outline_needs_notes(): void
    {
        Http::fake();
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'outline', 'notes' => 'мало'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'few-notes');

        Http::assertNothingSent();
    }

    public function test_ask_without_matching_fragment_reports_not_found(): void
    {
        Http::fake();
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'ask', 'question' => 'расписание футбольного чемпионата'])
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('error', 'not-found');

        Http::assertNothingSent();
    }

    public function test_ask_sends_only_matching_fragments_of_this_lesson(): void
    {
        $this->fakeNode('Сандхи — слияние звуков [00:41].');
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'ask', 'question' => 'что такое сандхи гласных'])
            ->assertOk()
            ->assertJsonPath('status', 'done');

        Http::assertSent(function (HttpRequest $r): bool {
            $user = (string) ($r->data()['messages'][1]['content'] ?? '');

            return str_contains($user, 'сандхи') && str_contains($user, '[00:41]');
        });
    }

    public function test_node_down_reports_offline(): void
    {
        Http::fake([self::NODE.'/*' => Http::response('', 502)]);
        [$course, $lesson, $student] = $this->openLesson();
        $url = route('student.lesson.ai', [$course->slug, $lesson->id]);

        // Модель ничего не дала — запрос не списан ни из пробных, ни из дневных.
        $this->actingAs($student)
            ->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('error', 'offline')
            ->assertJsonPath('trial', true)
            ->assertJsonPath('left', 3);
        $this->assertSame(0, (int) $student->fresh()->lesson_ai_trial_used);

        $member = $this->studentInGroupOf($course);
        $this->grantMembership($member, MembershipTier::Club);
        $this->actingAs($member)
            ->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('error', 'offline')
            ->assertJsonPath('trial', false)
            ->assertJsonPath('left', 20);
    }

    public function test_outside_node_hours_answers_asleep_without_calling_model(): void
    {
        Http::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-21 23:00:00', 'Europe/Moscow'));
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertStatus(503)
            ->assertJsonPath('error', 'asleep')
            ->assertJsonPath('hours', '09:30-20:30');

        Http::assertNothingSent();
    }

    public function test_member_daily_limit_is_20_with_counter_on_page_and_in_answers(): void
    {
        $this->assertSame(20, app(LessonAiService::class)->dailyLimit(), 'по умолчанию 20 запросов в сутки');

        $this->fakeNode('Ответ.');
        [$course, $lesson, $student] = $this->openLesson();
        $this->grantMembership($student, MembershipTier::Club);
        $url = route('student.lesson.ai', [$course->slug, $lesson->id]);

        $this->actingAs($student)->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('quotaLeft: 20', false)
            ->assertSee('trial: false', false)
            // Ссылки на витрину у подписчика нет.
            ->assertSee("upgradeUrl: ''", false)
            ->assertSee('data-testid="lesson-ai-quota"', false);

        $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('left', 19)
            ->assertJsonPath('limit', 20)
            ->assertJsonPath('trial', false);

        config(['knowledge.lesson_ai.daily_limit' => 2]);
        $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('left', 0);
        $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertStatus(429)
            ->assertJsonPath('error', 'limit')
            ->assertJsonPath('left', 0);

        // Новые сутки — лимит снова полный.
        Carbon::setTestNow(Carbon::parse('2026-11-22 12:00:00', 'Europe/Moscow'));
        $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('left', 1);
    }

    public function test_cached_summary_and_prechecks_do_not_spend_quota(): void
    {
        $this->fakeNode('## Кратко
О сандхи.');
        [$course, $lesson, $student] = $this->openLesson();
        $this->grantMembership($student, MembershipTier::Club);
        $url = route('student.lesson.ai', [$course->slug, $lesson->id]);

        $this->actingAs($student)->postJson($url, ['task' => 'summary'])->assertJsonPath('left', 19);
        $this->actingAs($student)->postJson($url, ['task' => 'summary'])
            ->assertJsonPath('cached', true)
            ->assertJsonPath('left', 19);
        $this->actingAs($student)->postJson($url, ['task' => 'outline', 'notes' => 'мало'])->assertStatus(422);

        $this->assertSame(19, app(LessonAiService::class)->quotaLeft($student));
    }

    public function test_student_without_subscription_gets_three_trial_requests_once(): void
    {
        $this->assertSame(3, app(LessonAiService::class)->trialTotal(), '3 пробных запроса на аккаунт');

        $this->fakeNode('Ответ.');
        config(['features.club_membership' => true]); // ссылка на витрину — при живом клубном контуре
        [$course, $lesson, $student] = $this->openLesson();
        $url = route('student.lesson.ai', [$course->slug, $lesson->id]);

        $this->actingAs($student)->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('quotaLeft: 3', false)
            ->assertSee('trial: true', false)
            ->assertSee('Оформить подписку')
            ->assertSee(Js::from(route('membership.landing'))->toHtml(), false);

        foreach ([2, 1, 0] as $left) {
            $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
                ->assertOk()
                ->assertJsonPath('left', $left)
                ->assertJsonPath('limit', 3)
                ->assertJsonPath('trial', true);
        }
        $this->assertSame(3, (int) $student->fresh()->lesson_ai_trial_used);

        $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertStatus(429)
            ->assertJsonPath('error', 'limit')
            ->assertJsonPath('left', 0)
            ->assertJsonPath('trial', true);

        // Пробные выдаются один раз: новые сутки ничего не возвращают.
        Carbon::setTestNow(Carbon::parse('2026-11-22 12:00:00', 'Europe/Moscow'));
        $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
            ->assertStatus(429)
            ->assertJsonPath('error', 'limit');

        // Готовый пересказ занятия остаётся бесплатным и после исчерпания пробных.
        $this->fakeNode('## Кратко
О сандхи.');
        $this->actingAs($this->studentInGroupOf($course))->postJson($url, ['task' => 'summary'])
            ->assertJsonPath('status', 'done')
            ->assertJsonMissingPath('cached');
        $this->actingAs($student)->postJson($url, ['task' => 'summary'])
            ->assertOk()
            ->assertJsonPath('cached', true)
            ->assertJsonPath('left', 0);
    }

    public function test_trial_is_spent_only_by_a_successful_model_call(): void
    {
        Http::fake();
        [$course, $lesson, $student] = $this->openLesson();
        $url = route('student.lesson.ai', [$course->slug, $lesson->id]);

        // Отказ валидации — ещё не запрос к модели.
        $this->actingAs($student)->postJson($url, ['task' => 'outline', 'notes' => 'мало'])->assertStatus(422);
        $this->assertSame(0, (int) $student->fresh()->lesson_ai_trial_used);

        // Модель ничего не дала (в стенограмме нет ответа) — запрос возвращается.
        $this->actingAs($student)->postJson($url, ['task' => 'ask', 'question' => 'расписание футбольного чемпионата'])
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('error', 'not-found')
            ->assertJsonPath('left', 3);
        $this->assertSame(0, (int) $student->fresh()->lesson_ai_trial_used);
    }

    public function test_trial_counter_is_read_from_the_database_not_from_memory(): void
    {
        // Устаревшая копия в памяти не открывает лишний пробный: списывает база.
        $this->fakeNode('Ответ.');
        [$course, $lesson, $student] = $this->openLesson();
        User::query()->whereKey($student->id)->update(['lesson_ai_trial_used' => 3]);

        $this->actingAs($student)->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertStatus(429)
            ->assertJsonPath('error', 'limit')
            ->assertJsonPath('trial', true)
            ->assertJsonPath('left', 0);
        Http::assertNothingSent();
        $this->assertSame(3, (int) $student->fresh()->lesson_ai_trial_used);
    }

    public function test_subscription_level_decides_between_trial_and_daily_limit(): void
    {
        config(['knowledge.lesson_ai.daily_limit' => 5]);
        $this->fakeNode('Ответ.');
        [$course, $lesson] = $this->openLesson();
        $url = route('student.lesson.ai', [$course->slug, $lesson->id]);

        // Free и Basic ₽1 000 — не подписка на ИИ: пробные, как у всех.
        foreach ([MembershipTier::Free, MembershipTier::Basic] as $tier) {
            $student = $this->studentInGroupOf($course);
            $this->grantMembership($student, $tier);

            $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
                ->assertOk()
                ->assertJsonPath('trial', true)
                ->assertJsonPath('limit', 3);
        }

        // Club ₽2 000 и выше — полный дневной лимит (стандарт апгрейда агента кабинета).
        foreach ([MembershipTier::Club, MembershipTier::Top, MembershipTier::Standard, MembershipTier::Professional] as $tier) {
            $student = $this->studentInGroupOf($course);
            $this->grantMembership($student, $tier);

            $this->actingAs($student)->postJson($url, ['task' => 'explain', 'text' => 'сандхи'])
                ->assertOk()
                ->assertJsonPath('trial', false)
                ->assertJsonPath('limit', 5)
                ->assertJsonPath('left', 4);
        }
    }

    public function test_expired_subscription_brings_student_back_to_trial(): void
    {
        $this->fakeNode('Ответ.');
        [$course, $lesson, $student] = $this->openLesson();
        // Период и трёхдневный грейс позади.
        $this->grantMembership($student, MembershipTier::Club, now()->subDays(10));

        $this->actingAs($student)->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('trial', true)
            ->assertJsonPath('limit', 3);
    }

    public function test_super_admin_keeps_daily_limit_at_release(): void
    {
        $this->fakeNode('Ответ.');
        [$course, $lesson] = $this->openLesson();
        $admin = $this->studentInGroupOf($course);
        $admin->forceFill(['role' => Roles::SUPER_ADMIN])->save();

        $this->actingAs($admin)->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('trial', false)
            ->assertJsonPath('limit', 20)
            ->assertJsonPath('left', 19);
    }

    public function test_poll_token_is_bound_to_its_owner(): void
    {
        config(['queue.default' => 'null']); // джоба «висит» — токен в pending
        [$course, $lesson, $student] = $this->openLesson();

        $token = $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertStatus(202)
            ->json('token');

        $this->actingAs($student)
            ->getJson(route('student.lesson.ai.poll', [$course->slug, $lesson->id, $token]))
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonMissingPath('user_id');

        $other = $this->studentInGroupOf($course);
        $this->actingAs($other)
            ->getJson(route('student.lesson.ai.poll', [$course->slug, $lesson->id, $token]))
            ->assertNotFound();
    }

    public function test_long_transcript_is_summarised_by_parts(): void
    {
        config(['knowledge.lesson_ai.part_chars' => 2000]);
        $this->fakeNode('- [00:41] тезис');
        [$course, $lesson, $student] = $this->openLesson(words: 900);

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'summary'])
            ->assertOk()
            ->assertJsonPath('status', 'done');

        $parts = app(LessonAiService::class)->digest($lesson->refresh())['parts'];
        $this->assertGreaterThan(1, $parts);
        Http::assertSentCount($parts + 1); // по вызову на часть + сборка пересказа
    }

    // ---------------------------------------------------------------------

    /** Действующий период членства — та же строка, что ставит оплата тарифа. */
    private function grantMembership(User $user, MembershipTier $tier, ?Carbon $endsAt = null): ClubMembership
    {
        config([
            'features.club_membership' => true,
            'features.membership_tiered' => true,
        ]);

        $endsAt ??= now()->addMonth();

        return ClubMembership::create([
            'user_id' => $user->id,
            'payment_id' => null,
            'tier_code' => $tier,
            'term_months' => 1,
            'starts_at' => $endsAt->copy()->subMonth(),
            'ends_at' => $endsAt,
            'grace_until' => $endsAt->copy()->addDays(3),
            'grace_days' => 3,
            'source' => $tier === MembershipTier::Free
                ? ClubMembership::SOURCE_GUEST_REGISTER
                : ClubMembership::SOURCE_MANUAL,
        ]);
    }

    private function fakeNode(string $answer): void
    {
        Http::fake([self::NODE.'/*' => Http::response([
            'model' => 'qwen3:14b',
            'choices' => [['message' => ['content' => $answer]]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ])]);
    }

    /** @return array{0: Course, 1: Lesson, 2: User} */
    private function openLesson(int $words = 0): array
    {
        $course = Course::factory()->create();
        $lesson = $this->lessonWithTranscript($course, free: true, words: $words);

        return [$course, $lesson, $this->studentInGroupOf($course)];
    }

    private function lessonWithTranscript(Course $course, bool $free, int $words = 0): Lesson
    {
        $lesson = Lesson::factory()->for($course)->create([
            'block_number' => 1,
            'block_half' => null,
            'group_id' => null,
            'is_free' => $free,
            'is_preview' => false,
            'is_published' => true,
        ]);

        $text = 'Сегодня разбираем сандхи гласных и висарги.';
        if ($words > 0) {
            $text .= str_repeat(' Повторяем правило слияния звуков на стыке слов.', intdiv($words, 7));
        }
        $path = 'transcripts/lesson-'.$lesson->id.'.json';
        Storage::disk('local')->put($path, json_encode($this->deepgram($text), JSON_UNESCAPED_UNICODE));
        $lesson->forceFill(['transcript_file' => $path])->save();

        return $lesson->refresh();
    }

    private function studentInGroupOf(Course $course): User
    {
        $group = Group::firstOrCreate(['name' => 'Группа '.$course->id]);
        $course->groups()->syncWithoutDetaching([$group->id]);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        return $student->refresh();
    }

    /** Минимальный ответ Deepgram: слова со временем, предложения закрыты точкой. */
    private function deepgram(string $text): array
    {
        $words = [];
        $start = 41.0;
        foreach (explode(' ', $text) as $word) {
            $words[] = ['word' => $word, 'punctuated_word' => $word, 'start' => $start, 'end' => $start + 0.4];
            $start += 0.5;
        }

        return ['results' => ['channels' => [['alternatives' => [['words' => $words]]]]]];
    }

    public function test_logs_question_and_answer_for_consenting_tester(): void
    {
        $this->fakeNode('Сандхи — слияние звуков на стыке слов [00:41].');
        [$course, $lesson, $student] = $this->openLesson();

        $tester = $this->studentInGroupOf($course);
        $tester->forceFill(['lesson_ai_tester' => true])->save();
        app(ConsentRecorder::class)
            ->given(Consent::TYPE_AI_TEST, 'test', null, $tester);

        $this->actingAs($tester)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('status', 'done');

        $event = LessonAiEvent::query()->sole();
        $this->assertSame($tester->id, $event->user_id);
        $this->assertSame($lesson->id, $event->lesson_id);
        $this->assertSame('explain', $event->task);
        $this->assertSame('сандхи', $event->selection);
        $this->assertStringContainsString('Сандхи', (string) $event->answer_md);
    }

    public function test_logs_counters_without_text_for_non_consenting_student(): void
    {
        $this->fakeNode('Ответ без согласия [00:41].');
        [$course, $lesson, $student] = $this->openLesson();

        $this->actingAs($student)
            ->postJson(route('student.lesson.ai', [$course->slug, $lesson->id]), ['task' => 'explain', 'text' => 'сандхи'])
            ->assertOk()
            ->assertJsonPath('status', 'done');

        $event = LessonAiEvent::query()->sole();
        $this->assertSame('explain', $event->task);
        $this->assertNull($event->question);
        $this->assertNull($event->selection);
        $this->assertNull($event->answer_md);
    }
}
