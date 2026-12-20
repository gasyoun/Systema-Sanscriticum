<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\MarathonEnrollment;
use App\Models\Payment;
use App\Models\User;
use App\Rules\HouseEmail;
use App\Services\AttributionService;
use App\Services\Consent\ConsentRecorder;
use App\Services\Messaging\DeliveryChannelManager;
use App\Services\Messaging\TelegramDeliveryChannel;
use App\Services\Payments\TochkaPaymentService;
use App\Support\AcquisitionAttribution;
use App\Support\BeginnerPilotOffer;
use App\Support\Consent\ConsentRules;
use App\Support\MarathonLandingCopy;
use App\Support\MarathonLandingCopySplit;
use App\Support\MarathonVisual;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * H440 — 3-day diagnostic marathon «Консультация по онлайн-курсам ОРС»,
 * Phase 1: landing + capture. Reuses the Lead capture pattern from
 * LeadController (rate limit, dedup) rather than posting through it
 * directly — the marathon needs extra fields (track, quiz_goal) and a
 * different post-capture destination (the Day-0 quiz result), not
 * LeadController's generic "thank you" redirect.
 *
 * Phase 2 (H464): attaches a magnet_token/magnet_channel='telegram' to the
 * Lead at capture time (same generic deep-link mechanism LeadController
 * uses for lead-magnet files — reused as-is, not landing-magnet-specific)
 * so `marathon:deliver-due` (H464) can find enrollees by `telegram_chat_id`
 * once they start the bot.
 *
 * Phase 4 (H471): `pay()` — ₽500 «с проверкой» track checkout via the
 * existing Tochka gateway, mirrors TrialController::create() exactly
 * (bespoke Payment, no Tariff row). Promo-code issuance and flagship-course
 * credit are explicit follow-ons, not built here — see H471.
 *
 * Phase 3b (H483): `day()`/`completeDay()` — genuine tap-choice recognition
 * pages for Day 1/2 (reuses ShopController::start()'s Alpine quiz pattern,
 * keyed by the lead's existing magnet_token), plus Day-3 question capture
 * (`day2_question`). No webhook/bot changes — see H483 "Why this scope".
 *
 * Phases 5/6 (live consultation booking, warm-tail) are NOT in this slice —
 * see Uprava/handoffs/H440-*.md.
 *
 * H445 Phase 2 — `levelQuiz()`/`completeLevelQuiz()`: the January `deva`
 * cohort's level-quiz (H313 item bank, reused verbatim), layered ON TOP OF
 * the intent-quiz above — `zero` cohort enrollments 404 here, nothing to
 * grade for an all-zero audience (H440 §1a).
 */
class MarathonController extends Controller
{
    /** Content-free reuse of ShopController's quiz shape, day-0 scope only
     * (goal→route, not skill-grading — this cohort is all-zero, no deva). */
    public const QUIZ_GOALS = [
        'grammar' => 'Хочу читать тексты и понимать язык',
        'yoga' => 'Йога, мантры, рецитация',
        'philo' => 'Философия — Йога-сутры, Упанишады',
        'try' => 'Хочу попробовать — пока не знаю',
    ];

    public function show(Request $request): View
    {
        $landing = LandingPage::where('slug', config('marathon.landing_slug'))->first();
        // H2010 — real per-visitor 50/50 copy A/B split, live until
        // config('marathon_landing_copy.ab_test_until'); sticky cookie set
        // here on first assignment, read again (not re-assigned) in
        // register() to tag the resulting Lead.
        $split = MarathonLandingCopySplit::resolveForRequest($request);
        if ($split->isNewAssignment) {
            MarathonLandingCopySplit::recordImpression($split->variantKey);
        }
        $copy = MarathonLandingCopy::forView($split->variantKey);
        $paidSupportAvailable = BeginnerPilotOffer::registrationAvailable();
        $sessionScheduled = BeginnerPilotOffer::supportAvailable();
        if (! $paidSupportAvailable) {
            $copy['variant']['hero_title'] = 'Попробуйте санскрит с нуля и выберите следующий шаг';
            $copy['variant']['hero_subtitle'] = $sessionScheduled
                ? 'Два коротких занятия по ~15 минут в день доступны бесплатно. Запись на ближайшую групповую консультацию закрыта.'
                : 'Два коротких занятия по ~15 минут в день доступны бесплатно. Живая групповая консультация и участие с проверкой вернутся после подтверждения даты.';
            $copy['variant']['benefits_heading'] = 'Что вы попробуете бесплатно';
            $copy['variant']['benefits'] = array_slice($copy['variant']['benefits'], 0, 2);
            $copy['days'] = array_slice($copy['days'], 0, 2);
            $copy['days'][1]['body'] = $sessionScheduled
                ? 'Корень + аффикс на простых примерах. В конце можно оставить вопрос; запись на ближайшую встречу уже закрыта.'
                : 'Корень + аффикс на простых примерах. В конце можно оставить вопрос для общего разбора; дата следующей встречи пока не подтверждена.';
            $copy['tracks'] = ['free' => $copy['tracks']['free']];
            $copy['faq'][0]['a'] = 'Два вводных занятия занимают около 15 минут каждое. Пропустили день — продолжите, когда удобно.';
            $copy['faq'][2]['a'] = 'Когда новая групповая консультация состоится, на бесплатном треке будет доступна запись. Личный разбор вопроса входит только в участие с проверкой.';
            $copy['faq'][3]['a'] = $sessionScheduled
                ? 'Запись на ближайшую групповую встречу закрыта. Бесплатные вводные материалы остаются открытыми.'
                : 'Участие с проверкой сейчас недоступно: дата групповой встречи и возможность проверки ещё не подтверждены. Бесплатные вводные материалы остаются открытыми.';
        }
        $copy['testimonial'] = '';
        // H1975 — chrome/layout skin; independent axis, default b, ?skin= QA override.
        $skin = MarathonVisual::variantKey($request);

        return view('marathon.show', [
            'landing' => $landing,
            'copy' => $copy,
            'skin' => $skin,
            'quizGoals' => self::QUIZ_GOALS,
            'paidTrackPrice' => config('marathon.paid_track_price'),
            'couponAmount' => config('marathon.coupon_amount'),
            'hostName' => config('marathon.host_name'),
            'paidSupportAvailable' => $paidSupportAvailable,
            'sessionScheduled' => $sessionScheduled,
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $rlKey = 'marathon-register:'.$request->ip();
        if (RateLimiter::tooManyAttempts($rlKey, 1)) {
            abort(429, 'Слишком частые запросы. Подождите несколько секунд.');
        }
        RateLimiter::hit($rlKey, 5);

        $validated = $request->validate([
            'name' => 'required|string|min:2|max:255',
            'contact' => 'required|string',
            'email' => ['nullable', 'string', 'max:255', new HouseEmail],
            'social' => 'nullable|string|max:255',
            'track' => 'required|in:'.MarathonEnrollment::TRACK_FREE.','.MarathonEnrollment::TRACK_PAID,
            'quiz_goal' => 'required|in:'.implode(',', array_keys(self::QUIZ_GOALS)),
            'is_promo_agreed' => 'nullable',
            'pd_consent' => ConsentRules::pd(),
        ], ConsentRules::messages());
        app(ConsentRecorder::class)->fromForm($request, 'marathon:register', $request->user(), $validated['email'] ?? (filter_var($validated['contact'], FILTER_VALIDATE_EMAIL) ? $validated['contact'] : null), null, 'is_promo_agreed');

        if ($validated['track'] === MarathonEnrollment::TRACK_PAID && ! BeginnerPilotOffer::registrationAvailable()) {
            throw ValidationException::withMessages([
                'track' => 'Участие с проверкой откроется после подтверждения даты групповой консультации. Пока выберите бесплатный формат.',
            ]);
        }

        $landing = LandingPage::where('slug', config('marathon.landing_slug'))->first();

        // H2010 — reads the sticky variant cookie set in show(); never
        // assigns one here (assignment only happens on a landing hit), and
        // null for a visitor who never saw the live-test landing.
        $copyVariant = MarathonLandingCopySplit::variantFromRequest($request);

        $leadData = [
            'name' => $validated['name'],
            'contact' => $validated['contact'],
            'email' => $validated['email'] ?? null,
            'social' => $validated['social'] ?? null,
            'landing_page_id' => $landing?->id,
            'landing_copy_variant' => $copyVariant,
            'is_promo_agreed' => $request->has('is_promo_agreed'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];

        $leadData = array_merge($leadData, AcquisitionAttribution::forLead($request));

        if (empty($leadData['email']) && filter_var($leadData['contact'], FILTER_VALIDATE_EMAIL)) {
            $leadData['email'] = $leadData['contact'];
        }

        // Dedup by email (or contact if no email) within the marathon landing
        // specifically — a lead who already registered for THIS marathon
        // resumes their existing enrollment rather than getting a second
        // day0_started_at clock (which would reset their personal drip day).
        [$dupColumn, $dupValue] = ! empty($leadData['email'])
            ? ['email', $leadData['email']]
            : ['contact', $leadData['contact']];

        $query = Lead::where($dupColumn, $dupValue);
        if ($landing) {
            $query->where('landing_page_id', $landing->id);
        }
        $existingLead = $query->first();

        if ($existingLead) {
            $enrollment = MarathonEnrollment::where('lead_id', $existingLead->id)->first();
            if ($enrollment) {
                $this->attachTelegramMagnet($existingLead);

                // H5085: дубликат по знанию контакта — НЕ доказательство
                // владения им: deep-link с bearer magnet_token существующего
                // лида анонимному сабмиттеру не выдаём (skin сам деградирует
                // без marathon_telegram_link).
                return redirect()->route('marathon.show')
                    ->with('marathon_result', $enrollment->quiz_goal)
                    ->with('marathon_track', $enrollment->track)
                    ->with('marathon_paid', $enrollment->isPaidConfirmed())
                    ->with('marathon_contact', $existingLead->contact);
            }
            $lead = $existingLead;
        } else {
            $lead = Lead::create($leadData);
            // H2010 — one 'lead' event per genuinely new Lead row, matching
            // the one 'impression' event per genuinely new cookie
            // assignment; the resumed-lead branch above never re-enters
            // here, so no double-counting on a repeat submit.
            if ($copyVariant !== null) {
                MarathonLandingCopySplit::recordLead($copyVariant);
            }
        }

        // H445 Phase 1 — this route only ever serves the August all-zero
        // landing today (`cohort` defaults to `zero` at the DB level too);
        // a January-cohort landing + route is its own future phase (see
        // Uprava/handoffs/H445-*.md), wired through once that landing's
        // slug/copy is actually decided. Explicit here, not left to the
        // column default, so the intent reads at the call site.
        $enrollment = MarathonEnrollment::create([
            'lead_id' => $lead->id,
            'track' => $validated['track'],
            'cohort' => MarathonEnrollment::COHORT_ZERO,
            'quiz_goal' => $validated['quiz_goal'],
            // H447 §5 — assigned ONCE at enrolment, never recomputed per
            // request; see MarathonEnrollment::computeArm() for why this is
            // keyed on lead_id rather than user_id.
            'ab_arm' => MarathonEnrollment::computeArm($lead->id),
            'day0_started_at' => now(),
        ]);

        $this->attachTelegramMagnet($lead);

        return redirect()->route('marathon.show')
            ->with('marathon_result', $enrollment->quiz_goal)
            ->with('marathon_telegram_link', $this->deepLink($lead))
            ->with('marathon_track', $enrollment->track)
            ->with('marathon_paid', $enrollment->isPaidConfirmed())
            ->with('marathon_contact', $lead->contact);
    }

    /**
     * H471 — ₽500 «с проверкой» track checkout. Mirrors TrialController::create()
     * (bespoke Payment, no Tariff row, DB::transaction then Tochka after commit).
     * Idempotent: an already-paid enrollment redirects back without charging twice.
     */
    public function pay(Request $request, TochkaPaymentService $tochka): RedirectResponse
    {
        $rlKey = 'marathon-pay:'.$request->ip();
        if (RateLimiter::tooManyAttempts($rlKey, 1)) {
            abort(429, 'Слишком частые запросы. Подождите несколько секунд.');
        }
        RateLimiter::hit($rlKey, 5);

        $validated = $request->validate([
            'contact' => 'required|string',
            'email' => ['required', 'string', 'max:255', new HouseEmail],
        ]);

        $landing = LandingPage::where('slug', config('marathon.landing_slug'))->first();

        $leadQuery = Lead::where('contact', $validated['contact']);
        if ($landing) {
            $leadQuery->where('landing_page_id', $landing->id);
        }
        $lead = $leadQuery->first();

        if (! $lead) {
            return back()->with('error', 'Сначала зарегистрируйтесь на марафон — контакт не найден.');
        }

        $enrollment = MarathonEnrollment::where('lead_id', $lead->id)->first();

        abort_unless(
            $enrollment && $enrollment->isPaidTrack(),
            403,
            'Трек «с проверкой» не выбран при регистрации на марафон.'
        );

        // Идемпотентность: уже оплачено — не берём деньги повторно.
        if ($enrollment->isPaidConfirmed()) {
            return redirect()->route('marathon.show')
                ->with('marathon_result', $enrollment->quiz_goal)
                ->with('marathon_track', $enrollment->track)
                ->with('marathon_paid', true);
        }

        if (! BeginnerPilotOffer::registrationAvailable() || $enrollment->currentDay() >= 3) {
            return redirect()->route('marathon.show')
                ->with('error', 'Запись на ближайшую консультацию закрыта. Бесплатные вводные материалы остаются доступны.');
        }

        $ttlMinutes = (int) floor(now()->diffInMinutes(BeginnerPilotOffer::registrationCutoff(), false));
        if ($ttlMinutes < 1) {
            return redirect()->route('marathon.show')->with('error', 'Запись на ближайшую консультацию закрыта.');
        }

        try {
            $user = $this->resolveUserForCheckout($validated['email'], $lead);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $amount = (float) config('marathon.paid_track_price');

        $payment = $this->pendingMarathonPayment($user, $lead, $enrollment, $amount);

        // Purpose должен включать «Заказ №{id}» — иначе вебхук Tochka не найдёт платёж.
        $purpose = 'Заказ №'.$payment->id.' | Марафон «с проверкой»';

        try {
            $response = $tochka->createPaymentWithReceipt(
                user: $user,
                amount: $amount,
                purpose: $purpose,
                itemName: 'Марафон «Консультация по онлайн-курсам ОРС» — трек «с проверкой»',
                ttlMinutes: min($ttlMinutes, 60),
                payment: $payment,
            );
        } catch (ConnectionException $e) {
            if ($payment->wasRecentlyCreated) {
                $payment->update(['status' => 'failed']);
            }

            Log::error('Tochka недоступна (marathon_paid)', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Сервис оплаты временно недоступен. Попробуйте позже.');
        }

        if ($response->successful() && isset($response['Data']['paymentLink'])) {
            $payment->update(['transaction_id' => $response['Data']['paymentLinkId']]);

            return redirect()->away($response['Data']['paymentLink']);
        }

        if ($payment->wasRecentlyCreated) {
            $payment->update(['status' => 'failed']);
        }

        Log::error('Ошибка Точка Эквайринг (marathon_paid)', [
            'payment_id' => $payment->id,
            'status' => $response->status(),
        ]);

        return back()->with('error', 'Сервис оплаты временно недоступен. Попробуйте позже.');
    }

    /**
     * H445 Phase 5 — January `deva`-cohort landing (the piece H445 §0/§2
     * explicitly deferred). Separate, duplicated show/register/pay trio
     * rather than parametrizing the `zero` cohort's — this repo's money
     * contour convention favours isolation over DRY on the paid-checkout
     * path (see CLAUDE.md "Money contour"). No A/B copy split, no visual
     * skin variance — always skin `b`, the converged default.
     */
    public function showJanuary(Request $request): View
    {
        $landing = LandingPage::where('slug', config('marathon.january_landing_slug'))->first();
        $copy = MarathonLandingCopy::forJanuaryView();

        return view('marathon.show', [
            'landing' => $landing,
            'copy' => $copy,
            'skin' => 'b',
            'quizGoals' => self::QUIZ_GOALS,
            'paidTrackPrice' => config('marathon.paid_track_price'),
            'couponAmount' => config('marathon.coupon_amount'),
            'hostName' => config('marathon.host_name'),
            'paidSupportAvailable' => true,
            'showRoute' => 'marathon.january.show',
            'registerRoute' => 'marathon.january.register',
            'payRoute' => 'marathon.january.pay',
        ]);
    }

    public function registerJanuary(Request $request): RedirectResponse
    {
        $rlKey = 'marathon-january-register:'.$request->ip();
        if (RateLimiter::tooManyAttempts($rlKey, 1)) {
            abort(429, 'Слишком частые запросы. Подождите несколько секунд.');
        }
        RateLimiter::hit($rlKey, 5);

        $validated = $request->validate([
            'name' => 'required|string|min:2|max:255',
            'contact' => 'required|string',
            'email' => ['nullable', 'string', 'max:255', new HouseEmail],
            'social' => 'nullable|string|max:255',
            'track' => 'required|in:'.MarathonEnrollment::TRACK_FREE.','.MarathonEnrollment::TRACK_PAID,
            'quiz_goal' => 'required|in:'.implode(',', array_keys(self::QUIZ_GOALS)),
            'is_promo_agreed' => 'nullable',
            'pd_consent' => ConsentRules::pd(),
        ], ConsentRules::messages());
        app(ConsentRecorder::class)->fromForm($request, 'marathon:register', $request->user(), $validated['email'] ?? (filter_var($validated['contact'], FILTER_VALIDATE_EMAIL) ? $validated['contact'] : null), null, 'is_promo_agreed');

        $landing = LandingPage::where('slug', config('marathon.january_landing_slug'))->first();

        $leadData = [
            'name' => $validated['name'],
            'contact' => $validated['contact'],
            'email' => $validated['email'] ?? null,
            'social' => $validated['social'] ?? null,
            'landing_page_id' => $landing?->id,
            'landing_copy_variant' => null,
            'is_promo_agreed' => $request->has('is_promo_agreed'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];

        $leadData = array_merge($leadData, AcquisitionAttribution::forLead($request));

        if (empty($leadData['email']) && filter_var($leadData['contact'], FILTER_VALIDATE_EMAIL)) {
            $leadData['email'] = $leadData['contact'];
        }

        // Dedup scoped to the January `landing_page_id` specifically — a lead
        // who already did the August `zero` consultation can still enrol
        // separately here (different landing row, different personal clock).
        [$dupColumn, $dupValue] = ! empty($leadData['email'])
            ? ['email', $leadData['email']]
            : ['contact', $leadData['contact']];

        $query = Lead::where($dupColumn, $dupValue);
        if ($landing) {
            $query->where('landing_page_id', $landing->id);
        }
        $existingLead = $query->first();

        if ($existingLead) {
            $enrollment = MarathonEnrollment::where('lead_id', $existingLead->id)->first();
            if ($enrollment) {
                $this->attachTelegramMagnet($existingLead);

                // H5085: тот же запрет, что и в register() — токен чужого лида
                // по знанию контакта не выдаём.
                return redirect()->route('marathon.january.show')
                    ->with('marathon_result', $enrollment->quiz_goal)
                    ->with('marathon_track', $enrollment->track)
                    ->with('marathon_paid', $enrollment->isPaidConfirmed())
                    ->with('marathon_contact', $existingLead->contact);
            }
            $lead = $existingLead;
        } else {
            $lead = Lead::create($leadData);
        }

        $enrollment = MarathonEnrollment::create([
            'lead_id' => $lead->id,
            'track' => $validated['track'],
            'cohort' => MarathonEnrollment::COHORT_DEVA,
            'quiz_goal' => $validated['quiz_goal'],
            'ab_arm' => MarathonEnrollment::computeArm($lead->id),
            'day0_started_at' => now(),
        ]);

        $this->attachTelegramMagnet($lead);

        return redirect()->route('marathon.january.show')
            ->with('marathon_result', $enrollment->quiz_goal)
            ->with('marathon_telegram_link', $this->deepLink($lead))
            ->with('marathon_track', $enrollment->track)
            ->with('marathon_paid', $enrollment->isPaidConfirmed())
            ->with('marathon_contact', $lead->contact);
    }

    /** H445 Phase 5 — mirrors pay(), scoped to the January landing/redirect. */
    public function payJanuary(Request $request, TochkaPaymentService $tochka): RedirectResponse
    {
        $rlKey = 'marathon-january-pay:'.$request->ip();
        if (RateLimiter::tooManyAttempts($rlKey, 1)) {
            abort(429, 'Слишком частые запросы. Подождите несколько секунд.');
        }
        RateLimiter::hit($rlKey, 5);

        $validated = $request->validate([
            'contact' => 'required|string',
            'email' => ['required', 'string', 'max:255', new HouseEmail],
        ]);

        $landing = LandingPage::where('slug', config('marathon.january_landing_slug'))->first();

        $leadQuery = Lead::where('contact', $validated['contact']);
        if ($landing) {
            $leadQuery->where('landing_page_id', $landing->id);
        }
        $lead = $leadQuery->first();

        if (! $lead) {
            return back()->with('error', 'Сначала зарегистрируйтесь на марафон — контакт не найден.');
        }

        $enrollment = MarathonEnrollment::where('lead_id', $lead->id)->first();

        abort_unless(
            $enrollment && $enrollment->isPaidTrack(),
            403,
            'Трек «с проверкой» не выбран при регистрации на марафон.'
        );

        if ($enrollment->isPaidConfirmed()) {
            return redirect()->route('marathon.january.show')
                ->with('marathon_result', $enrollment->quiz_goal)
                ->with('marathon_track', $enrollment->track)
                ->with('marathon_paid', true);
        }

        try {
            $user = $this->resolveUserForCheckout($validated['email'], $lead);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $amount = (float) config('marathon.paid_track_price');

        $payment = $this->pendingMarathonPayment($user, $lead, $enrollment, $amount);

        $purpose = 'Заказ №'.$payment->id.' | Марафон «с проверкой» (деванагари)';

        try {
            $response = $tochka->createPaymentWithReceipt(
                user: $user,
                amount: $amount,
                purpose: $purpose,
                itemName: 'Марафон «Консультация по онлайн-курсам ОРС» (деванагари) — трек «с проверкой»',
                payment: $payment,
            );
        } catch (ConnectionException $e) {
            if ($payment->wasRecentlyCreated) {
                $payment->update(['status' => 'failed']);
            }

            Log::error('Tochka недоступна (marathon_paid_january)', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Сервис оплаты временно недоступен. Попробуйте позже.');
        }

        if ($response->successful() && isset($response['Data']['paymentLink'])) {
            $payment->update(['transaction_id' => $response['Data']['paymentLinkId']]);

            return redirect()->away($response['Data']['paymentLink']);
        }

        if ($payment->wasRecentlyCreated) {
            $payment->update(['status' => 'failed']);
        }

        Log::error('Ошибка Точка Эквайринг (marathon_paid_january)', [
            'payment_id' => $payment->id,
            'status' => $response->status(),
        ]);

        return back()->with('error', 'Сервис оплаты временно недоступен. Попробуйте позже.');
    }

    /**
     * H483 — Day 1/2 tap-choice recognition page. Keyed by the lead's
     * existing magnet_token (H446/H464), no new token needed. 404 for an
     * unknown token or a day that doesn't match an enrolled lead.
     */
    public function day(int $day, string $token): Response
    {
        $lead = Lead::where('magnet_token', $token)->firstOrFail();
        $enrollment = MarathonEnrollment::where('lead_id', $lead->id)->firstOrFail();

        // H445 Phase 1 — per-cohort content (falls back to the shared `zero`
        // default when the enrollment's cohort has no day{N}_quiz override).
        $quiz = $enrollment->content("day{$day}_quiz");

        // H445 Phase 4 (H546) — `deva` cohort's Day 2 is mantra reading, not
        // the `zero` cohort's tap-choice grammar quiz. `$quiz` still resolves
        // (falls back to the shared default) but is unused by the view once
        // `$mantra` is present — see resources/views/marathon/day2.blade.php.
        $mantra = ($day === 2 && $enrollment->isDevaCohort())
            ? $enrollment->content('day2_mantra')
            : null;

        abort_if($quiz === null && $mantra === null, 404);

        $response = response(view("marathon.day{$day}", [
            'quiz' => $quiz,
            'mantra' => $mantra,
            'day' => $day,
            'token' => $token,
            'enrollment' => $enrollment,
            'groupSessionAvailable' => $enrollment->isDevaCohort() || BeginnerPilotOffer::supportAvailable(),
            'personalReviewEntitled' => $enrollment->isPaidConfirmed(),
        ]));

        // A server-rendered Day 1 page is a start, never merely a delivery.
        if ($day === 1) {
            MarathonEnrollment::whereKey($enrollment->id)->whereNull('day1_started_at')
                ->update(['day1_started_at' => now()]);
        }

        return $response;
    }

    /**
     * H483 — marks the tap sequence finished (day{N}_engaged_at, distinct
     * from day{N}_completed_at which means "delivered" — see H464/H471,
     * do NOT conflate). Day 2 optionally persists the Day-3 consultation
     * question (day2_question, column exists since H446, unused until now).
     */
    public function completeDay(int $day, string $token, Request $request): RedirectResponse
    {
        $lead = Lead::where('magnet_token', $token)->firstOrFail();
        $enrollment = MarathonEnrollment::where('lead_id', $lead->id)->firstOrFail();

        $validated = $request->validate([
            // Client wall-clock on the quiz page; 0..2h hard cap (anti-spam).
            'duration_seconds' => 'nullable|integer|min:0|max:7200',
            'question' => 'nullable|string|max:2000',
        ]);

        $updates = [];
        $duration = isset($validated['duration_seconds'])
            ? (int) $validated['duration_seconds']
            : null;

        if ($day === 1 && $enrollment->day1_engaged_at === null) {
            $updates['day1_engaged_at'] = now();
            if ($duration !== null) {
                $updates['day1_quiz_seconds'] = $duration;
            }
        }

        if ($day === 2) {
            if ($enrollment->day2_engaged_at === null) {
                $updates['day2_engaged_at'] = now();
                if ($duration !== null) {
                    $updates['day2_quiz_seconds'] = $duration;
                }
            }

            $question = trim((string) ($validated['question'] ?? ''));
            if ($question !== '' && $enrollment->day2_question === null) {
                $updates['day2_question'] = mb_substr($question, 0, 2000);
            }
        }

        if ($updates !== []) {
            $enrollment->update($updates);
        }

        return redirect()->route('marathon.day', ['day' => $day, 'token' => $token])
            ->with('marathon_day_done', true);
    }

    /**
     * H445 Phase 2 — `deva` cohort only (404 for `zero` — nothing to grade
     * for an all-zero audience, H440 §1a). Already-taken redirects straight
     * to the result rather than re-grading (idempotent, same shape as the
     * paid-checkout idempotency in `pay()`).
     */
    public function levelQuiz(string $token): View|RedirectResponse
    {
        $lead = Lead::where('magnet_token', $token)->firstOrFail();
        $enrollment = MarathonEnrollment::where('lead_id', $lead->id)->firstOrFail();

        abort_unless($enrollment->isDevaCohort(), 404);

        if ($enrollment->hasTakenLevelQuiz()) {
            return redirect()->route('marathon.level-quiz.result', ['token' => $token]);
        }

        $quiz = $enrollment->content('level_quiz');
        abort_if($quiz === null, 404);

        return view('marathon.level-quiz', [
            'quiz' => $quiz,
            'token' => $token,
        ]);
    }

    /**
     * Scores server-side from the enrollment's own `content('level_quiz')`
     * bank — the client posts which option index it picked per step, never
     * a client-computed score, so a tampered request can't inflate the
     * level. Idempotent: a second submit doesn't re-grade (quiz_level once
     * set is authoritative for Day 1/2 branching, see H545/H546).
     */
    public function completeLevelQuiz(string $token, Request $request): RedirectResponse
    {
        $lead = Lead::where('magnet_token', $token)->firstOrFail();
        $enrollment = MarathonEnrollment::where('lead_id', $lead->id)->firstOrFail();

        abort_unless($enrollment->isDevaCohort(), 404);

        if (! $enrollment->hasTakenLevelQuiz()) {
            $quiz = $enrollment->content('level_quiz');
            $steps = (array) ($quiz['steps'] ?? []);

            $picks = (array) $request->input('picks', []);

            $score = 0;
            foreach ($steps as $i => $step) {
                if (isset($picks[$i]) && (int) $picks[$i] === (int) $step['correct']) {
                    $score++;
                }
            }

            $enrollment->update(['quiz_level' => $score]);
        }

        return redirect()->route('marathon.level-quiz.result', ['token' => $token]);
    }

    /** H445 Phase 2 — result page, no further grading. */
    public function levelQuizResult(string $token): View
    {
        $lead = Lead::where('magnet_token', $token)->firstOrFail();
        $enrollment = MarathonEnrollment::where('lead_id', $lead->id)->firstOrFail();

        abort_unless($enrollment->isDevaCohort() && $enrollment->hasTakenLevelQuiz(), 404);

        $quiz = $enrollment->content('level_quiz');
        $total = count((array) ($quiz['steps'] ?? []));

        return view('marathon.level-quiz-result', [
            'score' => $enrollment->quiz_level,
            'total' => $total,
            'token' => $token,
        ]);
    }

    /**
     * Залогиненный — текущий. Гость с НОВЫМ email — создаём аккаунт и логиним
     * (без пароля, без surname/city — марафонский захват их не собирает).
     * Гость с СУЩЕСТВУЮЩИМ email — отказ (защита от account takeover, как в
     * TrialController::resolveUser()).
     */
    private function resolveUserForCheckout(string $email, Lead $lead): User
    {
        if (auth()->check()) {
            return auth()->user();
        }

        $existing = User::where('email', User::normalizeEmail($email))->first();
        if ($existing) {
            throw ValidationException::withMessages([
                'email' => 'У вас уже есть аккаунт с этим email. Войдите в личный кабинет — и оплатите оттуда.',
            ]);
        }

        $user = User::create([
            'email' => $email,
            'name' => $lead->name ?: 'Участник марафона',
            'password' => Hash::make(Str::random(12)),
            // Рассылка — только если на регистрации марафона дали согласие
            // (дефолт колонки теперь false, 152-ФЗ / 38-ФЗ).
            'wants_email_announcements' => (bool) $lead->is_promo_agreed,
            'wants_messenger_announcements' => (bool) $lead->is_promo_agreed,
        ]);

        app(AttributionService::class)->applyToNewUser($user);

        auth()->login($user);

        return $user;
    }

    /**
     * Attaches a magnet_token/magnet_channel='telegram' to the lead if it
     * doesn't already have one — the same generic mechanism LeadController
     * uses for lead-magnet files (Lead::magnet_token is not landing-magnet-
     * specific). Once the lead starts the bot with this token, the existing
     * unmodified ProcessTelegramMagnetUpdate webhook path sets
     * telegram_chat_id; marathon:deliver-due (H464) then finds them by it.
     */
    private function attachTelegramMagnet(Lead $lead): void
    {
        if ($lead->magnet_token) {
            return;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $lead->update([
                    'magnet_token' => Str::random(12),
                    'magnet_channel' => 'telegram',
                ]);

                return;
            } catch (QueryException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException("Не удалось сгенерировать уникальный magnet_token для Lead #{$lead->id}");
    }

    private function deepLink(Lead $lead): ?string
    {
        if (! $lead->magnet_token) {
            return null;
        }

        $channel = app(DeliveryChannelManager::class)->get('telegram');

        return $channel instanceof TelegramDeliveryChannel
            ? $channel->buildDeepLink($lead->magnet_token)
            : null;
    }

    /**
     * Повторная отправка формы до оплаты банка не должна плодить второй pending
     * того же лида: обе ссылки можно оплатить, а paid_at ставится один раз.
     */
    private function pendingMarathonPayment(User $user, Lead $lead, MarathonEnrollment $enrollment, float $amount): Payment
    {
        return DB::transaction(function () use ($user, $lead, $enrollment, $amount): Payment {
            MarathonEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();

            $existing = Payment::query()
                ->where('lead_id', $lead->id)
                ->where('tariff', 'marathon_paid')
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            return Payment::create([
                'user_id' => $user->id,
                'lead_id' => $lead->id,
                'course_id' => null,
                'amount' => $amount,
                'tariff' => 'marathon_paid',
                'status' => 'pending',
            ]);
        });
    }
}
