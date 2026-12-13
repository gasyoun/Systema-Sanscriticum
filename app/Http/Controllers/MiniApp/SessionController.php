<?php

declare(strict_types=1);

namespace App\Http\Controllers\MiniApp;

use App\Http\Controllers\Controller;
use App\Models\MarketingSetting;
use App\Support\MiniApp\IdentityBinder;
use App\Support\MiniApp\LaunchData;
use App\Support\MiniApp\LaunchRecorder;
use App\Support\MiniApp\MiniTokenIssuer;
use App\Support\MiniApp\Platform;
use App\Support\MiniApp\Verifiers\MaxVerifier;
use App\Support\MiniApp\Verifiers\TelegramVerifier;
use App\Support\MiniApp\Verifiers\VkVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * POST /app/session — вход по проверенной подписи запуска мессенджера.
 * POST /app/session/token — тихое переподключение по запасному токену.
 *
 * 401 без деталей (без «подпись неверна / пользователь не найден») —
 * анти-enumeration. Сам payload не логируется.
 */
class SessionController extends Controller
{
    public function __construct(
        private readonly IdentityBinder $identity,
        private readonly MiniTokenIssuer $tokens,
    ) {}

    public function launch(Request $request): JsonResponse
    {
        $platform = Platform::tryFrom((string) $request->input('platform', ''));

        abort_unless(
            $platform !== null && (bool) config('miniapp.'.$platform->value.'.enabled', false),
            404,
        );

        $launch = $this->verify($platform, (string) $request->input('data', ''));
        $ip = (string) $request->ip();

        if ($launch === null) {
            LaunchRecorder::record($platform, null, null, 'reject', $ip);

            return response()->json(['ok' => false], 401);
        }

        if ($launch->queryId !== null && ! $this->claimQueryId($launch->queryId)) {
            LaunchRecorder::record($platform, $launch->externalId, null, 'reject', $ip);

            return response()->json(['ok' => false], 401);
        }

        $user = $this->identity->findUser($platform, $launch->externalId);

        if ($user === null) {
            // Не привязан — просим пароль и запоминаем, кого привязать после входа.
            $request->session()->put('mini.pending', [
                'platform' => $platform->value,
                'external_id' => $launch->externalId,
                'expires_at' => now()->addMinutes(30)->timestamp,
            ]);
            LaunchRecorder::record($platform, $launch->externalId, null, 'anon', $ip);

            return response()->json(['ok' => true, 'status' => 'login']);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('mini.platform', $platform->value);
        $request->session()->put('mini.start_param', $launch->startParam);
        $request->session()->forget('mini.pending');
        // Цель Метрики на следующей загрузке кабинета (механизм cabinet-metrika:
        // flash `metrika_goal` → data-metrika-goal → reachGoal после согласия).
        $request->session()->flash('metrika_goal', 'miniapp_login');

        LaunchRecorder::record($platform, $launch->externalId, $user->id, 'login', $ip);

        return response()->json([
            'ok' => true,
            'status' => 'home',
            'token' => $this->tokens->issue($user, $platform),
        ]);
    }

    public function reauthenticate(Request $request): JsonResponse
    {
        $raw = (string) ($request->header('X-Mini-Token') ?? $request->input('token', ''));

        if ($raw === '' || Auth::check()) {
            return response()->json(['ok' => false], 401);
        }

        $user = $this->tokens->resolve($raw);
        if ($user === null) {
            return response()->json(['ok' => false], 401);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('mini.platform', (string) $request->input('platform', 'tg'));

        return response()->json(['ok' => true, 'status' => 'home']);
    }

    private function verify(Platform $platform, string $raw): ?LaunchData
    {
        $ttl = (int) config('miniapp.launch_ttl', 3600);

        return match ($platform) {
            Platform::Telegram => TelegramVerifier::verify(
                $raw,
                (string) config('miniapp.tg.bot_token', ''),
                $ttl,
            ),
            Platform::Vk => VkVerifier::verify(
                $raw,
                (string) config('miniapp.vk.secure_key', ''),
                config('miniapp.vk.app_id') !== null ? (string) config('miniapp.vk.app_id') : null,
            ),
            Platform::Max => MaxVerifier::verify(
                $raw,
                (string) ($this->maxBotToken() ?? ''),
                $ttl,
            ),
        };
    }

    /** Токен MAX-бота: env-переопределение, иначе существующий из MarketingSetting. */
    private function maxBotToken(): ?string
    {
        $token = config('miniapp.max.bot_token');

        if (is_string($token) && $token !== '') {
            return $token;
        }

        $token = MarketingSetting::cached()?->max_bot_token;

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Одноразовость query_id (Telegram/MAX): второй запуск того же payload
     * отвергается. При недоступности кэша fail-open с warning — вход важнее
     * replay-защиты, а свежесть auth_date всё равно ограничивает окно.
     */
    private function claimQueryId(string $queryId): bool
    {
        try {
            return Cache::add(
                'miniapp:qid:'.hash('sha256', $queryId),
                '1',
                (int) config('miniapp.launch_ttl', 3600),
            );
        } catch (\Throwable $e) {
            Log::warning('miniapp.query_id_cache_unavailable', ['error' => $e->getMessage()]);

            return true;
        }
    }
}
