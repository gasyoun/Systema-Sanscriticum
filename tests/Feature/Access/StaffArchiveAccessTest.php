<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Http\Controllers\StudentController;
use App\Models\Course;
use App\Models\Group;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Access\LessonGate;
use App\Services\Access\StaffArchiveAccess;
use App\Services\Cabinet\RecordingsCatalog;
use App\Services\Membership\RecordingAccessPolicy;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Доступ персонала ко всему архиву — флаг features.staff_archive_access
 * (STAFF_ARCHIVE_ACCESS, default OFF: прод-инертно, поведение как до правки).
 *
 * Контракт при включённом флаге: super_admin/admin открывает любой активный
 * курс без членства в группе и любой его урок без оплат и грантов — страница
 * курса, плеер, запись, стенограмма, API кабинета, «отметить пройденным»,
 * заметка и сдача ДЗ. Остальные роли (student, teacher, manager, accountant)
 * живут по-прежнему. Выключенные курсы и уроки-сироты закрыты всем.
 *
 * Платёжная правда не меняется: getUserUnlockedTariffs() не узнаёт о флаге
 * (чек-аут на нулевом тарифе не решит, что «доступ уже есть»), строк в
 * payments и lesson_access_grants не появляется.
 */
class StaffArchiveAccessTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSCRIPT_MARKER = 'STAFF_ARCHIVE_TRANSCRIPT_MARKER';

    private const TRANSCRIPT_PATH = 'transcripts/lesson-staff-archive.json';

    private Course $course;

    private Group $groupA;

    private Group $groupB;

    private Lesson $common;

    private Lesson $lessonA;

    private Lesson $lessonB;

    private Lesson $homeworkLesson;

    private Course $groupless;

    private Lesson $grouplessLesson;

    private Course $inactive;

    private Lesson $inactiveLesson;

    private Course $empty;

    private Lesson $orphan;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        Http::fake();
        Storage::fake('local');
        Storage::disk('local')->put(
            self::TRANSCRIPT_PATH,
            json_encode(['text' => self::TRANSCRIPT_MARKER], JSON_THROW_ON_ERROR)
        );

        // Политика членства считает тиры только при membership_tiered
        // (как в RecordingGateTest / RecordingAccessPolicyTest).
        config()->set('features.membership_tiered', true);
        config()->set('features.club_membership', true);

        // Курс из двух потоков + общие уроки.
        $this->course = Course::factory()->create(['title' => 'Санскрит два потока']);
        $this->groupA = Group::create(['name' => 'Поток A '.$this->course->id]);
        $this->groupB = Group::create(['name' => 'Поток B '.$this->course->id]);
        $this->course->groups()->attach([$this->groupA->id, $this->groupB->id]);

        $paid = [
            'course_id' => $this->course->id,
            'block_number' => 1,
            'is_free' => false,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ];
        $this->common = Lesson::factory()->create($paid + ['title' => 'Общий урок', 'group_id' => null]);
        $this->lessonA = Lesson::factory()->create($paid + ['title' => 'Урок потока A', 'group_id' => $this->groupA->id]);
        $this->lessonB = Lesson::factory()->create(
            $paid + ['title' => 'Урок потока B', 'group_id' => $this->groupB->id, 'transcript_file' => self::TRANSCRIPT_PATH]
        );
        // Урок с открытым ДЗ (без записи: автооткрытие ДЗ не откладывает приём).
        $this->homeworkLesson = Lesson::factory()->create([
            'course_id' => $this->course->id,
            'title' => 'Урок с домашним заданием',
            'group_id' => $this->groupB->id,
            'block_number' => 1,
            'is_free' => false,
            'homework_enabled' => true,
            'homework_prompt' => 'Задание',
        ]);

        // Курс вообще без групп (такой на проде — «Ликбез по лингвистике, 1 поток»).
        $this->groupless = Course::factory()->create(['title' => 'Курс без групп']);
        $this->grouplessLesson = Lesson::factory()->create([
            'course_id' => $this->groupless->id,
            'title' => 'Урок курса без групп',
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ]);

        // Выключенный курс (видимость в кабинете) и активный без уроков.
        $this->inactive = Course::factory()->create(['title' => 'Выключенный курс', 'is_active' => false]);
        $this->inactiveLesson = Lesson::factory()->create(['course_id' => $this->inactive->id, 'title' => 'Урок выключенного']);
        $this->empty = Course::factory()->create(['title' => 'Курс без уроков']);

        // Урок-сирота: строка курса удалена (lessons.course_id без FK).
        $this->orphan = Lesson::factory()->create(['course_id' => 424242, 'title' => 'Урок-сирота']);
    }

    private function staffUser(string $role): User
    {
        // Как на проде: роль + легаси-флаг is_admin.
        return User::factory()->create(['role' => $role, 'is_admin' => true]);
    }

    private function enableFlag(): void
    {
        config()->set('features.staff_archive_access', true);
    }

    /** @test */
    public function flag_is_off_by_default_and_admin_stays_out(): void
    {
        config()->set('features.staff_archive_access', false);
        $admin = $this->staffUser(Roles::ADMIN);

        $this->assertFalse(StaffArchiveAccess::allows($admin));
        $this->assertNull(StaffArchiveAccess::lessonKeys($admin));

        $this->actingAs($admin)->get(route('student.course', $this->course->slug))->assertNotFound();
        $this->actingAs($admin)->get(route('student.course', $this->groupless->slug))->assertNotFound();
        $this->assertFalse(app(LessonGate::class)->canWatch($admin, $this->lessonB->fresh()));
        $this->assertFalse($this->lessonB->isVisibleToGroupsOf($admin->fresh()));

        $owned = $this->course->lessons()->forUserGroups($admin)->pluck('id')->all();
        $this->assertNotContains($this->lessonB->id, $owned, 'Без флага урок чужой группы персоналу не виден.');
    }

    /** @test */
    public function super_admin_and_admin_open_courses_without_membership(): void
    {
        $this->enableFlag();

        foreach ([Roles::SUPER_ADMIN, Roles::ADMIN] as $role) {
            $staff = $this->staffUser($role);

            $this->assertTrue(StaffArchiveAccess::allows($staff));
            $this->assertSame(['full'], StaffArchiveAccess::lessonKeys($staff));

            $expected = [
                [$this->course, ['Общий урок', 'Урок потока A', 'Урок потока B']],
                [$this->groupless, ['Урок курса без групп']],
            ];

            foreach ($expected as [$course, $titles]) {
                $response = $this->actingAs($staff)->get(route('student.course', $course->slug))->assertOk();
                foreach ($titles as $title) {
                    $response->assertSee($title, false);
                }
                $response->assertDontSee('🔒', false);
            }
        }
    }

    /** @test */
    public function staff_opens_lessons_of_any_group_and_gated_assets(): void
    {
        $this->enableFlag();
        $admin = $this->staffUser(Roles::ADMIN)->fresh();

        $this->assertTrue($this->lessonB->isVisibleToGroupsOf($admin));
        $this->assertSame(
            4,
            $this->course->lessons()->forUserGroups($admin)->count(),
            'Персонал видит уроки всех групп курса.'
        );
        $this->assertTrue(app(LessonGate::class)->canWatch($admin, $this->lessonB->fresh()));
        $this->assertTrue(app(LessonGate::class)->canWatch($admin, $this->grouplessLesson->fresh()));

        $this->actingAs($admin)->get(route('student.lesson', [$this->course->slug, $this->lessonB->id]))
            ->assertOk()
            ->assertSee('Урок потока B', false);
        $this->actingAs($admin)->get(route('student.lesson', [$this->groupless->slug, $this->grouplessLesson->id]))
            ->assertOk()
            ->assertSee('Урок курса без групп', false);

        // Стенограмма и ворота записи — тем же гейтом.
        $transcript = $this->actingAs($admin)->get(route('student.lesson.transcript', [$this->course->slug, $this->lessonB->id]));
        $transcript->assertOk();
        $this->assertStringContainsString(self::TRANSCRIPT_MARKER, $transcript->streamedContent());
        $this->actingAs($admin)
            ->get(route('student.recording.gate', [$this->course->slug, $this->lessonB->id, 'youtube']))
            ->assertRedirect();
    }

    /** @test */
    public function recording_policy_lets_staff_through_even_when_enforced(): void
    {
        $this->enableFlag();
        config()->set('features.membership_recording_enforce', true);
        $admin = $this->staffUser(Roles::ADMIN);

        $decision = app(RecordingAccessPolicy::class)->decide($admin, $this->course, $this->lessonB, false, 'web_recording');

        $this->assertTrue($decision->allowed);
        $this->assertTrue($decision->wouldAllow);
        $this->assertNull($decision->notice());

        // Контроль: без прав на архив режим full закрывает запись тому, кто не покупал.
        config()->set('features.staff_archive_access', false);
        $blocked = app(RecordingAccessPolicy::class)->decide($admin, $this->course, $this->lessonB, false, 'web_recording');
        $this->assertFalse($blocked->allowed);
    }

    /** @test */
    public function cabinet_and_library_list_all_active_courses_with_lessons(): void
    {
        $this->enableFlag();
        $admin = $this->staffUser(Roles::ADMIN);

        $this->actingAs($admin)->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Санскрит два потока', false)
            ->assertSee('Курс без групп', false)
            ->assertDontSee('Выключенный курс', false);

        $catalog = app(RecordingsCatalog::class)->forUser($admin->fresh());
        $listed = $catalog['shelves'][RecordingsCatalog::SHELF_OWNED]
            ->pluck('course.id')->all();

        $this->assertEqualsCanonicalizing([$this->course->id, $this->groupless->id], $listed);
    }

    /** @test */
    public function api_unlocks_lessons_for_staff(): void
    {
        $this->enableFlag();
        Sanctum::actingAs($this->staffUser(Roles::SUPER_ADMIN));

        $lessons = $this->getJson(route('api.courses.lessons', $this->course->slug))
            ->assertOk()
            ->json('lessons');

        $this->assertCount(4, $lessons);
        foreach ($lessons as $lesson) {
            $this->assertFalse($lesson['locked'], 'Урок '.$lesson['id'].' закрыт для персонала.');
            $this->assertFalse($lesson['recording_locked'], 'Запись урока '.$lesson['id'].' закрыта для персонала.');
        }

        $courseIds = collect(
            $this->getJson(route('api.courses'))->assertOk()->json('courses')
        )->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->course->id, $this->groupless->id], $courseIds);
    }

    /** @test */
    public function staff_can_complete_lesson_save_note_and_submit_homework(): void
    {
        $this->enableFlag();
        $admin = $this->staffUser(Roles::ADMIN);

        $this->actingAs($admin)
            ->post(route('student.lesson.complete', [$this->course->slug, $this->lessonB->id]))
            ->assertRedirect();
        $this->assertTrue($admin->fresh()->completedLessons()->where('lesson_id', $this->lessonB->id)->exists());

        $this->actingAs($admin)
            ->post(route('student.lesson.note', [$this->course->slug, $this->lessonB->id]), ['notes' => 'Проверка персоналом'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('student.homework.store', [$this->course->slug, $this->homeworkLesson->id]), ['action' => 'submit', 'body' => 'Сдача персоналом'])
            ->assertRedirect();
        $this->assertNotNull(
            HomeworkSubmission::where('user_id', $admin->id)->where('lesson_id', $this->homeworkLesson->id)->first()
        );
    }

    /** @test */
    public function other_roles_keep_their_rules(): void
    {
        $this->enableFlag();

        foreach ([null, Roles::TEACHER, Roles::MANAGER, Roles::ACCOUNTANT] as $role) {
            $user = User::factory()->create(array_filter(['role' => $role]));
            $label = $role ?? 'student';

            $this->assertFalse(StaffArchiveAccess::allows($user), $label);
            $this->assertNull(StaffArchiveAccess::lessonKeys($user), $label);

            $this->actingAs($user)->get(route('student.course', $this->course->slug))->assertNotFound();
            $this->assertFalse(app(LessonGate::class)->canWatch($user, $this->lessonB->fresh()), $label);

            $this->actingAs($user)
                ->post(route('student.lesson.complete', [$this->course->slug, $this->lessonB->id]))
                ->assertForbidden();
        }
    }

    /** @test */
    public function inactive_courses_and_orphan_lessons_stay_closed(): void
    {
        $this->enableFlag();
        $admin = $this->staffUser(Roles::SUPER_ADMIN);

        // Выключенный курс закрыт тем же правилом, что и остальным: страница 404, в списках его нет.
        $this->actingAs($admin)->get(route('student.course', $this->inactive->slug))->assertNotFound();
        $catalog = app(RecordingsCatalog::class)->forUser($admin->fresh());
        $listed = $catalog['shelves'][RecordingsCatalog::SHELF_OWNED]->pluck('course.id')->all();
        $this->assertNotContains($this->inactive->id, $listed);

        // Урок без курса не открывается никому.
        $this->assertFalse(app(LessonGate::class)->canWatch($admin, $this->orphan->fresh()));
        $this->actingAs($admin)
            ->get(route('student.lesson.transcript', ['bezymyannyi-kurs', $this->orphan->id]))
            ->assertNotFound();
    }

    /** @test */
    public function payment_truth_is_untouched(): void
    {
        $this->enableFlag();
        $admin = $this->staffUser(Roles::ADMIN);

        $this->actingAs($admin)->get(route('student.course', $this->course->slug))->assertOk();
        $this->actingAs($admin)->get(route('student.lesson', [$this->course->slug, $this->lessonB->id]))->assertOk();

        $this->assertSame(
            [],
            StudentController::getUserUnlockedTariffs($admin->id, $this->course->slug),
            'Флаг не пишет оплат: чекаут и финансы не считают персонал покупателем.'
        );
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('lesson_access_grants', 0);
        $this->assertDatabaseCount('membership_access_verdicts', 0);
    }
}
