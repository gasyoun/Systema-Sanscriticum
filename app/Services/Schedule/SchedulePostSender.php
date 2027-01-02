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
 * H4328: отправка поста расписания в чат обучения группы.
 *
 * MG 14-12-2026: полное расписание уходит в чат группы только ДВА раза за
 * курс — в начале (веха старта) и ближе к завершению (веха финиша). Любая
 * корректировка расписания между вехами даёт дополнительный короткий пост
 * (следующие 4 занятия). Годовой счётчик H8890 отменён.
 *
 * Память свипа — schedule_posts:
 *   - schedule_hash — последняя учтённая версия расписания (полный текст);
 *     по ней свип отличает реальную корректировку от повторного захода;
 *   - text_hash/sent_at — последний отправленный вариант (полный или
 *     «следующие 4»), чтобы неизменённый текст не ушёл повторно на вторые сутки;
 *   - start_sent_at / end_sent_at — когда ушёл стартовый и финишный полный пост.
 *
 * Флаг-гейт features.schedule_full_post (default OFF) проверяется ДО вызова.
 */
final class SchedulePostSender
{
    /** Полный пост: обзорное + все будущие занятия. */
    public const MODE_FULL = 'full';

    /** Короткий пост: только следующие 4 занятия (MG 13-12-2026). */
    public const MODE_NEXT4 = 'next4';

    /** Веха начала курса: полный пост на старте. */
    public const MILESTONE_START = 'start';

    /** Веха завершения: полный пост, когда осталось мало занятий. */
    public const MILESTONE_END = 'end';

    /** «Начало»: сколько прошедших занятий ещё считаются началом курса. */
    public const START_EDGE_LESSONS = 4;

    /** «Начало»: за сколько дней до первого занятия свип уже постит полное. */
    public const START_LOOKAHEAD_DAYS = 7;

    /** «Конец»: осталось не больше стольких занятий. */
    public const END_EDGE_LESSONS = 4;

    /**
     * Собрать и отправить пост расписания группы в её чат обучения.
     *
     * $mode — null (auto: полный только на вехе старта/финиша, иначе короткий),
     * MODE_FULL (принудительно полный) или MODE_NEXT4.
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

        $last = SchedulePost::query()->where('group_id', $group->id)->first();
        $due = self::dueMilestones($group, $post, $last);
        // Время-независимый отпечаток: telegramHtml() содержит строку
        // «Прошло занятий: N…» и отбрасывает прошедшие занятия, поэтому его
        // хэш менялся сам собой каждую неделю и свип считал это правкой.
        $scheduleHash = $post->scheduleVersionHash();

        // До начала курса первый пост не шлём: расписанию положены вехи старта
        // и финиша, а не публикация «на всякий случай» за месяцы до занятий.
        if (! $force && $mode === null && $due === [] && $last === null && ! $post->hasStarted()) {
            return null;
        }

        // Расписание не менялось с прошлой отправки и веха не наступила —
        // молчим, даже если строки расписания формально обновились.
        if (! $force && $mode === null && $last !== null && $due === [] && $last->schedule_hash === $scheduleHash) {
            return null;
        }

        $mode ??= $due !== [] ? self::MODE_FULL : self::MODE_NEXT4;

        $html = $mode === self::MODE_FULL
            ? $post->telegramHtml()
            : $post->telegramHtml(FullSchedulePost::NEXT_LESSONS);
        $hash = hash('sha256', $html);

        if (! $force && $last !== null && $last->text_hash === $hash) {
            return null;
        }

        // Пилот подтверждения расписания (MG 01-12-2026): до подтверждения
        // преподавателем пост идёт ему в личку, а не в общий чат группы.
        $confirm = app(ScheduleConfirmService::class);
        if ($confirm->pilotGroup($group)) {
            $sent = $confirm->draft($group, mode: $mode);

            if ($sent) {
                $this->remember($group, $hash, $scheduleHash, $mode, $due);
            }

            return $sent ? $html : null;
        }

        // H4846: чат обучения группы — зона @zapisi_ORSbot (им шлют напоминания,
        // отмены, слотовые уведомления). Основной бот в этих чатах не состоит —
        // SendTelegramChatMessageJob давал 400 «chat not found» на каждый пост.
        SendZapisiBotMessageJob::dispatch($chatId, $html, kind: 'schedule_post');

        $this->remember($group, $hash, $scheduleHash, $mode, $due);

        return $html;
    }

    /**
     * Какие вехи полного поста наступили для группы и ещё не отправлены.
     *
     * @return list<string>
     */
    public static function dueMilestones(Group $group, ?FullSchedulePost $post = null, ?SchedulePost $last = null): array
    {
        $post ??= FullSchedulePost::forGroup($group);
        if ($post === null || ! $post->hasFutureLessons()) {
            return [];
        }

        $last ??= SchedulePost::query()->where('group_id', $group->id)->first();
        $due = [];

        if ($last?->start_sent_at === null && self::isStartPhase($post)) {
            $due[] = self::MILESTONE_START;
        }

        if ($last?->end_sent_at === null && self::isEndPhase($post)) {
            $due[] = self::MILESTONE_END;
        }

        return $due;
    }

    /**
     * Какой вариант поста отправит auto-путь: полный, когда наступила веха
     * старта или финиша, иначе — следующие 4 занятия.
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

        return self::dueMilestones($group, $post) !== []
            ? self::MODE_FULL
            : self::MODE_NEXT4;
    }

    /** Курс ещё в начале: первые 4 занятия или окно до старта. */
    private static function isStartPhase(FullSchedulePost $post): bool
    {
        if ($post->pastCount > 0) {
            return $post->pastCount <= self::START_EDGE_LESSONS;
        }

        $first = $post->firstSessionStart();

        return $first !== null && $first->lte(now()->addDays(self::START_LOOKAHEAD_DAYS));
    }

    /** Курс ближе к завершению: уже начался и осталось не больше 4 занятий. */
    private static function isEndPhase(FullSchedulePost $post): bool
    {
        $remaining = $post->remainingLessonCount();

        return $post->pastCount >= 1
            && $remaining >= 1
            && $remaining <= self::END_EDGE_LESSONS;
    }

    /**
     * Память свипа: хэш последнего варианта, версия расписания и отметки вех.
     *
     * @param  list<string>  $milestones
     */
    private function remember(Group $group, string $hash, string $scheduleHash, string $mode, array $milestones): void
    {
        $attrs = [
            'text_hash' => $hash,
            'schedule_hash' => $scheduleHash,
            'sent_at' => now(),
        ];

        if ($mode === self::MODE_FULL) {
            foreach ($milestones as $milestone) {
                $attrs[$milestone.'_sent_at'] = now();
            }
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

    /**
     * Группы с наступившей вехой старта или финиша — независимо от того,
     * менялось ли расписание за сутки. Без этого свип не увидел бы старт
     * курса, если расписание сгенерировано заранее и с тех пор не трогалось.
     *
     * @return Collection<int, Group>
     */
    public function milestoneDueGroups(): Collection
    {
        $groups = Group::query()
            ->whereNotNull('telegram_chat_id')
            ->whereHas('schedules', fn ($query) => $query->where('start', '>=', now()->subDay()))
            ->get();

        return $groups
            ->filter(fn (Group $group): bool => self::dueMilestones($group) !== [])
            ->values();
    }

    /**
     * Группы, которые нужно проверить свипу: изменившие расписание за сутки
     * ИЛИ получившие веху старта/финиша.
     *
     * @return Collection<int, Group>
     */
    public function dueGroups(int $hours = 24): Collection
    {
        return $this->changedGroups($hours)
            ->merge($this->milestoneDueGroups())
            ->unique('id')
            ->values();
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
