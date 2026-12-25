<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Models\ChatMessage;
use App\Models\SupportAiReplyEvent;
use App\Models\SupportAnswerSuggestion;
use App\Models\TelegramSupportMessage;
use Illuminate\Support\Carbon;

/**
 * Ответили ли уже на вопрос, к которому заведён черновик.
 *
 * Кураторы отвечают в Telegram руками, и черновик об этом не узнаёт: он остаётся
 * pending, а очередь предлагает отправить студенту второй ответ. На проде
 * 25-12-2026 так выглядело большинство черновиков очереди.
 *
 * Ошибка в две стороны стоит разного. Лишний черновик на экране — секунда
 * внимания; спрятанный вопрос без ответа — потерянный студент. Поэтому ответом
 * НЕ считается то, что человек на этот вопрос не писал:
 *  - автоприветствие аккаунта («Намо намах!» приходит через 0–2 секунды);
 *  - «приняли, ответим» и автоматические волны (долги, клуб, приглашения);
 *  - рассылка: тот же длинный текст в несколько чатов за сутки;
 *  - недоставленное исходящее;
 *  - в группе — любая реплика, кроме прямого ответа на сообщение студента.
 */
final class SupportDraftReplyLookup
{
    /** Быстрее человек не прочтёт вопрос и не напишет ответ. */
    private const AUTO_GREETING_SECONDS = 3;

    /** Короткие «Да» и «Спасибо» совпадают в разных чатах и без рассылки. */
    private const BROADCAST_MIN_LENGTH = 40;

    /** Столько ДРУГИХ чатов с тем же текстом делают сообщение рассылкой. */
    private const BROADCAST_MIN_OTHER_CHATS = 2;

    /**
     * Первый ответ студенту после вопроса; null — ответа не было (или
     * источник черновика потерян, и судить не о чем).
     *
     * @return array{at: ?Carbon, text: string}|null
     */
    public function replyTo(SupportAnswerSuggestion $draft): ?array
    {
        return match ($draft->source_type) {
            SupportAnswerSuggestion::SOURCE_TELEGRAM_SUPPORT_MESSAGE => $this->telegramReply((int) $draft->source_id),
            SupportAnswerSuggestion::SOURCE_CHAT_MESSAGE => $this->webReply((int) $draft->source_id),
            default => null,
        };
    }

    /** @return array{at: ?Carbon, text: string}|null */
    private function telegramReply(int $sourceId): ?array
    {
        $question = TelegramSupportMessage::query()->find($sourceId);

        if ($question?->sent_at === null) {
            return null;
        }

        $later = TelegramSupportMessage::query()
            ->where('telegram_support_chat_id', $question->telegram_support_chat_id)
            ->where('direction', 'outgoing')
            ->where('sent_at', '>=', $question->sent_at)
            ->orderBy('sent_at')
            ->orderBy('id')
            ->lazy(50);

        foreach ($later as $message) {
            if ($this->isAnswer($message, $question)) {
                return ['at' => $message->sent_at, 'text' => (string) $message->text];
            }
        }

        return null;
    }

    private function isAnswer(TelegramSupportMessage $message, TelegramSupportMessage $question): bool
    {
        $payload = is_array($message->raw_payload) ? $message->raw_payload : [];

        if (! empty($payload['delivery_failed_at'])) {
            return false;
        }

        $repliesToQuestion = (int) ($payload['reply_to_msg_id'] ?? 0) === (int) $question->telegram_message_id;

        // У групп отрицательный telegram_chat_id: там пишут всем сразу.
        if ((int) $question->telegram_chat_id < 0 && ! $repliesToQuestion) {
            return false;
        }

        if ($message->responder_type === 'ai') {
            return ($payload['via'] ?? null) === SupportDmAutoReply::VIA && ! $this->isAck($message);
        }

        // Прямой ответ на сообщение студента — ответ, как бы быстро он ни пришёл.
        if ($repliesToQuestion) {
            return true;
        }

        // Наш собственный исходящий текст (хелпдеск) автоприветствием не бывает.
        if (! isset($payload['via'])
            && $question->sent_at->diffInSeconds($message->sent_at) < self::AUTO_GREETING_SECONDS) {
            return false;
        }

        return ! $this->isBroadcast($message);
    }

    private function isAck(TelegramSupportMessage $message): bool
    {
        return SupportAiReplyEvent::query()
            ->where('telegram_support_message_id', $message->id)
            ->where('event_type', SupportDmAutoReply::EVENT_SENT)
            ->where('meta->kind', 'ack')
            ->exists();
    }

    private function isBroadcast(TelegramSupportMessage $message): bool
    {
        $text = (string) $message->text;

        if (mb_strlen($text) < self::BROADCAST_MIN_LENGTH) {
            return false;
        }

        return TelegramSupportMessage::query()
            ->where('direction', 'outgoing')
            ->whereBetween('sent_at', [
                $message->sent_at->copy()->subDay(),
                $message->sent_at->copy()->addDay(),
            ])
            ->where('telegram_support_chat_id', '!=', $message->telegram_support_chat_id)
            ->where('text', $text)
            ->distinct()
            ->count('telegram_support_chat_id') >= self::BROADCAST_MIN_OTHER_CHATS;
    }

    /** @return array{at: ?Carbon, text: string}|null */
    private function webReply(int $sourceId): ?array
    {
        $question = ChatMessage::query()->find($sourceId);

        if ($question?->support_conversation_id === null) {
            return null;
        }

        // Роль bot сюда не входит: сообщение бота вопрос к куратору не закрывает.
        $reply = ChatMessage::query()
            ->where('support_conversation_id', $question->support_conversation_id)
            ->where('role', 'curator')
            ->where('is_proactive', false)
            ->where('id', '>', $question->id)
            ->orderBy('id')
            ->first();

        return $reply === null ? null : ['at' => $reply->created_at, 'text' => (string) $reply->text];
    }
}
