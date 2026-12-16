<?php

declare(strict_types=1);

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Schedule;
use App\Services\Access\GuestSeatBooker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Личный кабинет: самозапись на гостевое место живого занятия чужого курса.
 *
 * Право — одно бесплатное занятие на курс (config/cross_course_access.php).
 * Работает только при features.cross_course_guest_seats=true: иначе 404, как у
 * соседних «кабинетных» фич (AttendanceNoticeController, TestimonialSubmission).
 *
 * Никаких id грантов из запроса не принимаем: и отмена, и запись идут от пары
 * (студент из сессии, занятие из URL) — IDOR исключён.
 */
class GuestSeatController extends Controller
{
    public function store(Request $request, Schedule $schedule, GuestSeatBooker $booker): RedirectResponse
    {
        $this->ensureEnabled();

        $user = $request->user();
        abort_unless($user !== null, 401);

        try {
            $booker->book($user, $schedule);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('guest_seat_status', 'Место занято — занятие появилось в вашем расписании.');
    }

    public function destroy(Request $request, Schedule $schedule, GuestSeatBooker $booker): RedirectResponse
    {
        $this->ensureEnabled();

        $user = $request->user();
        abort_unless($user !== null, 401);

        try {
            $cancelled = $booker->cancel($user, $schedule);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with(
            'guest_seat_status',
            $cancelled
                ? 'Место освобождено — право на бесплатное занятие вернулось.'
                : 'Активного места на это занятие нет.',
        );
    }

    private function ensureEnabled(): void
    {
        if (! config('features.cross_course_guest_seats', false)) {
            abort(404);
        }
    }
}
