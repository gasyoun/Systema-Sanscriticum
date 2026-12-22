<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Enums\RecordingKind;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\MembershipAccessVerdict;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use App\Services\Access\GuestSeatRecordings;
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

    private function recording(array $attributes = []): Lesson
    {
        return Lesson::factory()->for($this->guestCourse)->create($attributes + [
            'lesson_date' => $this->guestSession->start,
            'group_id' => $this->guestGroup->id,
            'title' => 'Дыхание и ритм',
            'youtube_url' => 'https://youtu.be/GuestDemo01',
        ]);
    }

    private function gate(Lesson $lesson, string $player = 'youtube'): string
    {
        return route('student.recording.gate', [$this->guestCourse->slug, $lesson->id, $player]);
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
        config()->set('features.cross_course_guest_seats', false);
        config()->set('features.membership_recording_enforce', true);
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee('Записи гостевых уроков');

        // У записей из Zoom группа урока может быть не заполнена.
        $lesson = $this->recording(['group_id' => null]);
        $gate = $this->gate($lesson);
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
        $this->get(route('student.course', $this->guestCourse->slug))->assertNotFound();
    }

    #[Test]
    public function guest_replay_does_not_survive_cancelling_a_seat_before_the_lesson(): void
    {
        config()->set('features.cross_course_guest_recordings', true);
        $this->actingAs($this->student)->get(route('student.dashboard'))->assertOk()
            ->assertSee('Если урок запишут, после публикации вы сможете пересмотреть его в кабинете.');
        $this->post(route('student.guest-seat.store', $this->guestSession))->assertSessionHasNoErrors();
        $this->delete(route('student.guest-seat.destroy', $this->guestSession))->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-12-10 12:00:00');
        $gate = $this->gate($this->recording());
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee($gate, false);
        $this->get($gate)->assertNotFound();
    }

    #[Test]
    public function guest_replay_checks_the_owner_flag_and_active_self_booking_on_each_request(): void
    {
        $seat = $this->bookSeat();
        Carbon::setTestNow('2026-12-10 12:00:00');
        $gate = $this->gate($this->recording());
        config()->set('features.cross_course_guest_recordings', false);
        $this->actingAs($this->student)->get($gate)->assertNotFound();
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee($gate, false);

        config()->set('features.cross_course_guest_recordings', true);
        $this->actingAs(User::factory()->create())->get($gate)->assertNotFound();
        $this->get(route('student.open-lessons'))->assertOk()->assertDontSee($gate, false);
        $this->actingAs($this->student)->get($gate)->assertRedirect();

        $seat->update(['expires_at' => now()->subMinute()]);
        $this->get($gate)->assertNotFound();
        $seat->update(['expires_at' => null, 'source' => ScheduleAccessGrant::SOURCE_ADMIN]);
        $this->get($gate)->assertNotFound();
        $seat->update(['source' => ScheduleAccessGrant::SOURCE_SELF, 'revoked_at' => now()]);
        $this->get($gate)->assertNotFound();
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee($gate, false);
    }

    #[Test]
    public function admin_guest_seat_lists_an_already_watchable_recording_without_granting_access(): void
    {
        $seat = $this->bookSeat();
        $seat->update(['source' => ScheduleAccessGrant::SOURCE_ADMIN]);
        Carbon::setTestNow('2026-12-10 12:00:00');
        $lesson = $this->recording(['group_id' => null]);
        $gate = $this->gate($lesson);
        config()->set([
            'features.cabinet_hybrid' => true,
            'features.cross_course_guest_recordings' => true,
            'features.membership_recording_shadow' => true,
            'features.membership_recording_enforce' => false,
            'features.membership_tiered' => true,
            'features.membership_three_tier_offer' => false,
            'features.membership_club_streams_only' => false,
        ]);

        $this->actingAs($this->student)->get($gate)->assertNotFound();
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee('Записи гостевых уроков');

        Payment::create([
            'user_id' => $this->student->id, 'course_id' => $this->guestCourse->id,
            'amount' => 4800, 'tariff' => 'block_1', 'status' => 'paid',
        ]);
        $this->get($gate)->assertRedirect();
        $views = MembershipAccessVerdict::count();
        $this->get(route('student.dashboard'))->assertOk()->assertSee('Записи гостевых уроков')
            ->assertSee($gate, false)->assertDontSee('GuestDemo01');
        $this->assertSame($views, MembershipAccessVerdict::count());
        $this->assertFalse(app(GuestSeatRecordings::class)->allows($this->student, $lesson));

        // Если доступна только страница, не показываем в кабинете нерабочий плеер.
        config()->set('features.membership_recording_enforce', true);
        $this->get($gate)->assertNotFound();
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee('Записи гостевых уроков');
    }

    #[Test]
    public function admin_guest_seat_and_lesson_access_can_expire_independently(): void
    {
        $seat = $this->bookSeat();
        $seat->update(['source' => ScheduleAccessGrant::SOURCE_ADMIN]);
        Carbon::setTestNow('2026-12-10 12:00:00');
        config()->set('features.cross_course_guest_recordings', true);
        config()->set('features.membership_recording_enforce', true);
        $lesson = $this->recording();
        $gate = $this->gate($lesson);
        $access = LessonAccessGrant::create([
            'user_id' => $this->student->id, 'lesson_id' => $lesson->id, 'course_id' => $lesson->course_id,
            'reason' => 'Пробный урок', 'granted_at' => now(),
        ]);
        $replays = app(GuestSeatRecordings::class);
        $this->actingAs($this->student)->get(route('student.open-lessons'))->assertOk()->assertSee($gate, false);
        $this->get($gate)->assertRedirect();
        $seat->update(['revoked_at' => now()]);
        $this->assertEmpty($replays->forUser($this->student));
        $this->get($gate)->assertRedirect();

        $seat->update(['revoked_at' => null]);
        $access->update(['expires_at' => now()->subMinute()]);
        $this->assertEmpty($replays->forUser($this->student));
        $this->get($gate)->assertNotFound();
    }

    #[Test]
    public function guest_replay_requires_a_finished_session_and_a_published_course_recording(): void
    {
        config()->set('features.cross_course_guest_recordings', true);
        $this->bookSeat();
        $lesson = $this->recording();
        $gate = $this->gate($lesson);
        $this->actingAs($this->student)->get($gate)->assertNotFound();
        Carbon::setTestNow('2026-12-09 19:00:00');
        $this->get($gate)->assertNotFound();
        $this->guestSession->update(['end' => null]);
        $this->get($gate)->assertNotFound();

        Carbon::setTestNow('2026-12-09 20:01:00');
        $this->get($gate)->assertRedirect();
        $lesson->update(['is_published' => false]);
        $this->get($gate)->assertNotFound();
        $lesson->update(['is_published' => true, 'recording_kind' => RecordingKind::ClubStream->value]);
        $this->get($gate)->assertNotFound();
        $lesson->update(['recording_kind' => RecordingKind::CourseLesson->value, 'youtube_url' => null]);
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee('Записи гостевых уроков');
        $lesson->update(['youtube_url' => 'https://youtu.be/GuestDemo01']);
        $this->guestSession->delete();
        $this->get($gate)->assertNotFound();
    }

    #[Test]
    public function guest_replay_needs_the_original_group_slot_even_for_a_legacy_recording(): void
    {
        config()->set('features.cross_course_guest_recordings', true);
        $this->bookSeat();
        Carbon::setTestNow('2026-12-10 12:00:00');
        $gate = $this->gate($this->recording(['group_id' => null]));
        $this->actingAs($this->student)->get($gate)->assertRedirect();
        $this->guestSession->update(['group_id' => null]);
        $this->get($gate)->assertNotFound();
    }

    #[Test]
    public function guest_replay_never_guesses_between_sessions_or_lessons(): void
    {
        config()->set('features.cross_course_guest_recordings', true);
        $seat = $this->bookSeat();
        Carbon::setTestNow('2026-12-10 12:00:00');
        $lesson = $this->recording(['group_id' => null]);
        $gate = $this->gate($lesson);
        $otherSession = $this->guestSession->replicate();
        $otherSession->group_id = Group::factory()->create()->id;
        $otherSession->save();
        $this->actingAs($this->student)->get($gate)->assertNotFound();

        $lesson->update(['group_id' => $this->guestGroup->id]);
        $foreign = $this->recording(['group_id' => $otherSession->group_id]);
        $next = $this->recording(['lesson_date' => '2026-12-10']);
        $this->get($gate)->assertRedirect();
        $this->get($this->gate($foreign))->assertNotFound();
        $this->get($this->gate($next))->assertNotFound();
        $this->get(route('student.dashboard'))->assertOk()->assertSee($gate, false)
            ->assertDontSee($this->gate($foreign), false)->assertDontSee($this->gate($next), false);

        $seat->update(['course_id' => $this->ownCourse->id]);
        $this->get($gate)->assertNotFound();
        $seat->update(['course_id' => $this->guestCourse->id]);
        $otherSession->update(['group_id' => $this->guestGroup->id]);
        $this->get($gate)->assertNotFound();
        $otherSession->delete();
        $this->get($gate)->assertRedirect();
        $duplicate = $this->recording();
        $this->get($gate)->assertNotFound();
        $this->get($this->gate($duplicate))->assertNotFound();
    }

    #[Test]
    public function guest_replay_hides_unplayable_links_and_keeps_private_rutube_urls_out_of_the_cabinet(): void
    {
        config()->set('features.cross_course_guest_recordings', true);
        $this->bookSeat();
        Carbon::setTestNow('2026-12-10 12:00:00');
        $lesson = $this->recording(['youtube_url' => 'not a video']);
        $this->actingAs($this->student)->get(route('student.dashboard'))->assertOk()->assertDontSee('Записи гостевых уроков');
        $lesson->update(['rutube_url' => 'https://rutube.ru/video/private/'.str_repeat('a', 32).'/?p=guest-demo']);
        $gate = $this->gate($lesson, 'rutube');
        $this->get(route('student.dashboard'))->assertOk()->assertSee($gate, false)->assertDontSee('guest-demo');
        $this->get($gate)->assertRedirect('https://rutube.ru/play/embed/'.str_repeat('a', 32).'?p=guest-demo');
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
