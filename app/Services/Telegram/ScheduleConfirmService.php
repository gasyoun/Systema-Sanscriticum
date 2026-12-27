<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\ScheduleConfirmation;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Schedule\FullSchedulePost;
use App\Services\Schedule\SchedulePostSender;
use App\Support\Roles;
use App\Support\TelegramSendGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Подтверждение расписания преподавателем (пилот, MG 01-12-2026).
 *
 * До подтверждения полный пост расписания уходит НЕ в общий чат группы, а в
 * личку преподавателя (DM) с кнопками «✅ Подтверждаю» / «✏️ Изменить» —
 * студенты черновик не видят. Подтверждение публикует пост в общий чат и
 * привязывается к версии расписания (sha256 текста): любое изменение
 * расписания даёт новый хеш и обесценивает подтверждение — бот снова шлёт
 * черновик преподавателю.
 *
 * Пилот-гейт: services.telegram_zapisi.schedule_confirm_enabled (default OFF) +
 * allowlist schedule_confirm_group_ids (обе fail-closed).
 */
final class ScheduleConfirmService
{
    /** Префиксы callback-кнопок черновика. */
    public const CALLBACK_CONFIRM = 'schc:confirm:';

    public const CALLBACK_EDIT = 'schc:edit:';

    /** Кнопка выбора группы в пикере («правка расписания» при нескольких группах). */
    public const CALLBACK_PICK = 'schd:';

    private const EDIT_HINT =
        "Как изменить расписание — можно прямо здесь, в личке:\n"
        ."• «Отмена 08.09» — сдвиг цепочки на неделю;\n"
        ."• «Снять 08.09» — убрать день без сдвига;\n"
        ."• «перенос 24.12 на 26.12» — перенести занятие;\n"
        ."• «Каникулы с … по …» — пауза.\n\n"
        .'После правки пришлю обновлённый черновик — подтвердите его.';

    public static function enabled(): bool
    {
        return (bool) config('services.telegram_zapisi.schedule_confirm_enabled', false);
    }

    public static function pilotGroup(Group $group): bool
    {
        if (! self::enabled()) {
            return false;
        }

        return in_array($group->id, (array) config('services.telegram_zapisi.schedule_confirm_group_ids', []), true);
    }

    /**
     * Право управлять подтверждением: staff — любые группы, teacher — только свои.
     *
     * @param  array{user: User, role: string, teacher: ?Teacher}  $actor
     */
    public static function mayManage(Group $group, array $actor): bool
    {
        if (TelegramCommandAcl::managesAll($actor['role'])) {
            return true;
        }

        $teacher = $actor['teacher'];

        return $teacher !== null && Group::ledBy($teacher->id)->whereKey($group->id)->exists();
    }

    /** Telegram chat_id лички ведущего преподавателя (для группы пилота). */
    public function teacherDmChatId(Group $group): ?string
    {
        $course = $group->courses()->first();
        if ($course === null) {
            return null;
        }

        foreach ($course->allTeachers() as $teacher) {
            $user = User::query()
                ->where('role', Roles::TEACHER)
                ->where('teacher_id', $teacher->id)
                ->whereNotNull('telegram_id')
                ->first();
            if ($user !== null) {
                return (string) $user->telegram_id;
            }
        }

        return null;
    }

    /**
     * Пилот-группы, которые ведёт преподаватель (для выбора в личке).
     *
     * @return Collection<int, Group>
     */
    public function pilotGroupsForTeacher(?Teacher $teacher): Collection
    {
        if ($teacher === null) {
            return collect();
        }

        return Group::ledBy($teacher->id)
            ->get()
            ->filter(fn (Group $group): bool => self::pilotGroup($group))
            ->values();
    }

    /**
     * Кнопки выбора группы в личке, когда у преподавателя несколько пилот-групп.
     *
     * @param  Collection<int, Group>  $groups
     */
    public function sendGroupPicker(string $chatId, Collection $groups): void
    {
        $keyboard = $groups
            ->map(fn (Group $group): array => [['text' => $group->name, 'callback_data' => self::CALLBACK_PICK.$group->id]])
            ->all();

        $this->sendDraftMessage($chatId, 'Какой группе править расписание?', $keyboard, force: true);
    }

    /**
     * Выбор группы из пикера: шлём черновик выбранной группы.
     *
     * @param  array{user: User, role: string, teacher: ?Teacher}  $actor
     */
    public function pick(Group $group, array $actor): bool
    {
        if (! self::mayManage($group, $actor)) {
            return false;
        }

        return $this->draft($group, force: true);
    }

    /**
     * Отправить черновик расписания преподавателю в личку.
     *
     * @return bool отправлен ли новый черновик (false — нет расписания / нет
     *              лички / та же версия уже отправлялась при force=false)
     */
    public function draft(Group $group, bool $force = false, ?string $mode = null): bool
    {
        if (! self::pilotGroup($group)) {
            return false;
        }

        $rendered = $this->renderPost($group, $mode);
        if ($rendered === null) {
            return false;
        }

        $html = $rendered['html'];
        $hash = $rendered['hash'];

        if (! $force) {
            $latest = ScheduleConfirmation::query()->where('group_id', $group->id)->latest('id')->first();
            if ($latest !== null && $latest->schedule_text_hash === $hash) {
                return false;
            }
        }

        $dm = $this->teacherDmChatId($group);
        if ($dm === null) {
            Log::warning('ScheduleConfirm: нет лички преподавателя — черновик не отправлен', [
                'group_id' => $group->id,
            ]);

            return false;
        }

        $messageId = $this->sendDraftMessage($dm, $this->draftText($html), $this->draftKeyboard($group->id), force: $force);
        if ($messageId === null) {
            return false;
        }

        ScheduleConfirmation::query()->create([
            'group_id' => $group->id,
            'teacher_id' => $group->courses()->first()?->teacher_id,
            'schedule_text_hash' => $hash,
            'status' => ScheduleConfirmation::STATUS_DRAFT,
            'draft_chat_id' => $dm,
            'draft_message_id' => $messageId,
        ]);

        return true;
    }

    /**
     * Преподаватель подтвердил: фиксируем версию и публикуем пост в общий чат.
     *
     * @param  array{user: User, role: string, teacher: ?Teacher}  $actor
     */
    public function confirm(Group $group, array $actor): void
    {
        if (! self::mayManage($group, $actor)) {
            return;
        }

        $rendered = $this->renderPost($group);
        $hash = $rendered['hash'] ?? '';

        ScheduleConfirmation::query()->create([
            'group_id' => $group->id,
            'teacher_id' => $actor['teacher']?->id,
            'actor_telegram_id' => (string) ($actor['user']->telegram_id ?? ''),
            'schedule_text_hash' => $hash,
            'status' => ScheduleConfirmation::STATUS_CONFIRMED,
            'confirmed_at' => now(),
        ]);

        // Сообщение с расписанием не трогаем (MG 02-12-2026): гаснет только
        // клавиатура, сам текст остаётся в личке — «подтверждено» уходит отдельно.
        $this->clearLatestDraftKeyboard($group);

        $dm = $this->teacherDmChatId($group);
        if ($dm !== null) {
            $this->sendDraftMessage($dm, '✅ Расписание подтверждено ('.now()->format('d.m.Y').'). Опубликовано в группе.', [], force: true);
        }

        $groupChat = (string) ($group->telegram_chat_id ?? '');
        if ($groupChat !== '' && $rendered !== null) {
            SendZapisiBotMessageJob::dispatch($groupChat, $rendered['html'], kind: 'schedule_post');
        }

        Log::info('ScheduleConfirm: confirmed', ['group_id' => $group->id, 'hash' => $hash]);
    }

    /**
     * Преподаватель отказался (будет править): гасим клавиатуру, даём шпаргалку.
     *
     * @param  array{user: User, role: string, teacher: ?Teacher}  $actor
     */
    public function decline(Group $group, array $actor): void
    {
        if (! self::mayManage($group, $actor)) {
            return;
        }

        $rendered = $this->renderPost($group);
        $hash = $rendered['hash'] ?? '';
        $dm = $this->teacherDmChatId($group);

        // Сохраняем draft_chat_id и здесь: после «Изменить» преподаватель правит
        // командами («Отмена 14.12») в той же личке, и TelegramGroupResolver
        // должен находить именно эту группу по последнему черновику, а не
        // черновик другой группы (у преподавателя их может быть несколько).
        ScheduleConfirmation::query()->create([
            'group_id' => $group->id,
            'teacher_id' => $actor['teacher']?->id,
            'actor_telegram_id' => (string) ($actor['user']->telegram_id ?? ''),
            'schedule_text_hash' => $hash,
            'status' => ScheduleConfirmation::STATUS_DECLINED,
            'declined_at' => now(),
            'draft_chat_id' => $dm,
        ]);

        // Сообщение с расписанием остаётся в личке — снимаем только клавиатуру,
        // чтобы «Подтверждаю» не жало по уже правимой версии (MG 02-12-2026).
        $this->clearLatestDraftKeyboard($group);

        if ($dm !== null) {
            $this->sendDraftMessage($dm, self::EDIT_HINT, [], force: true);
        }

        Log::info('ScheduleConfirm: declined', ['group_id' => $group->id, 'hash' => $hash]);
    }

    /** HTML поста расписания группы в нужном варианте; null — занятий нет. */
    public function scheduleHtml(Group $group, ?string $mode = null): ?string
    {
        return $this->renderPost($group, $mode)['html'] ?? null;
    }

    /**
     * Текст поста и ХЭШ ВЕРСИИ расписания (H8890).
     *
     * $mode — вариант поста (полный / следующие 4), null — auto по вехам
     * старта/финиша группы (MG 14-12-2026). Хэш всегда считается по ПОЛНОМУ тексту: он удостоверяет
     * версию расписания, а не выбранный вариант поста, иначе смена варианта
     * выглядела бы как новая версия и заново спрашивала подтверждение.
     *
     * @return array{html: string, hash: string}|null
     */
    private function renderPost(Group $group, ?string $mode = null): ?array
    {
        $post = FullSchedulePost::forGroup($group);
        if ($post === null) {
            return null;
        }

        $mode ??= SchedulePostSender::modeForGroup($group, $post);
        $html = $mode === SchedulePostSender::MODE_FULL
            ? $post->telegramHtml()
            : $post->telegramHtml(FullSchedulePost::NEXT_LESSONS);

        return ['html' => $html, 'hash' => hash('sha256', $post->telegramHtml())];
    }

    private function draftText(string $html): string
    {
        return "Проверьте расписание. «Подтверждаю» — оно уйдёт в группу; «Изменить» — поправите командами.\n\n".$html;
    }

    /**
     * @return list<list<array{text: string, callback_data: string}>>
     */
    private function draftKeyboard(int $groupId): array
    {
        return [[
            ['text' => '✅ Подтверждаю', 'callback_data' => self::CALLBACK_CONFIRM.$groupId],
            ['text' => '✏️ Изменить', 'callback_data' => self::CALLBACK_EDIT.$groupId],
        ]];
    }

    /** Снять инлайн-клавиатуру с последнего черновика, текст сообщения не трогая. */
    private function clearLatestDraftKeyboard(Group $group): void
    {
        $latest = ScheduleConfirmation::query()
            ->where('group_id', $group->id)
            ->whereNotNull('draft_chat_id')
            ->whereNotNull('draft_message_id')
            ->latest('id')
            ->first();

        if ($latest === null) {
            return;
        }

        $this->clearKeyboard((string) $latest->draft_chat_id, (int) $latest->draft_message_id);
    }

    /** @param  list<list<array{text: string, callback_data: string}>>  $keyboard */
    private function sendDraftMessage(string $chatId, string $text, array $keyboard, bool $force = false): ?int
    {
        // force (явная команда «правка расписания») шлёт всегда: дедуп по тексту
        // защищает свип от повторов, а не блокирует явный запрос преподавателя.
        if (! $force && ! TelegramSendGuard::claim($chatId, $text)) {
            return null;
        }

        $token = $this->botToken();
        if ($token === '') {
            return null;
        }

        try {
            $response = Http::connectTimeout(5)->timeout(15)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
                'reply_markup' => json_encode(['inline_keyboard' => $keyboard], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('ScheduleConfirm: transport failure, retry suppressed to avoid duplicate', [
                'chat_id' => $chatId,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful() || ! ($response->json('ok') ?? false)) {
            if (! $force) {
                TelegramSendGuard::release($chatId, $text);
            }
            Log::warning('ScheduleConfirm: Telegram sendMessage error', [
                'chat_id' => $chatId,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 200),
            ]);

            return null;
        }

        $messageId = $response->json('result.message_id');

        return is_numeric($messageId) ? (int) $messageId : null;
    }

    /** Снять инлайн-клавиатуру, не меняя текст сообщения (editMessageReplyMarkup). */
    private function clearKeyboard(string $chatId, int $messageId): void
    {
        $token = $this->botToken();
        if ($token === '') {
            return;
        }

        try {
            Http::connectTimeout(5)->timeout(15)->post("https://api.telegram.org/bot{$token}/editMessageReplyMarkup", [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'reply_markup' => json_encode(['inline_keyboard' => []], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('ScheduleConfirm: Telegram editMessageReplyMarkup error', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function botToken(): string
    {
        $zapisi = (string) (MarketingSetting::cached()?->zapisi_bot_token ?? '');
        if ($zapisi !== '') {
            return $zapisi;
        }

        return (string) (config('services.telegram.student_bot_token')
            ?: config('services.telegram.bot_token')
            ?: '');
    }
}
