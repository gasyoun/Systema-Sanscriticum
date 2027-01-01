<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\PaymentPromise;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * Карточка курса в кабинете (/dvaram) ведёт прямо в «следующий урок» — первый
 * по порядку доступный и ещё не пройденный — и называет его. P0-онбординг.
 */
class CourseCardNextLessonTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Course, 2: Collection<int, Lesson>} */
    private function enrolledStudentWithLessons(int $lessonCount = 3): array
    {
        $course = Course::factory()->create(['title' => 'Грамматика санскрита']);
        $group = Group::create(['name' => 'Поток 1']);
        $course->groups()->attach($group);

        $lessons = collect(range(1, $lessonCount))->map(fn (int $i) => Lesson::factory()->for($course)->create([
            'title' => "Урок {$i}",
            'sort_order' => $i,
            'group_id' => null,
        ]));

        $student = User::factory()->create();
        $student->groups()->attach($group);

        return [$student, $course, $lessons];
    }

    private function complete(User $student, Lesson $lesson): void
    {
        $student->lessonProgress()->attach($lesson->id, ['is_completed' => true]);
    }

    /** @test */
    public function fresh_course_points_to_the_first_lesson(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Первый урок:')
            ->assertSee('Урок 1')
            ->assertSee(route('student.lesson', [$course->slug, $lessons[0]->id]), false)
            ->assertSee('Начать обучение');
    }

    /** @test */
    public function partially_completed_course_points_to_the_next_unfinished_lesson(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();
        $this->complete($student, $lessons[0]);

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Следующий урок:')
            ->assertSee('Урок 2')
            ->assertSee(route('student.lesson', [$course->slug, $lessons[1]->id]), false)
            ->assertSee('Продолжить');
    }

    /** @test */
    public function fully_completed_course_shows_done_state_and_links_to_course(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();
        $lessons->each(fn (Lesson $lesson) => $this->complete($student, $lesson));

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Все уроки пройдены')
            ->assertSee(route('student.course', $course->slug), false)
            ->assertDontSee('Следующий урок:');
    }

    /** @test */
    public function next_lesson_skips_lessons_restricted_to_another_group(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();
        // Урок 1 заперт за чужую группу → недоступен студенту, «следующим» должен
        // стать первый доступный (Урок 2).
        $otherGroup = Group::create(['name' => 'Поток 2']);
        $lessons[0]->update(['group_id' => $otherGroup->id]);

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Урок 2')
            ->assertSee(route('student.lesson', [$course->slug, $lessons[1]->id]), false);
    }

    public function test_both_dashboard_links_skip_unpublished_lessons_and_open_the_next_visible_one(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => false]);

        [$student, $course, $lessons] = $this->enrolledStudentWithLessons(5);
        $lessons->each(fn (Lesson $lesson) => $lesson->update(['is_free' => true]));
        $this->complete($student, $lessons[0]);
        $lessons[1]->update(['is_published' => false, 'title' => 'Черновик урока']);
        $otherGroup = Group::create(['name' => 'Другой поток']);
        $course->groups()->attach($otherGroup);
        $lessons[2]->update(['group_id' => $otherGroup->id]);

        $dashboard = $this->actingAs($student)->get(route('student.dashboard'))->assertOk();
        $draftUrl = route('student.lesson', [$course->slug, $lessons[1]->id]);
        $nextUrl = route('student.lesson', [$course->slug, $lessons[3]->id]);
        $this->get($draftUrl)->assertNotFound();

        $crawler = new Crawler($dashboard->getContent());
        foreach (['continue-card', 'course-row'] as $surface) {
            $link = $crawler->filter('a[data-track-event="cabinet.continue.click"][data-track-surface="'.$surface.'"][data-track-kind="lesson"]');
            $this->assertCount(1, $link, $surface);
            $this->get($link->attr('href'))->assertOk();
            $this->assertSame($nextUrl, $link->attr('href'), $surface);
        }
        $this->assertStringNotContainsString('Черновик урока', $dashboard->getContent());

        $this->post(route('student.lesson.complete', [$course->slug, $lessons[3]->id]))->assertRedirect();
        $dashboard = $this->actingAs($student->fresh())->get(route('student.dashboard'))->assertOk();
        $link = (new Crawler($dashboard->getContent()))->filter('a[data-track-surface="continue-card"][data-track-kind="lesson"]');
        $this->assertCount(1, $link);
        $this->assertSame(route('student.lesson', [$course->slug, $lessons[4]->id]), $link->attr('href'));

        $this->post(route('student.lesson.complete', [$course->slug, $lessons[4]->id]))->assertRedirect();
        $dashboard = $this->actingAs($student->fresh())->get(route('student.dashboard'))->assertOk()
            ->assertSee('Все доступные уроки пройдены');
        $crawler = new Crawler($dashboard->getContent());
        $courseLink = $crawler->filter('a[data-track-surface="course-row"][data-track-kind="course"]');
        $this->assertCount(1, $courseLink);
        $this->assertSame(route('student.course', $course->slug), $courseLink->attr('href'));
        $this->assertCount(0, $crawler->filter('a[data-track-event="cabinet.continue.click"][data-track-kind="lesson"]'));
    }

    /** @test */
    public function continue_learning_block_points_fresh_student_to_the_first_lesson(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Продолжить обучение')
            ->assertSee('Грамматика санскрита')
            ->assertSee('Урок 1')
            ->assertSee('0%')
            ->assertSee('Начать обучение')
            ->assertSee(route('student.lesson', [$course->slug, $lessons[0]->id]), false);
    }

    /** @test */
    public function continue_learning_block_points_partially_completed_student_to_next_lesson(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();
        $this->complete($student, $lessons[0]);

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Продолжить обучение')
            ->assertSee('Урок 2')
            ->assertSee('33%')
            ->assertSee('Продолжить')
            ->assertSee(route('student.lesson', [$course->slug, $lessons[1]->id]), false);
    }

    /** @test */
    public function continue_learning_block_prioritizes_payment_action_over_learning(): void
    {
        [$student, $course] = $this->enrolledStudentWithLessons(1);

        PaymentPromise::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'promised_at' => now()->subDay()->toDateString(),
            'amount' => 2000,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Нужно действие по оплате')
            ->assertSee('Грамматика санскрита')
            ->assertSee('2 000 ₽')
            ->assertSee('до ', false) // meta: дата обещания (continueLearningDebtMeta arrangement)
            ->assertSee('Оплатить следующий взнос')
            ->assertSee(route('student.debt.promise.pay', PaymentPromise::first()), false);
    }

    /** @test */
    public function continue_learning_block_handles_courses_with_no_next_lessons(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();
        $lessons->each(fn (Lesson $lesson) => $this->complete($student, $lesson));

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Все доступные уроки пройдены')
            ->assertSee('Открыть курс')
            ->assertSee(route('student.course', $course->slug), false);
    }

    /** @test */
    public function continue_learning_block_handles_students_without_courses(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Пока нет доступных курсов')
            ->assertSee('Перейти в каталог')
            ->assertSee(route('shop.index'), false);
    }

    /** @test */
    public function progress_percent_uses_only_lessons_visible_to_the_students_group(): void
    {
        [$student, $course, $lessons] = $this->enrolledStudentWithLessons();
        $this->complete($student, $lessons[0]);
        $lessons[1]->update(['group_id' => Group::create(['name' => 'Поток 2'])->id]);

        $this->actingAs($student)->get(route('student.dashboard'))->assertOk()
            ->assertSee('50%')
            ->assertDontSee('33%');
    }

    /** @test */
    public function next_lesson_skips_a_paid_buhler_page_without_membership(): void
    {
        $course = Course::factory()->create([
            'title' => 'Грамматика Бюлера',
            'slug' => BuhlerLessonPages::COURSE_SLUG,
        ]);
        $group = Group::create(['name' => 'Поток 1']);
        $course->groups()->attach($group);
        $restricted = Lesson::factory()->for($course)->create([
            'title' => BuhlerLessonPages::pages()[0]['title'],
            'sort_order' => 1,
            'group_id' => null,
        ]);
        $regular = Lesson::factory()->for($course)->create([
            'title' => 'Обычный урок',
            'sort_order' => 2,
            'group_id' => null,
        ]);
        $student = User::factory()->create();
        $student->groups()->attach($group);

        $this->actingAs($student)->get(route('student.dashboard'))->assertOk()
            ->assertSee(route('student.lesson', [$course->slug, $regular->id]), false)
            ->assertDontSee(route('student.lesson', [$course->slug, $restricted->id]), false);
    }
}
