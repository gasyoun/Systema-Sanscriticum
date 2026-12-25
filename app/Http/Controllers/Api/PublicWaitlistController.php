<?php

namespace App\Http\Controllers\Api;

use App\Actions\Waitlist\OpenWaitlistPayment;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicWaitlistResource;
use App\Models\CourseFavorite;
use App\Models\CourseWaitlistItem;
use App\Models\User;
use App\Models\WaitlistVote;
use App\Support\InternalAccounts;
use App\Support\UpcomingIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Публичный read-only фид «Списка ожидания» (MG ruling 31-08-2026, волна 1).
 *
 * Граница — {@see PublicWaitlistResource} (allowlist, никаких id/PII).
 * Голосование — ОТДЕЛЬНЫЙ эндпоинт (auth:sanctum, волна 3); фид только
 * показывает прогресс голосов. Ответ кэшируется 2 минуты.
 */
class PublicWaitlistController extends Controller
{
    private const CACHE_TTL_MINUTES = 5;

    /** Голос гостя, отложенный до входа: ['slug' => …, 'slot_preference' => …]. */
    public const PENDING_VOTE_SESSION_KEY = 'waitlist.pending_vote';

    /** Флеш «голос учтён» — зелёное уведомление на /online/zhdun. */
    public const VOTED_FLASH_KEY = 'waitlist_voted';

    public function index(): JsonResponse
    {
        $data = Cache::remember(
            'public_waitlist:v1',
            now()->addMinutes(self::CACHE_TTL_MINUTES),
            fn (): array => $this->buildFeed(),
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Блоки, которые клиент умеет перерисовать на месте после голоса
     * (см. shop.partials.waitlist-vote-script): имя региона → шаблон.
     * Регион — это ровно тот кусок страницы, который меняется от голоса
     * (прогресс + кнопки), и ничего вокруг: полная перезагрузка не нужна.
     */
    public const REGIONS = [
        'card' => 'shop.partials.waitlist-region-card',
        'course' => 'shop.partials.waitlist-region-course',
        'hero' => 'shop.partials.waitlist-region-hero',
        'showcase' => 'shop.partials.waitlist-region-showcase',
    ];

    /**
     * Голос из кабинета (только зарегистрированные; идемпотентный — повторный
     * клик не дублирует). Флаг waitlist_voting ON, иначе 404. Прогресс наружу.
     *
     * Два режима: fetch с Accept: application/json (кнопки на всех трёх
     * поверхностях — /online/zhdun, карточка каталога, страница курса) и
     * обычная веб-форма POST как запасной путь без JS — тогда не JSON, а
     * редирект: гость → /login (голос ждёт в сессии), успех → назад.
     *
     * JSON-ответ несёт готовые фрагменты блоков (regions), поэтому страница
     * не перезагружается: подменяется только блок ждуна этого курса.
     */
    public function vote(Request $request): JsonResponse|RedirectResponse
    {
        if (! config('features.waitlist_voting', false)) {
            abort(404);
        }

        $data = $request->validate([
            'slug' => ['required', 'string', 'max:180'],
            // H4206: пожелание времени слота; повторный голос обновляет его.
            'slot_preference' => ['nullable', 'string', 'in:'.implode(',', array_keys(WaitlistVote::SLOT_PREFERENCES))],
            // Какие блоки страница собирается подменить (её DOM знает точнее нас).
            'regions' => ['nullable', 'array'],
            'regions.*' => ['string', 'in:'.implode(',', array_keys(self::REGIONS))],
        ]);

        // Только зарегистрированные в кабинете (MG 31-08-2026). Гость — 401.
        // Из web-группы (/online/zhdun/vote, 01-09-2026) сессия стартует в
        // мидлвари, user('web') резолвится; из api — как раньше.
        $user = $request->user('web') ?? $request->user();
        if (! $user instanceof User) {
            // Гость с витрины: голос откладываем в сессию — его засчитает
            // CastPendingWaitlistVote при входе/регистрации, а после входа
            // вернём на /online/zhdun (url.intended).
            if ($request->hasSession()) {
                $request->session()->put(self::PENDING_VOTE_SESSION_KEY, [
                    'slug' => $data['slug'],
                    'slot_preference' => $data['slot_preference'] ?? null,
                ]);
                $request->session()->put('url.intended', route('shop.waitlist'));
            }

            if (! $request->expectsJson()) {
                return redirect()->route('login');
            }

            return response()->json(['ok' => false, 'error' => 'auth_required'], 401);
        }

        $item = CourseWaitlistItem::query()
            ->where('slug', $data['slug'])
            ->where('is_listed', true)
            ->first();

        if ($item === null) {
            if (! $request->expectsJson()) {
                return back();
            }

            return response()->json(['ok' => false, 'error' => 'not_found'], 404);
        }

        $item->castVoteBy($user, $data['slot_preference'] ?? null);

        // Кворумный голос сразу открывает оплату привязанного курса:
        // OpenWaitlistPayment сам гейтит флагом, порогом и состоянием.
        if ($item->status === CourseWaitlistItem::STATUS_COLLECTING) {
            app(OpenWaitlistPayment::class)->handle($item);
        }

        // Без JS страница перезагрузится после ответа — там покажем «Спасибо,
        // ваш голос учтён!» и флеш-маркер цели Метрики (H6521). JSON-путь
        // (fetch) НЕ флешит: страница не перезагружается, флеш всплыл бы на
        // следующей чужой загрузке — цель стреляет из JS тем же reachGoal.
        if (! $request->expectsJson()) {
            if ($request->hasSession()) {
                $request->session()->flash(self::VOTED_FLASH_KEY, true);
                $request->session()->flash('metrika_goal', 'waitlist_join');
            }

            return back();
        }

        return response()->json($this->votePayload($request, $item, true, $data['slot_preference'] ?? null));
    }

    /**
     * Отзыв своего голоса (MG 01-09-2026, «передумал»): удаляет голос юзера.
     * Идемпотентный — отмена без голоса не ошибка. Веб-форма (карточка курса)
     * получает редирект назад, fetch — JSON.
     */
    public function unvote(Request $request): JsonResponse|RedirectResponse
    {
        if (! config('features.waitlist_voting', false)) {
            abort(404);
        }

        $user = $request->user('web') ?? $request->user();
        if (! $user instanceof User) {
            if (! $request->expectsJson()) {
                return redirect()->route('login');
            }

            return response()->json(['ok' => false, 'error' => 'auth_required'], 401);
        }

        $data = $request->validate([
            'slug' => ['required', 'string', 'max:180'],
        ]);

        $item = CourseWaitlistItem::query()
            ->where('slug', $data['slug'])
            ->where('is_listed', true)
            ->first();

        if ($item === null) {
            if (! $request->expectsJson()) {
                return back();
            }

            return response()->json(['ok' => false, 'error' => 'not_found'], 404);
        }

        $item->votes()->where('user_id', $user->getKey())->delete();

        Cache::forget('public_waitlist:v1');

        if (! $request->expectsJson()) {
            return back();
        }

        return response()->json($this->votePayload($request, $item, false, null));
    }

    /**
     * Тело JSON-ответа голосования: счётчики для совместимости (их читает
     * виджет в кабинете) + готовые фрагменты блоков, которые страница
     * подменит на месте.
     *
     * Фрагменты считает сервер, а не JS: разметка и словарь (включая подпись
     * прогресса, CourseWaitlistItem::progressLabel) остаются в Blade, клиент
     * лишь заменяет блоки ждуна этого курса — и ничего вокруг.
     *
     * @return array<string, mixed>
     */
    private function votePayload(Request $request, CourseWaitlistItem $item, bool $voted, ?string $pref): array
    {
        $votes = $item->votesCount();

        return [
            'ok' => true,
            'voted' => $voted,
            'votes' => $votes,
            'min_payers' => $item->min_payers,
            'threshold_met' => $votes >= (int) $item->min_payers,
            'regions' => $this->regionFragments($request, $item, $voted, $pref),
        ];
    }

    /**
     * Свежие фрагменты блоков ждуна — только те, что есть на странице
     * (клиент присылает их имена из data-waitlist-region). Пусто — не отдаём
     * ничего: подменять нечего, а чужие блоки страницы не наше дело.
     *
     * @return array<string, string>
     */
    private function regionFragments(Request $request, CourseWaitlistItem $item, bool $voted, ?string $pref): array
    {
        $wanted = array_values(array_unique(array_intersect(
            (array) $request->input('regions', []),
            array_keys(self::REGIONS),
        )));

        if ($wanted === []) {
            return [];
        }

        $item->loadMissing('course:id,slug,is_visible,lessons_count');
        $intake = $item->course?->slug !== null ? UpcomingIntake::for((string) $item->course->slug) : null;
        $heartKey = ($item->course_id && $item->course?->is_visible) ? 'c:'.$item->course_id : 'w:'.$item->slug;

        $data = [
            'item' => $item,
            'voted' => $voted,
            'myPref' => $pref,
            'application' => $intake !== null && (bool) $intake['upcoming'],
            'favorited' => in_array($heartKey, CourseFavorite::heartKeysForCurrentViewer(), true),
        ];

        $fragments = [];
        foreach ($wanted as $region) {
            $fragments[$region] = view(self::REGIONS[$region], $data)->render();
        }

        return $fragments;
    }

    /** @return array<int, array<string, mixed>> */
    private function buildFeed(): array
    {
        $items = CourseWaitlistItem::query()
            ->onShowcase()
            ->with('course:id,title,slug,is_visible')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->withCount(['votes as votes_count' => fn ($q) => $q->whereNotIn('user_id', InternalAccounts::ids())])
            ->get();

        return PublicWaitlistResource::collection($items)->resolve();
    }
}
