<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportContact;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\Support\SupportReplyService;
use App\Support\FormulaGuard;
use App\Support\MessagePlaceholders;
use App\Support\Roles;
use App\Support\TelegramSendGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Письма о клубе по подписке из личного аккаунта @rusamskrtam.
 *
 * Волна устроена так же, как debts:dm-wave: когорта — утвержденный CSV,
 * отправки не делает сама, а ставит pending-исходящие в support-очередь.
 * Увозит их ближайший заход telegram-support:sync (короткоживущий процесс —
 * единственный владелец MTProto-сессии).
 *
 * Отличия от debt-wave, продиктованные задачей:
 *  - адресат получается запросом по оплатам (положительный платеж за курс за
 *    последние N месяцев, кроме курса-членства), а не файлом от человека;
 *  - писать можно только в ЛИЧНЫЙ диалог, в котором человек сам писал в
 *    аккаунт: группы не трогаем, чат без входящего сообщения не трогаем;
 *  - согласие на рекламную рассылку (wants_messenger_announcements) обязательно,
 *    как и отказ от служебных аккаунтов и уже действующей платной подписки;
 *  - аккаунт-отправитель задается явно (по умолчанию support — живая сессия
 *
 *    @rusamskrtam), чтобы не попасть в Telegram Business с закрытым окном.
 */
final class ClubDmWave
{
    /** Маркер источника в raw_payload.via — по нему видно, что это волна. */
    public const VIA = 'club_dm_wave';

    /** @var array{club:int, top:int}|null */
    private ?array $monthlyPrices = null;

    public function __construct(private readonly SupportReplyService $replies) {}

    /**
     * Сухой срез когорты: все плательщики и причина, по которой человек попал
     * в «готов» или не попал. Ничего не пишет.
     *
     * @return array{
     *     months:int,
     *     since:string,
     *     account_name:string,
     *     account_id:int|null,
     *     payers:int,
     *     ready:list<array{uid:int, chat_id:int, name:string, greeting:string}>,
     *     excluded:list<array{uid:int, name:string, reason:string}>,
     *     counts:array<string,int>
     * }
     */
    public function snapshot(?int $months = null): array
    {
        $months = max(1, $months ?? (int) config('club_dm.months', 6));
        $since = now()->subMonths($months);
        $payers = $this->payers($since);
        $activePaidIds = $this->activePaidMembershipIds($payers);
        [$chatsByUser, $chats, $incoming] = $this->chatIndex($payers);

        $counts = [
            'payers' => $payers->count(),
            'ready' => 0,
            'internal' => 0,
            'active_member' => 0,
            'no_consent' => 0,
            'no_chat' => 0,
            'no_private_chat' => 0,
            'no_inbound' => 0,
        ];
        $ready = [];
        $excluded = [];

        foreach ($payers as $user) {
            if ($this->isInternal($user)) {
                $counts['internal']++;
                $excluded[] = $this->excludedRow($user, 'internal');

                continue;
            }

            if (in_array((int) $user->id, $activePaidIds, true)) {
                $counts['active_member']++;
                $excluded[] = $this->excludedRow($user, 'active_member');

                continue;
            }

            if (! (bool) $user->wants_messenger_announcements) {
                $counts['no_consent']++;
                $excluded[] = $this->excludedRow($user, 'no_consent');

                continue;
            }

            $userChats = collect($chatsByUser[(int) $user->id] ?? [])
                ->map(static fn (int $chatId) => $chats->get($chatId))
                ->filter();
            $private = $userChats->filter(
                static fn (TelegramSupportChat $chat): bool => ($chat->type ?? 'private') === 'private',
            );
            $privateWithIncoming = $private->filter(
                static fn (TelegramSupportChat $chat): bool => isset($incoming[(int) $chat->id]),
            );

            if ($privateWithIncoming->isEmpty()) {
                $reason = $private->isNotEmpty()
                    ? 'no_inbound'
                    : ($userChats->isNotEmpty() ? 'no_private_chat' : 'no_chat');
                $counts[$reason]++;
                $excluded[] = $this->excludedRow($user, $reason);

                continue;
            }

            $chat = $privateWithIncoming
                ->sortByDesc(static fn (TelegramSupportChat $chat): int => $chat->last_message_at?->getTimestamp() ?? 0)
                ->first();

            $counts['ready']++;
            $ready[] = [
                'uid' => (int) $user->id,
                'chat_id' => (int) $chat->telegram_chat_id,
                'name' => (string) $user->name,
                'greeting' => (string) $user->greetingName(),
            ];
        }

        return [
            'months' => $months,
            'since' => $since->toDateTimeString(),
            'account_name' => (string) config('club_dm.account_name', 'support'),
            'account_id' => $this->accountId(),
            'payers' => $payers->count(),
            'ready' => $ready,
            'excluded' => $excluded,
            'counts' => $counts,
        ];
    }

    /**
     * Собрать и записать утверждаемую когорту (uid,chat_id,name) и список
     * невошедших с причинами. Пишет только файлы; сообщений не ставит.
     *
     * @return array{snapshot:array<string,mixed>, cohort_path:string, excluded_path:string}
     */
    public function prepare(?int $months = null, ?string $cohortPath = null, ?string $excludedPath = null): array
    {
        $snapshot = $this->snapshot($months);
        $cohortPath = $cohortPath ?: (string) config('club_dm.cohort_path');
        $excludedPath = $excludedPath ?: (string) config('club_dm.excluded_path');

        $this->ensureParentDirectory($cohortPath);
        $fh = fopen($cohortPath, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Не удалось открыть когорту на запись: '.$cohortPath);
        }
        fwrite($fh, "uid,chat_id,name\n");
        foreach ($snapshot['ready'] as $row) {
            fputcsv($fh, FormulaGuard::row([$row['uid'], $row['chat_id'], $row['name']]));
        }
        fclose($fh);

        $this->ensureParentDirectory($excludedPath);
        $fh = fopen($excludedPath, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Не удалось открыть список невошедших на запись: '.$excludedPath);
        }
        fwrite($fh, "uid,name,reason\n");
        foreach ($snapshot['excluded'] as $row) {
            fputcsv($fh, FormulaGuard::row([$row['uid'], $row['name'], $row['reason']]));
        }
        fclose($fh);

        return [
            'snapshot' => $snapshot,
            'cohort_path' => $cohortPath,
            'excluded_path' => $excludedPath,
        ];
    }

    /** @return list<array{key:string, uid:int, chat_id:int}> */
    public function cohort(?string $path = null): array
    {
        $path = $path ?: (string) config('club_dm.cohort_path');
        if (! is_file($path)) {
            return [];
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }

        $header = fgetcsv($fh, 0, ',');
        if ($header === false) {
            fclose($fh);

            return [];
        }

        $cols = array_map(static fn ($h): string => mb_strtolower(trim((string) $h)), $header);
        $uidIdx = array_search('uid', $cols, true);
        $chatIdx = array_search('chat_id', $cols, true);

        if ($uidIdx === false || $chatIdx === false) {
            fclose($fh);

            return [];
        }

        $rows = [];
        $seen = [];
        while (($line = fgetcsv($fh, 0, ',')) !== false) {
            $uid = (int) ($line[$uidIdx] ?? 0);
            $chatId = (int) ($line[$chatIdx] ?? 0);
            if ($uid <= 0 || $chatId <= 0) {
                continue;
            }
            $key = $uid.':'.$chatId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = ['key' => $key, 'uid' => $uid, 'chat_id' => $chatId];
        }
        fclose($fh);

        return $rows;
    }

    /**
     * Один прогон по утвержденной когорте. Без $apply ничего не ставит в
     * очередь (этот режим нужен тестам и ручному просмотру).
     *
     * @return array{queued:int, skipped:int, rows:list<array<string,mixed>>, empty:bool}
     */
    public function run(bool $apply, int $limit, ?string $cohortPath = null): array
    {
        $cohort = $this->cohort($cohortPath);
        if ($cohort === []) {
            return ['queued' => 0, 'skipped' => 0, 'rows' => [], 'empty' => true];
        }

        $limit = max(1, $limit);
        $state = $this->state();
        $stats = ['queued' => 0, 'skipped' => 0, 'rows' => [], 'empty' => false];
        $attempted = 0;
        $accountId = null;

        foreach ($cohort as $row) {
            if ($attempted >= $limit) {
                break;
            }

            if (isset($state[$row['key']])) {
                $stats['skipped']++;

                continue;
            }

            $user = User::query()->find($row['uid']);
            if ($user === null) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'no_user'];

                continue;
            }

            if ($this->isInternal($user)) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'internal'];

                continue;
            }

            if ($this->hasActivePaidMembership($user)) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'active_member'];

                continue;
            }

            if (! (bool) $user->wants_messenger_announcements) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'no_consent'];

                continue;
            }

            $chat = TelegramSupportChat::query()
                ->where('telegram_chat_id', $row['chat_id'])
                ->first();

            if ($chat === null) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'no_chat'];

                continue;
            }

            if (($chat->type ?? 'private') !== 'private') {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'not_private'];

                continue;
            }

            if (! $this->chatLinkedToUser($chat, $user)) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'chat_changed'];

                continue;
            }

            if (! $chat->messages()->where('direction', 'incoming')->exists()) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'no_inbound'];

                continue;
            }

            // Ошибка цены — общая для всех писем (цены читаются из активных
            // тарифов один раз). Молча пропускать получателей с render_error
            // нельзя: сломанный прайс должен провалить прогон, а не изобразить
            // «поставлено 0».
            $text = $this->render($user);

            if (! $apply) {
                $attempted++;
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'would_send', 'text' => $text];

                continue;
            }

            if ($accountId === null) {
                $accountId = $this->accountId();
                if ($accountId === null) {
                    throw new RuntimeException('Аккаунт отправителя не найден или выключен: '
                        .(string) config('club_dm.account_name', 'support'));
                }
            }

            if (! TelegramSendGuard::claim((string) $row['chat_id'], $text)) {
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'suppressed'];

                continue;
            }

            $message = $this->replies->queueAutomatedDmToChat($chat, $text, self::VIA, $accountId);
            if ($message === null) {
                TelegramSendGuard::release((string) $row['chat_id'], $text);
                $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'queue_failed'];

                continue;
            }

            $attempted++;
            $stats['queued']++;
            $state[$row['key']] = [
                'at' => now()->toIso8601String(),
                'message_id' => (int) $message->id,
                'status' => 'queued',
                'uid' => (int) $row['uid'],
                'chat_id' => (int) $row['chat_id'],
            ];
            $this->persist($state);
            $stats['rows'][] = ['uid' => $row['uid'], 'status' => 'queued'];
        }

        return $stats;
    }

    /**
     * Живое состояние поставленных сообщений: pending / delivered / failed.
     *
     * @return array{state:int, cohort:int, not_queued:int, delivered:int, pending:int, failed:int, missing:int}
     */
    public function status(?string $cohortPath = null): array
    {
        $state = $this->state();
        $messageIds = array_values(array_filter(array_map(
            static fn (array $entry): int => (int) ($entry['message_id'] ?? 0),
            $state,
        )));
        $messages = $messageIds === []
            ? collect()
            : TelegramSupportMessage::query()->whereIn('id', $messageIds)->get()->keyBy('id');
        $maxAttempts = max(1, (int) config('services.telegram_support.pending_delivery_max_attempts', 3));

        $counts = ['delivered' => 0, 'pending' => 0, 'failed' => 0, 'missing' => 0];
        foreach ($state as $entry) {
            $message = $messages->get((int) ($entry['message_id'] ?? 0));
            if ($message === null) {
                $counts['missing']++;

                continue;
            }
            $payload = is_array($message->raw_payload) ? $message->raw_payload : [];
            $pending = array_key_exists('pending_delivery', $payload) && (bool) $payload['pending_delivery'];
            if (! $pending) {
                $counts['delivered']++;

                continue;
            }
            $failed = ! empty($payload['delivery_failed_at'])
                || (int) ($payload['delivery_attempts'] ?? 0) >= $maxAttempts;
            $counts[$failed ? 'failed' : 'pending']++;
        }

        $cohort = $this->cohort($cohortPath);
        $notQueued = 0;
        foreach ($cohort as $row) {
            if (! isset($state[$row['key']])) {
                $notQueued++;
            }
        }

        return [
            'state' => count($state),
            'cohort' => count($cohort),
            'not_queued' => $notQueued,
            'delivered' => $counts['delivered'],
            'pending' => $counts['pending'],
            'failed' => $counts['failed'],
            'missing' => $counts['missing'],
        ];
    }

    /** Персональный текст для готового адресата. */
    public function render(User $user): string
    {
        $prices = $this->monthlyPrices();
        $replacements = MessagePlaceholders::forUser($user);
        $replacements['{link}'] = (string) config('club_dm.link');
        $replacements['{price_club}'] = number_format($prices['club'], 0, '.', ' ');
        $replacements['{price_top}'] = number_format($prices['top'], 0, '.', ' ');

        return MessagePlaceholders::render((string) config('club_dm.template'), $replacements);
    }

    /** @return array{club:int, top:int} */
    private function monthlyPrices(): array
    {
        if ($this->monthlyPrices !== null) {
            return $this->monthlyPrices;
        }

        $courseId = Course::query()
            ->where('slug', (string) config('membership.club.course_slug', 'club'))
            ->value('id');
        $prices = [];

        foreach (['club', 'top'] as $tier) {
            $price = null;
            if ($courseId !== null) {
                $price = Tariff::query()
                    ->where('course_id', $courseId)
                    ->where('membership_tier', $tier)
                    ->where('membership_months', 1)
                    ->where('is_active', true)
                    ->orderBy('price')
                    ->value('price');
            }
            if ($price === null) {
                $fallback = config("membership.tiers.{$tier}.monthly_price");
                if (is_numeric($fallback)) {
                    $price = $fallback;
                }
            }
            if ($price === null || (float) $price <= 0) {
                throw new RuntimeException('Нет месячной цены для тарифа '.$tier.' — письмо не отправляем.');
            }
            $prices[$tier] = (int) round((float) $price);
        }

        return $this->monthlyPrices = $prices;
    }

    /** @return Collection<int, User> */
    private function payers(Carbon $since): Collection
    {
        $clubCourseId = Course::query()
            ->where('slug', (string) config('membership.club.course_slug', 'club'))
            ->value('id');

        $query = Payment::query()
            ->whereIn('status', Payment::PAID_STATUSES)
            ->where('created_at', '>=', $since)
            ->whereNotNull('user_id')
            ->whereNotNull('course_id')
            ->where('amount', '>', 0)
            ->whereNull('refund_of_payment_id');

        if ($clubCourseId !== null) {
            $query->where('course_id', '!=', $clubCourseId);
        }

        $userIds = $query->distinct()->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return $userIds === []
            ? collect()
            : User::query()->whereIn('id', $userIds)->orderBy('id')->get();
    }

    /** @param Collection<int, User> $users @return list<int> */
    private function activePaidMembershipIds(Collection $users): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        return ClubMembership::query()
            ->active()
            ->whereIn('user_id', $users->pluck('id')->all())
            ->get()
            ->filter(static fn (ClubMembership $m): bool => $m->tier_code !== MembershipTier::Free)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function hasActivePaidMembership(User $user): bool
    {
        return ClubMembership::query()
            ->active()
            ->where('user_id', $user->id)
            ->get()
            ->contains(static fn (ClubMembership $m): bool => $m->tier_code !== MembershipTier::Free);
    }

    /**
     * @param  Collection<int, User>  $users
     * @return array{0:array<int,list<int>>, 1:Collection<int,TelegramSupportChat>, 2:array<int,bool>}
     */
    private function chatIndex(Collection $users): array
    {
        $userIds = $users->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $byUser = [];

        if ($userIds !== []) {
            foreach (TelegramSupportContact::query()
                ->whereIn('linked_user_id', $userIds)
                ->whereNotNull('telegram_support_chat_id')
                ->get(['linked_user_id', 'telegram_support_chat_id']) as $contact) {
                $byUser[(int) $contact->linked_user_id][] = (int) $contact->telegram_support_chat_id;
            }
            foreach (TelegramSupportChat::query()
                ->whereIn('linked_user_id', $userIds)
                ->get(['id', 'linked_user_id']) as $chat) {
                $byUser[(int) $chat->linked_user_id][] = (int) $chat->id;
            }
        }

        foreach ($byUser as $uid => $ids) {
            $byUser[$uid] = array_values(array_unique($ids));
        }

        $chatIds = [];
        foreach ($byUser as $ids) {
            $chatIds = array_merge($chatIds, $ids);
        }
        $chatIds = array_values(array_unique($chatIds));
        $chats = $chatIds === []
            ? collect()
            : TelegramSupportChat::query()->whereIn('id', $chatIds)->get()->keyBy('id');
        $incoming = [];
        if ($chatIds !== []) {
            $incoming = TelegramSupportMessage::query()
                ->whereIn('telegram_support_chat_id', $chatIds)
                ->where('direction', 'incoming')
                ->distinct()
                ->pluck('telegram_support_chat_id')
                ->mapWithKeys(static fn ($id): array => [(int) $id => true])
                ->all();
        }

        return [$byUser, $chats, $incoming];
    }

    private function isInternal(User $user): bool
    {
        $role = (string) ($user->role ?? '');

        return (bool) $user->is_admin
            || $user->teacher_id !== null
            || in_array($role, array_merge(Roles::staff(), [Roles::TEACHER]), true);
    }

    private function chatLinkedToUser(TelegramSupportChat $chat, User $user): bool
    {
        if ((int) $chat->linked_user_id === (int) $user->id) {
            return true;
        }

        return TelegramSupportContact::query()
            ->where('telegram_support_chat_id', $chat->id)
            ->where('linked_user_id', $user->id)
            ->exists();
    }

    private function accountId(): ?int
    {
        $name = (string) config('club_dm.account_name', 'support');
        $id = TelegramSupportAccount::query()
            ->where('name', $name)
            ->where('is_enabled', true)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return array{uid:int, name:string, reason:string} */
    private function excludedRow(User $user, string $reason): array
    {
        return ['uid' => (int) $user->id, 'name' => (string) $user->name, 'reason' => $reason];
    }

    /** @return array<string, array{at:string, message_id:int|null, status:string}> */
    private function state(): array
    {
        $path = (string) config('club_dm.state_path');
        if (! is_file($path)) {
            return [];
        }

        $raw = json_decode((string) file_get_contents($path), true);

        return is_array($raw) ? $raw : [];
    }

    /** @param array<string, array<string,mixed>> $state */
    private function persist(array $state): void
    {
        $path = (string) config('club_dm.state_path');
        $this->ensureParentDirectory($path);
        file_put_contents(
            $path,
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            LOCK_EX,
        );
    }

    private function ensureParentDirectory(string $path): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('Не удалось создать каталог: '.$dir);
        }
    }
}
