<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\TeacherAnalytics as TeacherAnalyticsPage;
use App\Filament\Widgets\DisciplineByGroupWidget;
use App\Jobs\TrackLessonViewJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonView;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Models\WebinarAttendance;
use App\Services\TeacherAnalytics;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function recordView(int $userId, Lesson $lesson, Course $course, bool $completed, ?string $firstOpened = null): void
    {
        LessonView::create([
            'user_id' => $userId,
            'lesson_id' => $lesson->id,
            'course_id' => $course->id,
            'first_opened_at' => $firstOpened ?? now(),
            'last_opened_at' => now(),
            'open_count' => 1,
            'is_completed' => false,
        ]);
        if ($completed) {
            User::findOrFail($userId)->completedLessons()->attach($lesson->id, ['is_completed' => true]);
        }
    }

    /** @test */
    public function course_ids_are_scoped_to_the_teacher(): void
    {
        $teacherA = Teacher::create(['name' => 'A', 'email' => 'a@example.test']);
        $teacherB = Teacher::create(['name' => 'B', 'email' => 'b@example.test']);
        $courseA = Course::factory()->create(['teacher_id' => $teacherA->id]);
        $courseB = Course::factory()->create(['teacher_id' => $teacherB->id]);

        $ids = TeacherAnalytics::for($teacherA->id)->courseIds();

        $this->assertTrue($ids->contains($courseA->id));
        $this->assertFalse($ids->contains($courseB->id));
    }

    /** @test */
    public function funnel_and_progress_use_completion_pivot_for_viewed_lessons(): void
    {
        $teacher = Teacher::create(['name' => 'T', 'email' => 't@example.test']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $lessons = Lesson::factory()->count(4)->for($course)->create();
        $s1 = User::factory()->create();
        $s2 = User::factory()->create();

        // s1: открыл 2 урока, оба пройдены (50% из 4).
        $this->recordView($s1->id, $lessons[0], $course, true);
        $this->recordView($s1->id, $lessons[1], $course, true);
        // s2: открыл 1 урок, не пройден (0%).
        $this->recordView($s2->id, $lessons[0], $course, false);

        $analytics = TeacherAnalytics::for($teacher->id);

        $funnel = $analytics->funnel();
        $this->assertSame(2, $funnel['opened']);          // оба студента открыли
        $this->assertSame(1, $funnel['completed_any']);   // только s1 что-то прошёл
        $this->assertSame(4, $funnel['lessons_total']);
        $this->assertSame(2, $funnel['views_completed']);

        $progress = $analytics->studentProgress();
        // Сортировка по проценту: s2 (0%) сверху, s1 (50%) ниже.
        $this->assertSame($s2->id, $progress->first()['user_id']);
        $this->assertSame(0, $progress->first()['percent']);
        $s1row = $progress->firstWhere('user_id', $s1->id);
        $this->assertSame(50, $s1row['percent']);
        $this->assertSame(2, $s1row['completed']);
    }

    public function test_teacher_progress_is_shown_per_started_course(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();

        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'stats-teacher@example.test']);
        $courseA = Course::factory()->create(['title' => 'Тестовый курс А', 'teacher_id' => $teacher->id]);
        $courseB = Course::factory()->create(['title' => 'Тестовый курс Б', 'teacher_id' => $teacher->id]);
        $lessonsA = Lesson::factory()->count(2)->for($courseA)->create();
        $lessonsB = Lesson::factory()->count(4)->for($courseB)->create();
        $alice = User::factory()->create(['name' => 'Тестовая Алиса']);
        $boris = User::factory()->create(['name' => 'Тестовый Борис']);

        $this->recordView($alice->id, $lessonsA[0], $courseA, true);
        $this->recordView($alice->id, $lessonsA[1], $courseA, true);
        $this->recordView($boris->id, $lessonsA[0], $courseA, false);
        $this->recordView($boris->id, $lessonsB[0], $courseB, true);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(TeacherAnalyticsPage::getUrl())->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $counts = array_filter($queries, static function (array $query): bool {
            $sql = strtolower(str_replace(['"', chr(96)], '', $query['query']));

            return str_starts_with($sql, 'select count(') && str_contains($sql, ' from lesson_views where ');
        });
        $this->assertCount(1, $counts, json_encode(array_column($counts, 'query')));

        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        foreach ([
            'Студентов начали' => '2',
            'Прошли ≥1 урок' => '2',
            'Уроков в курсах' => '6',
            'Прохождений уроков' => '3',
        ] as $label => $value) {
            $node = $xpath->query('//div[normalize-space(.)="'.$label.'"]/following-sibling::div[1]');
            $this->assertCount(1, $node);
            $this->assertSame($value, trim($node->item(0)->textContent));
        }
        $rows = [];
        foreach ($xpath->query('//table[thead//th[normalize-space(.)="Прогресс"]]//tbody/tr') as $row) {
            $rows[] = array_map(
                fn ($cell): string => trim($cell->textContent),
                iterator_to_array($xpath->query('./td[position() <= 4]', $row)),
            );
        }

        $this->assertSame([
            ['Тестовый Борис', 'Тестовый курс А', '0%', '0 / 2'],
            ['Тестовый Борис', 'Тестовый курс Б', '25%', '1 / 4'],
            ['Тестовая Алиса', 'Тестовый курс А', '100%', '2 / 2'],
        ], $rows);
    }

    public function test_teacher_report_counts_real_lesson_completions_once(): void
    {
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();

        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры']);
        $otherTeacher = Teacher::create(['name' => 'Другой преподаватель фикстуры']);
        $course = Course::factory()->create(['title' => 'Учебный курс', 'teacher_id' => $teacher->id]);
        $otherCourse = Course::factory()->create(['title' => 'Другой учебный курс', 'teacher_id' => $otherTeacher->id]);
        $group = Group::create(['name' => 'Группа фикстуры']);
        $course->groups()->attach($group);
        $otherCourse->groups()->attach($group);
        $lessons = Lesson::factory()->free()->count(2)->for($course)->create(['group_id' => $group->id]);
        $otherLesson = Lesson::factory()->free()->for($otherCourse)->create(['group_id' => $group->id]);
        $learner = User::factory()->create(['name' => 'Синтетический ученик']);
        $reader = User::factory()->create(['name' => 'Синтетический читатель']);
        $other = User::factory()->create(['name' => 'Синтетический другой ученик']);

        foreach ([[$learner, $course, $lessons[0]], [$reader, $course, $lessons[0]], [$other, $otherCourse, $otherLesson]] as [$student, $visitedCourse, $lesson]) {
            $student->groups()->attach($group);
            $this->actingAs($student)->get(route('student.lesson', [$visitedCourse->slug, $lesson->id]))->assertOk();
            // The GET is asynchronous in production. Run its actual queued view job locally.
            Queue::pushed(TrackLessonViewJob::class, fn ($job) => $job->userId === $student->id && $job->lessonId === $lesson->id)
                ->sole()->handle();
        }

        $completeUrl = route('student.lesson.complete', [$course->slug, $lessons[0]->id]);
        $this->actingAs($learner)->post($completeUrl)->assertRedirect();
        $this->post($completeUrl)->assertRedirect();
        $this->assertSame(1, $learner->completedLessons()->count());
        // The pivot has no unique constraint; historical duplicate marks must not inflate progress.
        $learner->completedLessons()->attach($lessons[0]->id, ['is_completed' => true]);
        $this->assertSame(2, $learner->completedLessons()->count());

        $this->actingAs($reader)->postJson(route('student.lesson.note', [$course->slug, $lessons[0]->id]), [
            'notes' => 'Заметка без завершения',
        ])->assertOk()->assertJson(['saved' => true]);
        $this->assertSame(0, $reader->completedLessons()->count());
        $this->actingAs($other)->post(route('student.lesson.complete', [$otherCourse->slug, $otherLesson->id]))->assertRedirect();
        $this->assertSame(1, $other->completedLessons()->count());
        $this->assertSame(3, LessonView::query()->where('is_completed', false)->count());

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $response = $this->get(TeacherAnalyticsPage::getUrl())->assertOk()->assertDontSeeText($other->name);
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        foreach ([
            'Студентов начали' => '2',
            'Прошли ≥1 урок' => '1',
            'Уроков в курсах' => '2',
            'Прохождений уроков' => '1',
        ] as $label => $value) {
            $node = $xpath->query('//div[normalize-space(.)="'.$label.'"]/following-sibling::div[1]');
            $this->assertCount(1, $node);
            $this->assertSame($value, trim($node->item(0)->textContent), $label);
        }
        $rows = [];
        foreach ($xpath->query('//table[thead//th[normalize-space(.)="Прогресс"]]//tbody/tr') as $row) {
            $rows[] = array_map(
                fn ($cell): string => trim($cell->textContent),
                iterator_to_array($xpath->query('./td[position() <= 4]', $row)),
            );
        }
        $this->assertSame([
            [$reader->name, $course->title, '0%', '0 / 2'],
            [$learner->name, $course->title, '50%', '1 / 2'],
        ], $rows);

        // A contradictory legacy view flag is not an authoritative completion either.
        LessonView::query()->where('user_id', $reader->id)->update(['is_completed' => true]);
        $analytics = TeacherAnalytics::for($teacher->id);
        $this->assertSame(1, $analytics->funnel()['views_completed']);
        $this->assertSame(0, $analytics->studentProgress()->firstWhere('user_id', $reader->id)['completed']);
    }

    /** @test */
    public function daily_opens_buckets_first_opens_by_day(): void
    {
        $teacher = Teacher::create(['name' => 'T', 'email' => 't2@example.test']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $lessons = Lesson::factory()->count(3)->for($course)->create();
        $u = User::factory()->create();

        $this->recordView($u->id, $lessons[0], $course, false, now()->toDateTimeString());
        $this->recordView($u->id, $lessons[1], $course, false, now()->toDateTimeString());
        $this->recordView($u->id, $lessons[2], $course, false, now()->subDays(3)->toDateTimeString());

        $daily = TeacherAnalytics::for($teacher->id)->dailyOpens(30);

        $this->assertSame(2, $daily[now()->toDateString()]);
        $this->assertSame(1, $daily[now()->subDays(3)->toDateString()]);
        $this->assertCount(30, $daily);
    }

    private function attend(Schedule $schedule, string $uuid, ?int $userId, ?int $durationSeconds = null): void
    {
        WebinarAttendance::create([
            'schedule_id' => $schedule->id,
            'user_id' => $userId,
            'zoom_participant_uuid' => $uuid,
            'name' => 'P-'.$uuid,
            'joined_at' => now(),
            'duration_seconds' => $durationSeconds,
        ]);
    }

    /** @test */
    public function webinar_attendance_aggregates_and_is_scoped_to_teacher(): void
    {
        $teacher = Teacher::create(['name' => 'T', 'email' => 'wa@example.test']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $webinar = Schedule::create(['title' => 'Вебинар 1', 'start' => now()->subDay(), 'course_id' => $course->id]);

        $student = User::factory()->create();
        $this->attend($webinar, 'u-student-a', $student->id, 3600);  // студент
        $this->attend($webinar, 'u-student-a2', $student->id, 600);  // он же, второе подключение
        $this->attend($webinar, 'u-guest', null, 1800);             // гость

        // Чужой преподаватель — не должен попасть в выборку.
        $other = Teacher::create(['name' => 'O', 'email' => 'o@example.test']);
        $otherCourse = Course::factory()->create(['teacher_id' => $other->id]);
        $otherWebinar = Schedule::create(['title' => 'Чужой', 'start' => now(), 'course_id' => $otherCourse->id]);
        $this->attend($otherWebinar, 'x', User::factory()->create()->id);

        $rows = TeacherAnalytics::for($teacher->id)->webinarAttendance();

        $this->assertCount(1, $rows); // только вебинар своего курса
        $row = $rows->first();
        $this->assertSame('Вебинар 1', $row['title']);
        $this->assertSame(2, $row['attendees']); // студент (дедуп по user_id) + гость
        $this->assertSame(1, $row['known']);     // один сопоставленный студент
        $this->assertSame(33, $row['avg_minutes']); // (3600+600+1800)/3 = 2000с = 33 мин
    }

    /** @test */
    public function page_renders_for_teacher(): void
    {
        $teacher = Teacher::create(['name' => 'T', 'email' => 't3@example.test']);
        $teacherUser = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $course = Course::factory()->create(['teacher_id' => $teacher->id, 'title' => 'Грамматика']);
        $lesson = Lesson::factory()->for($course)->create();
        $student = User::factory()->create(['name' => 'Аруна']);
        $this->recordView($student->id, $lesson, $course, true);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($teacherUser);

        $this->assertTrue(TeacherAnalyticsPage::canAccess());

        Livewire::test(TeacherAnalyticsPage::class)
            ->assertOk()
            ->assertSee('Аналитика студентов')
            ->assertSee('Аруна');
    }

    /** H6212: teacher без карточки (teacher_id = null) не видит аналитику; скоуп пуст, а не вся школа. */
    public function test_teacher_without_teacher_card_is_denied_and_scope_empty(): void
    {
        $orphan = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => null]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($orphan);

        $this->assertFalse(TeacherAnalyticsPage::canAccess());

        $this->get(TeacherAnalyticsPage::getUrl())
            ->assertForbidden();

        // Виджет на странице тоже fail-closed для teacher без карточки.
        $this->assertFalse(DisciplineByGroupWidget::canView());

        // Ремень поверх подтяжек: даже если гейт обойдён, скоуп пуст, а не «всё»
        $page = app(TeacherAnalyticsPage::class);
        $reflection = new \ReflectionMethod($page, 'scopeTeacherId');
        $reflection->setAccessible(true);

        $this->assertSame(-1, $reflection->invoke($page));
    }
}
