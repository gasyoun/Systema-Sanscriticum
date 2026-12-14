<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\CourseWaitlistItem;
use App\Models\MarketingSetting;
use App\Models\User;
use App\Models\WaitlistVote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ждун в @samskrte_bot (MG 04-10-2026: функции ждуна — дублировать в бот,
 * кому как удобнее). Зеркало сайт-механики /online/zhdun: те же
 * CourseWaitlistItem/WaitlistVote, тот же registered-only рулинг
 * (MG 31-08-2026) — голос привязан к cabinet-юзеру через users.telegram_id,
 * непривязанный чат получает инструкцию привязки и голоса не оставляет.
 *
 * Обрабатывает /zhdun, /zhdun-stats (H6407 — только кураторский чат,
 * конвенция CuratorNotifier) и callback_query с префиксом "wl:"; вызывается
 * из ProcessTelegramMagnetUpdate только для глобального бота. Порядок шагов
 * голосования — голос сразу (wl:vote), пожелание времени мягким шагом после
 * (H6408, MG 10-10-2026: 29/37 голосов без слота). Все ответы Telegram
 * глотаются с логом — ошибка отправки не должна ронять джобу
 * (Telegram сделает свой ретрай вебхука).
 */
final class WaitlistBotService
{
    private const PAGE_SIZE = 8;

    private const CALLBACK_PREFIX = 'wl:';

    public function __construct() {}

    /** true — апдейт наш и обработан, джобе дальше идти нечего. */
    public function handleUpdate(array $update): bool
    {
        if (! config('features.waitlist_voting', false)) {
            return false;
        }

        $callback = $update['callback_query'] ?? null;
        if (is_array($callback)) {
            $this->handleCallback($callback);

            return true;
        }

        $message = $update['message'] ?? null;
        if (! is_array($message)) {
            return false;
        }

        $chatId = $message['chat']['id'] ?? null;
        if (! $chatId) {
            return false;
        }

        $text = trim((string) ($message['text'] ?? ''));
        $command = strtolower(explode('@', explode(' ', $text)[0])[0]);
        if ($command === '/zhdun') {
            $this->sendList((string) $chatId);

            return true;
        }
        if ($command === '/zhdun-stats') {
            $this->sendZhdunStats((string) $chatId);

            return true;
        }

        return false;
    }

    /** Приветствие на /start без токена: кто мы и где ждун. */
    public function sendWelcome(string $chatId): void
    {
        $this->tg('sendMessage', [
            'chat_id' => $chatId,
            'text' => "Привет! Это бот Общества ревнителей санскрита.\n\n"
                ."📋 /zhdun — голосование за будущие группы (ждун)\n"
                .'Оплата курсов и материалы — на https://samskrte.ru',
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $this->keyboard([
                [['text' => '📋 Ждун — голосование за курсы', 'callback_data' => self::CALLBACK_PREFIX.'page:0']],
                // H6566: трекед-прослойка /ga/volunteer → инвайт закрытой
                // группы добровольцев разметки словарей (клик считается).
                [['text' => '🤝 Стать добровольцем', 'url' => 'https://samskrte.ru/ga/volunteer']],
            ]),
        ]);
    }

    /**
     * H6466 — deep-link ?start=wl_<slug>: карточка одного курса, без списка.
     * Registered-only как весь ждун: без привязанного кабинета — ссылка на
     * /telegram/connect. Неизвестный/нелистинговый слаг — мягкий отказ.
     */
    public function sendCourseBySlug(string $chatId, string $slug): void
    {
        $item = $this->listedItems()->firstWhere('slug', $slug);

        if ($item === null) {
            $this->tg('sendMessage', [
                'chat_id' => $chatId,
                'text' => 'Этот курс сейчас не собирается — посмотрите актуальные.',
                'reply_markup' => $this->keyboard([[
                    ['text' => '◀️ Ко всем курсам', 'callback_data' => self::CALLBACK_PREFIX.'page:0'],
                ]]),
            ]);

            return;
        }

        $this->sendCourseCard($chatId, $item);
    }

    /** Карточка одного курса: прогресс, состояние зрителя и кнопка голоса/отзыва. */
    private function sendCourseCard(string $chatId, CourseWaitlistItem $item): void
    {
        $user = User::query()->where('telegram_id', (int) $chatId)->first();

        if (! $user instanceof User) {
            $this->tg('sendMessage', [
                'chat_id' => $chatId,
                'text' => "Голосовать могут ученики с кабинетом (рулинг MG 31-08-2026, как и на сайте).\n\n"
                    .'Привяжите Telegram: войдите на https://samskrte.ru/telegram/connect '
                    .'— и откройте ссылку курса снова.',
                'reply_markup' => $this->keyboard([[
                    ['text' => '◀️ Ко всем курсам', 'callback_data' => self::CALLBACK_PREFIX.'page:0'],
                ]]),
            ]);

            return;
        }

        $vote = WaitlistVote::query()
            ->where('course_waitlist_item_id', $item->getKey())
            ->where('user_id', $user->getKey())
            ->first();

        $slotLabel = null;
        if ($vote !== null && $vote->slot_preference !== null) {
            $slotLabel = WaitlistVote::SLOT_PREFERENCES[$vote->slot_preference] ?? null;
        }

        $text = '🗳 <b>'.e($item->course_title).'</b>'
            ."\nПрогресс: {$item->votesCount()} / {$item->min_payers} — "
            .'после минимума откроется оплата.'
            ."\n\n"
            .($vote !== null
                ? '✅ Вы уже голосовали'.($slotLabel !== null ? ' ('.$slotLabel.')' : '')
                : 'Наберётся минимум голосов — курс ближе к старту.');

        $rows = [];
        $rows[] = [$vote !== null
            ? ['text' => '❌ Отозвать голос', 'callback_data' => self::CALLBACK_PREFIX.'unvote:'.$item->getKey()]
            : ['text' => '🗳 Голосовать за этот курс', 'callback_data' => self::CALLBACK_PREFIX.'vote:'.$item->getKey()],
        ];
        $rows[] = [['text' => '◀️ Ко всем курсам', 'callback_data' => self::CALLBACK_PREFIX.'page:0']];

        $this->tg('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $this->keyboard($rows),
        ]);
    }

    /** Отзыв голоса (wl:unvote) — зеркалит сайт-ветку unvote: delete + сброс кэша фида. */
    private function removeVote(string $chatId, ?int $messageId, int $itemId): void
    {
        $user = User::query()->where('telegram_id', (int) $chatId)->first();

        if (! $user instanceof User) {
            $this->replace($chatId, $messageId,
                'Голосовать могут ученики с кабинетом — привяжите Telegram на https://samskrte.ru/telegram/connect.',
                [[['text' => '◀️ Ко всем курсам', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $item = $this->listedItems()->firstWhere('id', $itemId);

        if ($item === null) {
            $this->replace($chatId, $messageId, 'Этот курс уже не в списке ожидания.', [[['text' => '◀️ К списку', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        WaitlistVote::query()
            ->where('course_waitlist_item_id', $item->getKey())
            ->where('user_id', $user->getKey())
            ->delete();
        Cache::forget('public_waitlist:v1');

        $this->replace($chatId, $messageId,
            'Голос отозван: <b>'.e($item->course_title).'</b>'
            ."\nПрогресс: {$item->votesCount()} / {$item->min_payers}.",
            [[['text' => '🗳 Голосовать снова', 'callback_data' => self::CALLBACK_PREFIX.'vote:'.$item->getKey()]],
                [['text' => '◀️ Ко всем курсам', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);
    }

    public function sendList(string $chatId, int $page = 0, ?int $editMessageId = null): void
    {
        $items = $this->listedItems();
        $pages = max(1, (int) ceil($items->count() / self::PAGE_SIZE));
        $page = max(0, min($page, $pages - 1));
        $slice = $items->slice($page * self::PAGE_SIZE, self::PAGE_SIZE);

        $text = "📋 <b>Ждун — будущие группы ОРС</b>\n"
            ."Наберётся минимум голосов — откроется оплата; нужное число оплат к сроку — группа стартует.\n"
            .'Страница '.($page + 1).'/'.$pages.' · всего курсов: '.$items->count();

        $rows = [];
        foreach ($slice as $item) {
            $rows[] = [[
                'text' => $this->itemLabel($item),
                'callback_data' => self::CALLBACK_PREFIX.'vote:'.$item->getKey(),
            ]];
        }

        $footer = [['text' => '🗳 Мои голоса', 'callback_data' => self::CALLBACK_PREFIX.'mine']];
        if ($pages > 1) {
            $nav = [];
            if ($page > 0) {
                $nav[] = ['text' => '◀️', 'callback_data' => self::CALLBACK_PREFIX.'page:'.($page - 1)];
            }
            if ($page < $pages - 1) {
                $nav[] = ['text' => '▶️', 'callback_data' => self::CALLBACK_PREFIX.'page:'.($page + 1)];
            }
            $rows[] = $nav;
            $footer[] = ['text' => '🔄 Обновить', 'callback_data' => self::CALLBACK_PREFIX.'page:'.$page];
        }
        $rows[] = $footer;
        // H6566: ссылка «Стать добровольцем» в самом ждуне — трекед-прослойка
        // /ga/volunteer → закрытая TG-группа (клик пишется в anons_link_clicks).
        $rows[] = [['text' => '🤝 Стать добровольцем', 'url' => 'https://samskrte.ru/ga/volunteer']];

        $payload = [
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $this->keyboard($rows),
        ];

        if ($editMessageId !== null) {
            $payload['message_id'] = $editMessageId;
            $this->tg('editMessageText', ['chat_id' => $chatId] + $payload);

            return;
        }
        $this->tg('sendMessage', ['chat_id' => $chatId] + $payload);
    }

    private function handleCallback(array $callback): void
    {
        $cbId = (string) ($callback['id'] ?? '');
        $chatId = (string) ($callback['message']['chat']['id'] ?? '');
        $messageId = $callback['message']['message_id'] ?? null;
        $data = (string) ($callback['data'] ?? '');
        $answer = '';

        try {
            if (! str_starts_with($data, self::CALLBACK_PREFIX) || $chatId === '') {
                $this->answer($cbId);

                return;
            }

            $parts = explode(':', substr($data, strlen(self::CALLBACK_PREFIX)));

            match ($parts[0]) {
                'page' => $this->sendList($chatId, (int) ($parts[1] ?? 0), is_numeric($messageId) ? (int) $messageId : null),
                'vote', 'pick' => $this->castVote($chatId, is_numeric($messageId) ? (int) $messageId : null, (int) ($parts[1] ?? 0)),
                'slot' => $this->applySlot($chatId, is_numeric($messageId) ? (int) $messageId : null, (int) ($parts[1] ?? 0), (string) ($parts[2] ?? '')),
                'skip' => $this->skipSlot($chatId, is_numeric($messageId) ? (int) $messageId : null, (int) ($parts[1] ?? 0)),
                'do' => $this->castVote($chatId, is_numeric($messageId) ? (int) $messageId : null, (int) ($parts[1] ?? 0), (string) ($parts[2] ?? '')),
                'mine' => $this->sendMine($chatId, is_numeric($messageId) ? (int) $messageId : null),
                'unvote' => $this->removeVote($chatId, is_numeric($messageId) ? (int) $messageId : null, (int) ($parts[1] ?? 0)),
                default => null,
            };
        } catch (\Throwable $e) {
            Log::error('WaitlistBotService: callback failed', [
                'data' => $data,
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
            $answer = 'Ошибка, попробуйте ещё раз';
        } finally {
            $this->answer($cbId, $answer);
        }
    }

    /**
     * Голос одним нажатием (H6408): слот не спрашиваем заранее — после
     * успешного голоса показываем мягкий шаг выбора времени. Старые
     * клавиатуры с wl:do:<id>:<slot> работают как раньше.
     */
    private function castVote(string $chatId, ?int $messageId, int $itemId, ?string $slot = null): void
    {
        $user = User::query()->where('telegram_id', (int) $chatId)->first();

        if (! $user instanceof User) {
            $this->replace($chatId, $messageId,
                "Голосовать могут ученики с кабинетом (рулинг MG 31-08-2026, как и на сайте).\n\n"
                .'Привяжите Telegram: войдите на https://samskrte.ru/telegram/connect '
                .'— и нажмите кнопку курса снова.',
                [[['text' => '◀️ К списку курсов', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $item = $this->listedItems()->firstWhere('id', $itemId);
        if ($item === null) {
            $this->replace($chatId, $messageId, 'Этот курс уже не в списке ожидания.', [[['text' => '◀️ К списку', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $slotKey = $slot === null ? null : (in_array($slot, array_keys(WaitlistVote::SLOT_PREFERENCES), true) ? $slot : null);
        $item->castVoteBy($user, $slotKey);

        if ($slotKey !== null) {
            $this->finishVote($chatId, $messageId, $item, $slotKey);

            return;
        }

        $rows = [];
        foreach (WaitlistVote::SLOT_PREFERENCES as $key => $label) {
            $rows[] = [['text' => $label, 'callback_data' => self::CALLBACK_PREFIX.'slot:'.$itemId.':'.$key]];
        }
        $rows[] = [['text' => 'Пропустить', 'callback_data' => self::CALLBACK_PREFIX.'skip:'.$itemId]];

        $this->replace($chatId, $messageId,
            '✅ Голос учтён: <b>'.e($item->course_title).'</b>'
            ."\nПрогресс: {$item->votesCount()} / {$item->min_payers} голосов — "
            .'после минимума откроется оплата.'
            ."\n\nКогда вам удобнее заниматься? Можно и пропустить.",
            $rows);
    }

    /** Выбор на мягком шаге (wl:slot): обновляет slot_preference существующей строки. */
    private function applySlot(string $chatId, ?int $messageId, int $itemId, string $slot): void
    {
        $user = User::query()->where('telegram_id', (int) $chatId)->first();
        if (! $user instanceof User) {
            $this->replace($chatId, $messageId,
                'У вас пока нет привязанного кабинета — войдите на https://samskrte.ru/telegram/connect.',
                [[['text' => '◀️ К списку курсов', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $item = $this->listedItems()->firstWhere('id', $itemId);
        if ($item === null) {
            $this->replace($chatId, $messageId, 'Этот курс уже не в списке ожидания.', [[['text' => '◀️ К списку', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $slotKey = in_array($slot, array_keys(WaitlistVote::SLOT_PREFERENCES), true) ? $slot : null;
        $item->castVoteBy($user, $slotKey);
        $this->finishVote($chatId, $messageId, $item, $slotKey);
    }

    /** «Пропустить» (wl:skip): закрываем без записи, слот остаётся как был. */
    private function skipSlot(string $chatId, ?int $messageId, int $itemId): void
    {
        $item = $this->listedItems()->firstWhere('id', $itemId);
        if ($item === null) {
            $this->replace($chatId, $messageId, 'Этот курс уже не в списке ожидания.', [[['text' => '◀️ К списку', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $this->finishVote($chatId, $messageId, $item, null);
    }

    private function finishVote(string $chatId, ?int $messageId, CourseWaitlistItem $item, ?string $slotKey): void
    {
        $slotLine = $slotKey === null ? '' : "\nВремя: ".WaitlistVote::SLOT_PREFERENCES[$slotKey];
        $this->replace($chatId, $messageId,
            '✅ Голос учтён: <b>'.e($item->course_title).'</b>'
            .$slotLine
            ."\nПрогресс: {$item->votesCount()} / {$item->min_payers} голосов — "
            .'после минимума откроется оплата.'
            ."\n\nПереголосовать за другой курс — «К списку».",
            [
                [['text' => '◀️ К списку курсов', 'callback_data' => self::CALLBACK_PREFIX.'page:0'], ['text' => '🗳 Мои голоса', 'callback_data' => self::CALLBACK_PREFIX.'mine']],
            ]);
    }

    private function sendMine(string $chatId, ?int $messageId): void
    {
        $user = User::query()->where('telegram_id', (int) $chatId)->first();
        if (! $user instanceof User) {
            $this->replace($chatId, $messageId,
                'У вас пока нет привязанного кабинета — войдите на https://samskrte.ru/telegram/connect.',
                [[['text' => '◀️ К списку курсов', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $votes = WaitlistVote::query()
            ->where('user_id', $user->getKey())
            ->with('item:id,course_title,min_payers')
            ->get();

        if ($votes->isEmpty()) {
            $this->replace($chatId, $messageId, 'Вы пока не голосовали. Выберите курс в списке — и он ближе к старту.', [[['text' => '◀️ К списку курсов', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);

            return;
        }

        $lines = $votes->map(function (WaitlistVote $vote): string {
            $item = $vote->item;
            $title = $item?->course_title ?? 'курс';
            $slot = $vote->slot_preference !== null && isset(WaitlistVote::SLOT_PREFERENCES[$vote->slot_preference])
                ? ' ('.WaitlistVote::SLOT_PREFERENCES[$vote->slot_preference].')' : '';

            return '• '.e($title).$slot
                .($item ? " — {$item->votesCount()} / {$item->min_payers}" : '');
        })->implode("\n");

        $this->replace($chatId, $messageId, "🗳 <b>Ваши голоса</b>\n\n".$lines, [[['text' => '◀️ К списку курсов', 'callback_data' => self::CALLBACK_PREFIX.'page:0']]]);
    }

    /**
     * /zhdun-stats (H6407): раскладка «кто за какой курс» — курс,
     * голоса/кворум и каждый голосовавший (имя, дата, слот). Видна
     * кураторскому чату (services.telegram.curators_chat_id, конвенция
     * CuratorNotifier) плюс дополнительным чатам из allow-листа
     * services.telegram.zhdun_stats_chat_ids (H6419); не задан список или
     * чужой чат — вежливый отказ без данных.
     */
    public function sendZhdunStats(string $chatId): void
    {
        $allowedChatIds = array_values(array_filter(array_merge(
            [(string) (config('services.telegram.curators_chat_id') ?? '')],
            (array) config('services.telegram.zhdun_stats_chat_ids', []),
        )));
        if ($allowedChatIds === [] || ! in_array($chatId, $allowedChatIds, true)) {
            Log::info('zhdun-stats: чат не в allow-листе — отказ без данных', ['chat_id' => $chatId]);
            $this->tg('sendMessage', [
                'chat_id' => $chatId,
                'text' => 'Эта команда доступна только кураторам ОРС. Голосовать за будущие группы — /zhdun',
            ]);

            return;
        }

        $items = $this->listedItems();
        $votesByItem = WaitlistVote::query()
            ->whereIn('course_waitlist_item_id', $items->modelKeys())
            ->with('user:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('course_waitlist_item_id');

        $head = "📊 <b>Ждун — кто за какой курс</b>\n"
            .'Курсов: '.$items->count().' · голосов: '.$votesByItem->sum(fn ($votes) => $votes->count())."\n";

        $messages = [];
        $current = $head;
        foreach ($items as $index => $item) {
            $block = "\n".($index + 1).'. <b>'.e($item->course_title ?: 'Курс').'</b> — '
                .$item->votes_count.' / '.$item->min_payers."\n";

            $votes = $votesByItem->get($item->getKey());
            if ($votes === null || $votes->isEmpty()) {
                $block .= '   <i>пока нет голосов</i>';
            } else {
                $block .= $votes->map(function (WaitlistVote $vote): string {
                    // null — шаг пожелания пропущен («не указано»), а не выбор
                    // «Любое время» (ключ `any`, появился 14-12-2026).
                    $slot = $vote->slot_preference !== null && isset(WaitlistVote::SLOT_PREFERENCES[$vote->slot_preference])
                        ? WaitlistVote::SLOT_PREFERENCES[$vote->slot_preference] : 'не указано';

                    return '   • '.e($vote->user?->name ?? ('user #'.$vote->user_id))
                        .' ('.$slot.') · '.$vote->created_at?->format('d.m.Y');
                })->implode("\n");
            }

            if (mb_strlen($current.$block) > 3800) {
                $messages[] = $current;
                $current = '';
            }
            $current .= $block;
        }
        $messages[] = $current;

        foreach ($messages as $message) {
            $this->tg('sendMessage', [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);
        }
    }

    /**
     * Та же выборка, что на сайте (ShopController::waitlist): без закрытых
     * и запланированных, порядок витрины.
     */
    private function listedItems()
    {
        return CourseWaitlistItem::query()
            ->where('is_listed', true)
            ->whereNotIn('status', [CourseWaitlistItem::STATUS_CLOSED, CourseWaitlistItem::STATUS_SCHEDULED])
            ->withCount('votes')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    private function itemLabel(CourseWaitlistItem $item): string
    {
        $label = $item->course_title ?: 'Курс';
        if ($item->teacher_name) {
            $label .= ' · '.$item->teacher_name;
        }

        return $label.' — '.$item->votes_count.' / '.$item->min_payers;
    }

    private function replace(string $chatId, ?int $messageId, string $text, array $rows): void
    {
        $payload = [
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $this->keyboard($rows),
        ];
        if ($messageId !== null) {
            $this->tg('editMessageText', ['chat_id' => $chatId, 'message_id' => $messageId] + $payload);

            return;
        }
        $this->tg('sendMessage', ['chat_id' => $chatId] + $payload);
    }

    private function keyboard(array $rows): string
    {
        return (string) json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    private function answer(string $cbId, string $text = ''): void
    {
        if ($cbId === '') {
            return;
        }
        $this->tg('answerCallbackQuery', ['callback_query_id' => $cbId] + ($text !== '' ? ['text' => $text] : []));
    }

    /**
     * Тот же токен, что у TelegramDeliveryChannel (глобальный бот из
     * MarketingSetting). Ошибки доставки логируются и глотаются.
     */
    private function tg(string $method, array $payload): void
    {
        $token = (string) (MarketingSetting::cached()?->tg_bot_token ?? '');
        if ($token === '') {
            return;
        }

        try {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
            if (! $response->json('ok')) {
                Log::warning('WaitlistBotService: telegram api not ok', [
                    'method' => $method,
                    'description' => $response->json('description'),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('WaitlistBotService: telegram api failed', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
