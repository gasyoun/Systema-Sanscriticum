<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Jobs\SendTelegramMessageJob;
use App\Mail\TrialZoomLinkMail;
use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InactiveCourseTrialZoomTest extends TestCase
{
    use RefreshDatabase;

    private const ZOOM = 'https://zoom.example.test/j/trial-zoom-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    public function test_archived_course_paid_trial_omits_zoom_link_but_keeps_grant(): void
    {
        [$course, $user] = $this->payTrialAfter(function (Course $course): void {
            $course->update(['is_active' => false]);
        });

        $this->assertSame(1, LessonAccessGrant::query()
            ->where('user_id', $user->id)
            ->where('lesson_id', $course->trial_lesson_id)
            ->active()
            ->count());

        Mail::assertQueued(TrialZoomLinkMail::class, function (TrialZoomLinkMail $mail) use ($user): bool {
            return $mail->hasTo($user->email)
                && $mail->isRecording === false
                && $mail->zoomLink === null;
        });

        Queue::assertPushed(SendTelegramMessageJob::class, function (SendTelegramMessageJob $job): bool {
            return ! str_contains($job->text, self::ZOOM);
        });
    }

    public function test_active_course_paid_trial_still_sends_zoom_link(): void
    {
        [, $user] = $this->payTrialAfter(function (): void {});

        Mail::assertQueued(TrialZoomLinkMail::class, function (TrialZoomLinkMail $mail) use ($user): bool {
            return $mail->hasTo($user->email) && $mail->zoomLink === self::ZOOM;
        });

        Queue::assertPushed(SendTelegramMessageJob::class, function (SendTelegramMessageJob $job): bool {
            return str_contains($job->text, self::ZOOM);
        });
    }

    public function test_hidden_active_course_paid_trial_still_sends_zoom_link(): void
    {
        [, $user] = $this->payTrialAfter(function (Course $course): void {
            $course->update(['is_visible' => false]);
        });

        Mail::assertQueued(TrialZoomLinkMail::class, function (TrialZoomLinkMail $mail) use ($user): bool {
            return $mail->hasTo($user->email) && $mail->zoomLink === self::ZOOM;
        });
    }

    public function test_waitlist_payment_open_trial_still_sends_zoom_link(): void
    {
        [$course, $user] = $this->payTrialAfter(function (Course $course): void {
            $course->update(['is_active' => false]);
            CourseWaitlistItem::create([
                'slug' => 'zhdun-trial-'.$course->id,
                'course_id' => $course->id,
                'course_title' => $course->title,
                'teacher_name' => 'Преподаватель',
                'min_payers' => 8,
                'kind' => 'other',
                'earliest_start_at' => '2027-10-01',
                'status' => CourseWaitlistItem::STATUS_PAYMENT_OPEN,
            ]);
        });

        $this->assertFalse((bool) $course->fresh()->is_active);

        Mail::assertQueued(TrialZoomLinkMail::class, function (TrialZoomLinkMail $mail) use ($user): bool {
            return $mail->hasTo($user->email) && $mail->zoomLink === self::ZOOM;
        });
    }

    /**
     * @param  callable(Course): void  $beforePaid
     * @return array{0: Course, 1: User}
     */
    private function payTrialAfter(callable $beforePaid): array
    {
        $course = Course::factory()->create([
            'is_active' => true,
            'is_visible' => true,
        ]);
        $schedule = Schedule::create([
            'title' => 'Пробное',
            'course_id' => $course->id,
            'start' => now()->addDays(3),
            'link' => self::ZOOM,
        ]);
        $course->update([
            'trial_price' => 500,
            'trial_schedule_id' => $schedule->id,
        ]);
        $course = $course->fresh();

        $user = User::factory()->create(['telegram_id' => '20002']);
        $payment = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 500,
            'tariff' => 'trial',
            'status' => 'pending',
        ]);

        $beforePaid($course);
        $payment->update(['status' => 'paid']);

        return [$course->fresh(), $user];
    }
}
