<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Кабинет: каталог «Бесплатное знакомство» на дашборде и гостевое занятие
 * в расписании (01-12-2026).
 */
class CabinetGuestSeatsTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $ownCourse;

    private Group $ownGroup;

    private Course $guestCourse;

    private Group $guestGroup;

    private Schedule $guestSession;

    protected function setUp(): void
    {
        parent::setUp();

        // Фиксируем часы: все фикстуры (расписание гостевого занятия, горизонт
        // каталога, ISO-неделя ротации) обязаны считаться от одного момента.
        // Иначе результат зависит от РЕАЛЬНОЙ даты запуска: к 12-12-2026 занятие
        // из setUp попадало в неделю B и сдвигало окно ротации на 4-элементном
        // пуле (W51 % 4 = 3 → в окне оказывался курс без заголовка из $titles).
        Carbon::setTestNow('2026-12-07 12:00:00');

        config()->set('features.cross_course_guest_seats', true);

        $this->ownCourse = Course::factory()->create();
        $this->ownGroup = Group::factory()->create();
        $this->ownCourse->groups()->attach($this->ownGroup->id);

        $this->guestCourse = Course::factory()->create([
            'guest_visit_enabled' => true,
            'title' => 'Чужой курс про Пранаяму',
        ]);
        $this->guestGroup = Group::factory()->create();
        $this->guestCourse->groups()->attach($this->guestGroup->id);

        $this->guestSession = Schedule::create([
            'title' => 'Гостевое занятие по пранаяме',
            'course_id' => $this->guestCourse->id,
            'group_id' => $this->guestGroup->id,
            'start' => now()->addDays(2)->setTime(18, 0),
            'end' => now()->addDays(2)->setTime(20, 0),
            'link' => 'https://zoom.us/j/999',
        ]);

        $this->student = User::factory()->create();
        $this->ownGroup->users()->attach($this->student->id);

        // Студент — покупатель (блок гостевых мест только для таких).
        Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->ownCourse->id,
            'amount' => 4800,
            'tariff' => 'block_1',
            'status' => 'paid',
        ]);
    }

    private function bookSeat(): ScheduleAccessGrant
    {
        return ScheduleAccessGrant::create([
            'user_id' => $this->student->id,
            'schedule_id' => $this->guestSession->id,
            'course_id' => $this->guestCourse->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'granted_at' => now(),
        ]);
    }

    #[Test]
    public function student_can_replay_a_missed_guest_lesson_after_publication_without_unlocking_the_course(): void
    {
        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->guestSession))
            ->assertRedirect()->assertSessionHasNoErrors();

        // Старая бронь, эфир пропущен, новых мест на курсе уже нет.
        Carbon::setTestNow('2027-01-15 12:00:00');
        $this->guestCourse->update(['guest_visit_enabled' => false]);
        config()->set('features.cross_course_guest_recordings', true);
        config()->set('features.membership_recording_enforce', true);
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee('Записи гостевых уроков');

        // У записей из Zoom группа урока может быть не заполнена.
        $lesson = Lesson::factory()->for($this->guestCourse)->create([
            'lesson_date' => $this->guestSession->start,
            'group_id' => null,
            'title' => 'Дыхание и ритм',
            'youtube_url' => 'https://youtu.be/GuestDemo01',
        ]);
        $gate = route('student.recording.gate', [$this->guestCourse->slug, $lesson->id, 'youtube']);
        config()->set('features.cabinet_hybrid', true);
        foreach (['student.dashboard', 'student.library', 'student.open-lessons'] as $page) {
            $this->get(route($page))->assertOk()->assertSee('Записи гостевых уроков')
                ->assertSee($lesson->title)->assertSee($gate, false)->assertDontSee('GuestDemo01');
            $this->get($gate)->assertRedirect('https://www.youtube-nocookie.com/embed/GuestDemo01?enablejsapi=1&rel=0');
        }

        config()->set('features.cabinet_hybrid', false);
        $this->get(route('student.dashboard'))->assertOk()->assertSee($gate, false);
        $this->get(route('student.lesson', [$this->guestCourse->slug, $lesson->id]))
            ->assertRedirect(route('student.course', $this->guestCourse->slug));
    }

    #[Test]
    public function dashboard_offers_the_guest_course(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('одно бесплатное живое занятие')
            ->assertSee('Чужой курс про Пранаяму')
            ->assertSee('Занять место');
    }

    #[Test]
    public function hybrid_home_offers_the_guest_course(): void
    {
        config()->set('features.cabinet_hybrid', true);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('одно бесплатное живое занятие')
            ->assertSee('Чужой курс про Пранаяму')
            ->assertSee('Занять место');
    }

    #[Test]
    public function dashboard_shows_at_most_two_guest_courses(): void
    {
        // Четыре гостевых курса в пуле → в блоке не больше двух карточек.
        $this->createGuestCourses(['Курс А', 'Курс Б', 'Курс В']);

        $html = $this->renderDashboard();

        $this->assertLessThanOrEqual(
            2,
            substr_count($html, '/guest-seats/'),
            'В блоке должно быть не больше двух карточек курсов.'
        );
    }

    #[Test]
    public function dashboard_rotates_guest_courses_by_week(): void
    {
        Carbon::setTestNow('2026-12-07 12:00:00'); // ISO week 50

        $titles = ['Курс А', 'Курс Б', 'Курс В'];
        $this->createGuestCourses($titles, startOffsetDays: 15);

        $weekA = $this->guestTitlesIn($this->renderDashboard(), $titles);

        Carbon::setTestNow('2026-12-14 12:00:00'); // ISO week 51

        $weekB = $this->guestTitlesIn($this->renderDashboard(), $titles);

        $this->assertCount(2, $weekA);
        $this->assertCount(2, $weekB);
        $this->assertNotSame($weekA, $weekB, 'Набор гостевых курсов обязан меняться по неделям.');
    }

    /**
     * @param  list<string>  $titles
     */
    private function createGuestCourses(array $titles, int $startOffsetDays = 2): void
    {
        foreach ($titles as $i => $title) {
            $course = Course::factory()->create([
                'guest_visit_enabled' => true,
                'title' => $title,
            ]);
            $group = Group::factory()->create();
            $course->groups()->attach($group->id);

            // Разное время старта → детерминированный порядок пула для ротации.
            Schedule::create([
                'title' => $title.' — занятие',
                'course_id' => $course->id,
                'group_id' => $group->id,
                'start' => now()->addDays($startOffsetDays)->setTime(18, 0)->addMinutes($i),
                'end' => now()->addDays($startOffsetDays)->setTime(20, 0)->addMinutes($i),
                'link' => 'https://zoom.us/j/999',
            ]);
        }
    }

    /**
     * @param  list<string>  $titles
     * @return list<string>
     */
    private function guestTitlesIn(string $html, array $titles): array
    {
        return array_values(array_filter(
            $titles,
            fn (string $title): bool => str_contains($html, $title),
        ));
    }

    private function renderDashboard(): string
    {
        return $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->getContent();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function dashboard_hides_the_course_once_the_right_is_used(): void
    {
        $this->bookSeat();

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие');
    }

    #[Test]
    public function dashboard_hides_catalogue_when_flag_is_off(): void
    {
        config()->set('features.cross_course_guest_seats', false);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие');
    }

    #[Test]
    public function dashboard_ignores_courses_without_the_admin_flag(): void
    {
        $this->guestCourse->forceFill(['guest_visit_enabled' => false])->save();

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие');
    }

    #[Test]
    public function calendar_shows_granted_foreign_session_with_badge(): void
    {
        $this->bookSeat();

        $this->actingAs($this->student)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertSee('Гостевое занятие по пранаяме')
            ->assertSee('Гостевое место')
            ->assertSee('Освободить место');
    }

    #[Test]
    public function calendar_hides_foreign_session_without_a_seat(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertDontSee('Гостевое занятие по пранаяме');
    }

    #[Test]
    public function calendar_hides_attendance_notices_for_guest_cards(): void
    {
        config()->set('features.attendance_notices', true);
        $this->bookSeat();

        $this->actingAs($this->student)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertSee('Гостевое место')
            ->assertDontSee('Если не сможете быть как обычно');
    }
}
