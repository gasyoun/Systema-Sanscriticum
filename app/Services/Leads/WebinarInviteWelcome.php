<?php

declare(strict_types=1);

namespace App\Services\Leads;

use App\Models\LandingBot;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Services\Messaging\DeliveryChannelManager;
use App\Services\Messaging\TelegramDeliveryChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Первое сообщение в боте после привязки чата к заявке на предстоящий вебинар:
 * когда эфир и ссылка для входа. До 16-12-2026 бот на таком лендинге молчал до
 * окна магнита («за N минут до старта»), а лидам без email ссылка была вообще
 * недоступна.
 *
 * Вызывается из webhook-jobs только при ПЕРВОЙ привязке chat_id (дедуп
 * перепривязки — тот же приём, что WaitlistWelcome). В открытом окне магнита
 * не шлём: ссылку везёт сам магнит с подписью.
 */
final class WebinarInviteWelcome
{
    public static function sendIfFreshlyBound(Lead $lead, string $channelName, string $userIdInChannel, DeliveryChannelManager $channels): void
    {
        $landing = $lead->landingPage;

        if (! $landing || ! $landing->canSendWebinarInvite() || ! $landing->hasScheduledWebinar()) {
            return;
        }

        // Вебинар закончился (старт + грейс) — приглашать уже некуда.
        if ($landing->magnetWindowClosesAt()?->isPast() ?? true) {
            return;
        }

        // В открытом окне ссылку везёт магнит с подписью — вторым сообщением не дублируем.
        if ($landing->hasLeadMagnet() && $landing->isMagnetWindowOpen()) {
            return;
        }

        $channel = $channels->get($channelName);

        // «Свой бот на лендинг»: пишет тот бот, к которому юзер реально пришёл.
        if ($channelName === 'telegram' && $channel instanceof TelegramDeliveryChannel) {
            $bot = $landing->bot;
            if ($bot && $bot instanceof LandingBot && $bot->isUsable()) {
                $channel = $channel->usingCredentials($bot->tg_bot_token, $bot->tg_bot_username);
            }
        }

        try {
            $channel->sendMessage($userIdInChannel, self::text($landing));
        } catch (\Throwable $e) {
            // Привязка уже записана; письмо-приглашение лиду с email уйдёт само
            // (webinar:send-invites). Валить вебхук из-за одного сообщения не будем.
            Log::warning('WebinarInviteWelcome: не удалось отправить ссылку на вебинар', [
                'lead_id' => $lead->id,
                'landing_id' => $landing->id,
                'channel' => $channelName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function text(LandingPage $landing): string
    {
        $url = (string) $landing->webinar_url;

        $lines = ['Вы записаны на «'.e((string) ($landing->webinar_label ?: 'Бесплатный вебинар')).'».'];

        if ($landing->webinar_date) {
            $lines[] = 'Когда: '.self::when($landing->webinar_date).'.';
        }

        $lines[] = 'Ссылка на эфир: <a href="'.e($url).'">'.e($url).'</a>';
        $lines[] = 'Сохраните это сообщение — ссылка будет действовать в день вебинара.';

        return implode("\n\n", $lines);
    }

    /** «суббота, 16 января 2027, 19:00 МСК» — локаль задана явно, независимо от глобальной. */
    private static function when(Carbon $date): string
    {
        return $date->copy()->locale('ru')->translatedFormat('l, d F Y, H:i').' МСК';
    }
}
