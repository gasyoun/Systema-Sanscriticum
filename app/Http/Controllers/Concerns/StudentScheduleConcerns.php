<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\ScheduleAttendanceNotice;
use App\Models\User;
use App\Services\Access\ScheduleGate;
use App\Services\AttendanceNoticeService;
use Illuminate\Http\Request;

/**
 * Domain-scoped concern for StudentController — extracted by H4978 split
 * (recovered under H5245 PR-sweep). Implementations are main's current bodies.
 */
trait StudentScheduleConcerns
{
    /**
     * Страница расписания (Timeline)
     */
    public function calendar()
    {
        $user = auth()->user();
        $groupIds = $user->groups->pluck('id');

        // H4434 — эффективная таймзона ученика (MG 09-09-2026). null = МСК,
        // рендер идёт как раньше; нон-МСК получают dual-display и заголовки
        // дней в своей зоне («суббота» у калифорнийца = пятница по-московски).
        $userTz = $user->effectiveTimezone();

        // Гостевые места (01-12-2026): занятия ЧУЖИХ курсов, куда студент занял
        // место. Показываем их в общем календаре — иначе о занятии никак не
        // узнать: напоминаний гостям не отправляем (решение владельца продукта).
        $grantedIds = ScheduleAccessGrant::userActiveScheduleIds($user);

        $upcomingEvents = Schedule::with('course:id,title,slug')
            ->when(
                ! app(ScheduleGate::class)->staffSeesEveryClass($user),
                fn ($query) => $query->visibleInStudentCabinet(),
            )
            ->where(function ($query) use ($groupIds, $grantedIds) {
                // orWhereIn — ВНУТРИ той же группы условий: снаружи получилось бы
                // (A AND B) OR C, и гостевое занятие протекло бы мимо фильтра по
                // времени (показывалось бы даже прошедшим).
                $query->whereIn('group_id', $groupIds)
                    ->orWhereNull('group_id')
                    ->orWhereIn('id', $grantedIds);
            })
            ->where(function ($query) {
                // Как в ICS: без корректного конца считаем длительность от старта.
                $query->where('end', '>=', now())
                    ->orWhere(function ($q) {
                        $q->where(fn ($end) => $end->whereNull('end')->orWhereColumn('end', '<=', 'start'))
                            ->where('start', '>=', now()->subHours(Schedule::DEFAULT_DURATION_HOURS));
                    });
            })
            ->orderBy('start', 'asc')
            ->get();

        // H4434 — группировка по дням в зоне ученика (было: isToday/isTomorrow
        // всегда считали по московской зоне приложения).
        $groupedEvents = $upcomingEvents->groupBy(function ($event) use ($userTz) {
            $local = $event->start->timezone($userTz ?: config('app.timezone'));

            if ($local->isToday()) {
                return 'Сегодня';
            }
            if ($local->isTomorrow()) {
                return 'Завтра';
            }

            return $local->translatedFormat('d F, l');
        });

        $feedToken = $user->calendarFeedToken()->token;
        $feedUrl = route('student.calendar.feed', ['user' => $user->id, 'token' => $feedToken]);
        $webcalUrl = preg_replace('~^https?://~', 'webcal://', $feedUrl);

        // H2317 — предварительные предупреждения (не приду / опоздаю / …).
        $attendanceNoticesEnabled = (bool) config('features.attendance_notices', false);
        $myNotices = collect();
        $noticeOptions = [];
        if ($attendanceNoticesEnabled && $upcomingEvents->isNotEmpty()) {
            $myNotices = ScheduleAttendanceNotice::query()
                ->where('user_id', $user->id)
                ->whereIn('schedule_id', $upcomingEvents->pluck('id'))
                ->get()
                ->keyBy('schedule_id');
            $noticeOptions = app(AttendanceNoticeService::class)->statusOptions();
        }

        // Гостевые места среди показанных занятий — одним запросом, без N+1.
        $guestSeats = ScheduleAccessGrant::userSeatsFor($user, $upcomingEvents->pluck('id')->all());

        return view('student.calendar', compact(
            'groupedEvents',
            'feedUrl',
            'webcalUrl',
            'attendanceNoticesEnabled',
            'myNotices',
            'noticeOptions',
            'guestSeats',
        ))->with('userTz', $userTz);
    }

    /**
     * Отвязка мессенджера от аккаунта (кнопка «Отвязать» в кабинете).
     *
     * Обнуляем id — кабинет снова покажет «Подключить», а исходящие уведомления
     * (User::sendTelegramMessage / sendVkMessage) перестанут уходить (некуда).
     * Сам чат с ботом в мессенджере при этом не закрывается — это нативный Stop.
     */
    public function disconnectMessenger(Request $request, string $channel)
    {
        $user = $request->user();

        if ($channel === 'telegram') {
            $user->update(['telegram_id' => null, 'telegram_auth_token' => null]);
        } else { // 'vk' — единственный другой вариант (ограничено в роуте whereIn)
            $user->update(['vk_id' => null, 'vk_auth_token' => null]);
        }

        return back()->with('bot_status', 'Бот отвязан — уведомления по учёбе больше не приходят. Подключить заново можно в любой момент.');
    }
}
