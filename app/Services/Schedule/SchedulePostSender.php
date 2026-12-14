<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\SchedulePost;
use App\Services\Telegram\ScheduleConfirmService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * H4328: отправка полного поста расписания в чат обучения группы.
 *
 * Память свипа — schedule_posts (text_hash последнего отправленного текста):
 * TelegramSendGuard держит дедуп только 24 ч, а свип ходит ежедневно — без
 * своей памяти неизменённый текст ушёл бы повторно на вторые сутки.
 * Флаг-гейт features.schedule_full_post (default OFF) проверяется ДО вызова.
 */
final class SchedulePostSender
{
    /** Полный пост: обзорное + все будущие занятия. */
    public const MODE_FULL = 'full';

    /** Короткий пост: только следующие 4 занятия (MG 13-12-2026). */
    public const MODE_NEXT4 = 'next4';

    /**
     * Полное расписание уходит в чат группы не чаще раза в год (MG
     * 13-12-2026: «Не повторять каждую неделю. Полное — только раз в год.
     * Если что-то меняется — давать следующие 4»). Счётчик — на группу,
     * якорь schedule_posts.full_sent_at; ручная команда его сбрасывает.
     */
    public const FULL_POST_INTERVAL_DAYS = 365;

    /**
     * Собрать и отправить пост расписания группы в её чат обучения.
     *
     * $mode — null (auto: полный раз в год, иначе следующие 4), MODE_FULL
     * (принудительно полный, сбрасывает годовой счётчик) или MODE_NEXT4.
     *
     * @return string|null отправленный текст (HTML), null — не отправляли
     *                     (нет занятий / нет чата / текст не изменился)
     */
    public function sendForGroup(Group $group, bool $force = false, ?string $mode = null): ?string
    {
        // Гейт-флаг — единственная точка включения всей дорожки (команды и
        // кнопка в админке проверяют его же раньше, это защита в глубину).
        if (! config('features.schedule_full_post', false)) {
            return null;
        }

        $chatId = (string) ($group->telegram_chat_id ?? '');
        if ($chatId === '') {
            return null;
        }

        $post = FullSchedulePost::forGroup($group, $this->multiGroupCourse($group));
        if ($post === null) {
            return null;
        }

        // H8903 (MG 13-12-2026): «если курс закончился, он закончился» — в чат
        // закончившегося потока пост расписания не идёт вообще (ни полный, ни
        // короткий). Чат продолжения оживает сам: если у следующего потока тот
        // же чат обучения, пост приходит от ЖИВОЙ группы и несёт её занятия.
        if (! $post->hasFutureLessons()) {
            return null;
        }

        $mode = $mode ?? self::modeForGroup($group, $post);

        $html = $mode === self::MODE_FULL
            ? $post->telegramHtml()
            : $post->telegramHtml(FullSchedulePost::NEXT_LESSONS);
        $hash = hash('sha256', $html);

        if (! $force) {
            $last = SchedulePost::query()->where('group_id', $group->id)->first();
            if ($last !== null && $last->text_hash === $hash) {
                return null;
            }
        }

        // Пилот подтверждения расписания (MG 01-12-2026): до подтверждения
        // преподавателем пост идёт ему в личку, а не в общий чат группы.
        $confirm = app(ScheduleConfirmService::class);
        if ($confirm->pilotGroup($group)) {
            $sent = $confirm->draft($group, mode: $mode);

            if ($sent) {
                $this->remember($group, $hash, $mode);
            }

            return $sent ? $html : null;
        }

        // H4846: чат обучения группы — зона @zapisi_ORSbot (им шлют напоминания,
        // отмены, слот-уведомления). Основной бот в этих чатах не состоит —
        // SendTelegramChatMessageJob давал 400 «chat not found» на каждый пост.
        SendZapisiBotMessageJob::dispatch($chatId, $html, kind: 'schedule_post');

        $this->remember($group, $hash, $mode);

        return $html;
    }

    /**
     * Какой вариант поста отправит auto-путь: полный, когда годовой счётчик
     * группы истёк (или полного ещё не было), иначе — следующие 4 занятия.
     *
     * H8897 (MG 13-12-2026): «только если группа ещё продолжается, зомби
     * воскрешать не надо» — закончившейся группе полный пост не положен
     * никогда, даже если календарь говорит «пора»: годовой вариант остаётся
     * привилегией идущего потока.
     *
     * $post — уже построенный пост группы (переиспользуется, чтобы не читать
     * расписание второй раз); без него пост строится здесь.
     *
     * Один источник правды для отправителя и пилота подтверждения, чтобы
     * черновик преподавателю и пост в чат были одним и тем же текстом.
     */
    public static function modeForGroup(Group $group, ?FullSchedulePost $post = null): string
    {
        $post ??= FullSchedulePost::forGroup($group);

        // Нет будущих занятий — поток закончился: короткий вариант, не полотно.
        if ($post === null || ! $post->hasFutureLessons()) {
            return self::MODE_NEXT4;
        }

        $last = SchedulePost::query()->where('group_id', $group->id)->first();

        if ($last?->full_sent_at === null) {
            return self::MODE_FULL; // полного ещё не было — первый пост полный
        }

        return $last->full_sent_at->addDays(self::FULL_POST_INTERVAL_DAYS)->isPast()
            ? self::MODE_FULL
            : self::MODE_NEXT4;
    }

    /** Память свипа: хэш текста + отметка полного поста (годовой счётчик). */
    private function remember(Group $group, string $hash, string $mode): void
    {
        $attrs = ['text_hash' => $hash, 'sent_at' => now()];

        if ($mode === self::MODE_FULL) {
            $attrs['full_sent_at'] = now();
        }

        SchedulePost::query()->updateOrCreate(['group_id' => $group->id], $attrs);
    }

    /**
     * Группы, чьё расписание менялось за последние $hours часов — путь свипа.
     * withTrashed(): удаление занятия тоже меняет текст поста, а soft-deleted
     * строки из обычной выборки пропадают.
     *
     * @return Collection<int, Group>
     */
    public function changedGroups(int $hours = 24): Collection
    {
        $groupIds = Schedule::withTrashed()
            ->where('updated_at', '>=', now()->subHours($hours))
            ->pluck('group_id')
            ->filter()
            ->unique()
            ->values();

        return Group::query()->whereIn('id', $groupIds)->whereNotNull('telegram_chat_id')->get();
    }

    private function multiGroupCourse(Group $group): bool
    {
        $course = $group->courses()->first();
        if ($course === null) {
            return false;
        }

        return $course->groups()->count() > 1;
    }

    /**
     * Отправить посты для всех групп курса (кнопка в админке / команда).
     *
     * @return array{sent: int, skipped: int, texts: list<string>}
     */
    public function sendForCourse(Course $course, bool $force = false, ?string $mode = null): array
    {
        $sent = 0;
        $skipped = 0;
        $texts = [];

        foreach ($course->groups as $group) {
            $text = $this->sendForGroup($group, $force, $mode);
            if ($text !== null) {
                $sent++;
                $texts[] = $text;
            } else {
                $skipped++;
            }
        }

        if ($sent === 0) {
            Log::info('SchedulePostSender: course has nothing to send', ['course_id' => $course->id]);
        }

        return ['sent' => $sent, 'skipped' => $skipped, 'texts' => $texts];
    }
}
