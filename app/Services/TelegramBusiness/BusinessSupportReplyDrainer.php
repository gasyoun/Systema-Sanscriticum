<?php

declare(strict_types=1);

namespace App\Services\TelegramBusiness;

use App\Models\TelegramBusinessConnection;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportMessage;
use App\Services\Support\Concerns\TracksPendingDelivery;
use App\Services\Support\PendingSupportReplyDrainer;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * H5065 — досыл ответов полосы Telegram Business ОТ ИМЕНИ аккаунта.
 *
 * Устройство намеренно повторяет MadelineProto-дренаж
 * ({@see PendingSupportReplyDrainer}) в той части, которая
 * про признак «ждёт доставки», и отличается ровно в одном: там доставку
 * выполняет живая MTProto-сессия внутри процесса синка, а здесь — обычный
 * HTTPS-вызов Bot API, поэтому дренаж может жить и в очереди, и в кроне.
 * Общий контракт pending вынесен в {@see TracksPendingDelivery}.
 *
 * ОТКУДА БЕРЁТСЯ ПРАВО ОТВЕТИТЬ. Параметр `business_connection_id` не лежит на
 * чате (схему support-таблиц полоса не трогает). Он восстанавливается из
 * подключения, которое ПРИНЕСЛО вопрос студента: у входящего business_message
 * этот id записан в raw_payload. Поэтому очередь ответов неотделима от истории
 * входящих — если бы права кэшировались на чате, отзыв can_reply владельцем
 * остался бы незамеченным.
 */
final class BusinessSupportReplyDrainer
{
    use TracksPendingDelivery;

    /**
     * Окно бизнес-полосы: Telegram не доставит сообщение пользователю через
     * business connection, если тот давно не писал (прод, 14-10-2026: ответ на
     * вопрос шестидневной давности трижды упал с этим кодом; автответы в тот же
     * чат минутной давности уходят штатно). Навсегда — ретраи бессмысленны.
     */
    protected const WINDOW_CLOSED_ERROR = 'BUSINESS_PEER_USAGE_MISSING';

    public function __construct(
        private readonly TelegramBusinessSender $sender,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('features.telegram_business_bot', false);
    }

    /**
     * @return array{attempted: int, delivered: int, failed: int, skipped: int, window_closed: int}
     */
    public function drain(): array
    {
        $stats = ['attempted' => 0, 'delivered' => 0, 'failed' => 0, 'skipped' => 0, 'window_closed' => 0];

        if (! $this->isEnabled()) {
            return $stats;
        }

        $account = $this->account();
        if ($account === null) {
            return $stats;
        }

        $batch = max(1, (int) config('services.telegram_business.pending_delivery_batch', 20));
        $maxAttempts = max(1, (int) config('services.telegram_business.pending_delivery_max_attempts', 3));

        foreach ($this->pendingOutgoing((int) $account->id, $batch) as $message) {
            $payload = $message->raw_payload ?? [];

            // Исчерпал попытки — ждём ручного досыла: он снимает пометку и
            // обнуляет счётчик. Иначе безнадёжный чат перемалывался бы каждую
            // минуту.
            if ((int) ($payload['delivery_attempts'] ?? 0) >= $maxAttempts) {
                $stats['skipped']++;

                continue;
            }

            $connectionId = $this->connectionIdFor($message);
            if ($connectionId === null) {
                $stats['failed']++;
                $this->markAttemptFailed(
                    $message,
                    $payload,
                    new RuntimeException('нет business_connection_id у чата: полоса не знает, от чьего имени отвечать'),
                    $maxAttempts,
                );

                continue;
            }

            $connection = TelegramBusinessConnection::usable($connectionId);
            if ($connection === null) {
                $stats['failed']++;
                $this->markAttemptFailed(
                    $message,
                    $payload,
                    new RuntimeException('подключение '.$connectionId.' не готово: is_enabled/can_reply сняты владельцем'),
                    $maxAttempts,
                );

                continue;
            }

            $stats['attempted']++;

            $replyTo = isset($payload['reply_to_msg_id']) ? (int) $payload['reply_to_msg_id'] : null;
            $result = $this->sender->send(
                $connectionId,
                (int) $message->telegram_chat_id,
                (string) $message->text,
                $replyTo && $replyTo > 0 ? $replyTo : null,
            );

            if ($result['status'] === 'suppressed') {
                // Кто-то уже отправил этот текст в этот чат: не ошибка, не
                // дубль, ничего не помечаем — следующая досылка увидит то же.
                $stats['attempted']--;

                continue;
            }

            if ($result['status'] === 'ok') {
                $this->markDelivered($message, $payload, $result['message_id']);
                $stats['delivered']++;

                continue;
            }

            if ($result['status'] === 'error' && $result['telegram_error'] === self::WINDOW_CLOSED_ERROR) {
                $this->markWindowClosed($message, $payload, $account, $maxAttempts);
                $stats['window_closed']++;

                continue;
            }

            $stats['failed']++;
            $this->markAttemptFailed($message, $payload, new RuntimeException((string) $result['error']), $maxAttempts);
        }

        if ($stats['delivered'] > 0 || $stats['failed'] > 0) {
            Log::info('Досыл ответов полосы Telegram Business', $stats);
        }

        return $stats;
    }

    private function account(): ?TelegramSupportAccount
    {
        $name = (string) config('services.telegram_business.account_name', 'telegram-business');

        return TelegramSupportAccount::query()->where('name', $name)->first();
    }

    /**
     * Ответ, который бизнес-полоса не доставит НИКОГДА (см. WINDOW_CLOSED_ERROR).
     * Пытки ретраями бессмысленны, «Доставить» у куратора — ложная надежда, а
     * человек ответа так и не видит.
     *
     * Строка помечается window_closed с человеческой ошибкой, автопопытки
     * останавливаются (pending_delivery остаётся true — после ответа студента
     * куратор может дослать вручную), а если у бизнес-аккаунта есть фолбэк —
     * аккаунт с ТЕМ ЖЕ файлом сессии — строка передаётся ему: ближайший заход
     * `telegram-support:sync` доставит ответ по MTProto в тот же диалог, от
     * имени той же персоны, без всякого окна.
     *
     * @param  array<string, mixed>  $payload
     */
    private function markWindowClosed(
        TelegramSupportMessage $message,
        array $payload,
        TelegramSupportAccount $account,
        int $maxAttempts,
    ): void {
        $fallbackId = $this->fallbackAccountId($account);

        if ($fallbackId !== null) {
            $payload['business_window_fallback'] = [
                'from_account_id' => (int) $message->telegram_support_account_id,
                'at' => now()->toIso8601String(),
            ];
        }

        $payload['delivery_window_closed'] = true;
        $payload['delivery_window_closed_at'] = now()->toIso8601String();
        $payload['delivery_attempts'] = $fallbackId !== null
            ? 0
            : max((int) ($payload['delivery_attempts'] ?? 0), $maxAttempts);
        $payload['delivery_failed_at'] = now()->toIso8601String();
        $payload['delivery_error'] = $fallbackId !== null
            ? 'Окно бизнес-полосы закрыто (студент давно не писал) — ответ передан юзербот-полосе: доставит от имени того же аккаунта в ближайший заход синка.'
            : 'Окно бизнес-полосы закрыто: студент давно не писал, Telegram доставить не даст. Ответьте вручную в Telegram от имени аккаунта поддержки.';

        $attributes = ['raw_payload' => $payload];

        if ($fallbackId !== null) {
            $attributes['telegram_support_account_id'] = $fallbackId;
        }

        $message->forceFill($attributes)->save();

        Log::info('Окно бизнес-полосы закрыто — ответ снят с ретраев', [
            'message_id' => $message->id,
            'chat_id' => $message->telegram_chat_id,
            'fallback_account_id' => $fallbackId,
        ]);
    }

    /**
     * Аккаунт-фолбэк для «закрытых окон». Условие жёсткое и сознательное: тот же
     * ФАЙЛ сессии, что у бизнес-аккаунта — то есть та же персона Telegram и тот
     * же диалог студента. Передать строку аккаунту с чужой сессией значило бы
     * написать студенту от аккаунта, которого он не звал.
     */
    private function fallbackAccountId(TelegramSupportAccount $account): ?int
    {
        $name = trim((string) config('services.telegram_business.window_fallback_account', 'support'));

        if ($name === '' || $name === $account->name) {
            return null;
        }

        $fallback = TelegramSupportAccount::query()
            ->where('name', $name)
            ->where('is_enabled', true)
            ->first();

        if ($fallback === null) {
            return null;
        }

        $fallbackSession = trim((string) $fallback->session_path);
        $ownSession = trim((string) $account->session_path);

        if ($fallbackSession === '' || $ownSession === '' || $fallbackSession !== $ownSession) {
            return null;
        }

        return $fallback->id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function connectionIdFor(TelegramSupportMessage $message, array $payload = []): ?string
    {
        $payload = $payload === [] ? ($message->raw_payload ?? []) : $payload;

        $own = (string) ($payload['business_connection_id'] ?? '');
        if ($own !== '') {
            return $own;
        }

        // Право ответить выводится из подключения, которое принесло вопрос
        // студента: смотрим последние входящие этого чата. Ограничение окном в
        // 20 строк — чтобы длинный чат не тянул всю историю на каждый досыл.
        //
        // Только входящие САМОЙ полосы: чат общий с MTProto-аккаунтом, и его синк
        // досыпает историю переписки со свежими id. 30-09-2026 такая досыпка
        // вытеснила из окна единственное business-входящее — ответ трижды упал с
        // «нет business_connection_id у чата» и застрял.
        return TelegramSupportMessage::query()
            ->where('telegram_support_chat_id', $message->telegram_support_chat_id)
            ->where('telegram_support_account_id', $message->telegram_support_account_id)
            ->where('direction', 'incoming')
            ->whereNotNull('raw_payload')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(static fn (TelegramSupportMessage $m): string => (string) (($m->raw_payload ?? [])['business_connection_id'] ?? ''))
            ->first(static fn (string $id): bool => $id !== '');
    }
}
