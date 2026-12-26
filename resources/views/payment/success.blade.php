{{-- Страница возврата с оплаты — redirectUrl Точки (H1285).
     Только отображение: статус платежа здесь НЕ меняется — источник истины
     вебхук Точки (см. комментарий в PaymentController::fail() о том, почему
     GET-возврату с банка нельзя доверять). Три состояния: оплата подтверждена
     вебхуком / банк принял, ждем подтверждения / гость (сессия не пережила
     редирект через банк). --}}
@extends('layouts.shop')

@section('title', 'Оплата')

@php
    // Пиксель ВК витрины (layouts/shop → partials/shop-vk-pixel) уже считает просмотр.
    $shopVkPixelId = \App\Support\ShopVkPixel::id();
    // Сумма и номер заказа уходят в счётчики только владельцу платежа.
    // Гость с подписанной ссылкой видит просьбу войти, без суммы в HTML.
    $viewerOwnsPayment = auth()->check()
        && $payment
        && (int) auth()->id() === (int) $payment->user_id;

    // Название покупки: курс — как раньше; подписка — её уровень и срок, теми же
    // именами, что на /klub (MembershipLabels). Только отображение: уровень
    // читается из неизменяемого ключа платежа, статус здесь не решается.
    // Пустые уровень/срок (ключ без уровня) страница не угадывает — просто «Подписка».
    $membershipPlan = app(\App\Services\Membership\MembershipLabels::class)->planForPayment($payment ?? null);
    $purchaseTitle = $membershipPlan === null
        ? ($payment?->course?->title ?? 'Курс')
        : trim('Подписка '
            .($membershipPlan['label'] !== '' ? '«'.$membershipPlan['label'].'»' : '')
            .($membershipPlan['term'] !== '' ? ' — на '.$membershipPlan['term'] : ''));
@endphp

@push('head')
    {{-- Счетчики доступны, только если сессия пришла из промо-воронки
         (LeadFlashBuilder кладет yandex_id/vk_id в сессию). На прямом чекауте
         их нет — блок молчит. Паттерн — promo/thankyou.blade.php. --}}
    @if(session('yandex_id'))
        @include('partials.analytics-gate')
<script type="text/javascript">ssConsent.onAnalytics(function () {
           (function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
           m[i].l=1*new Date();
           for (var j = 0; j < document.scripts.length; j++) {if (document.scripts[j].src === r) { return; }}
           k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
           (window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");

           ym({{ session('yandex_id') }}, "init", {
                clickmap:true,
                trackLinks:true,
                accurateTrackBounce:true,
                webvisor:true
           });
});
        </script>
    @endif
    @if(session('vk_id') && (string) session('vk_id') !== $shopVkPixelId)
        @include('partials.analytics-gate')
<script type="text/javascript">ssConsent.onAnalytics(function () {
            var _tmr = window._tmr || (window._tmr = []);
            _tmr.push({id: "{{ session('vk_id') }}", type: "pageView", start: (new Date()).getTime()});
            (function (d, w, id) {
                if (d.getElementById(id)) return;
                var ts = d.createElement("script"); ts.type = "text/javascript"; ts.async = true; ts.id = id;
                ts.src = "https://top-fwz1.mail.ru/js/code.js";
                var f = function () {var s = d.getElementsByTagName("script")[0]; s.parentNode.insertBefore(ts, s);};
                if (w.opera == "[object Opera]") { d.addEventListener("DOMContentLoaded", f, false); } else { f(); }
            })(document, window, "tmr-code");
});
        </script>
    @endif
@endpush

@section('content')
<div class="container mx-auto px-4 py-14 md:py-20">
    <div class="max-w-xl mx-auto">
        <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-8 md:p-10 text-gray-900 text-center">

            @auth
                @if($confirmed)
                    @php
                        $returnCourse = $payment?->course;
                        $learner = auth()->user();
                        // Navigation only: use the same course list as the cabinet; the destination keeps its own checks.
                        $opensCourse = $membershipPlan === null
                            && filled($returnCourse?->slug)
                            && (int) $payment->user_id === (int) $learner->id
                            && \App\Models\Course::query()
                                ->openInCabinet($learner)
                                ->whereKey($returnCourse->id)
                                ->exists();
                        $learningUrl = $opensCourse
                            ? route('student.course', $returnCourse->slug)
                            : route('student.dashboard');
                    @endphp
                    {{-- Состояние 1: вебхук уже подтвердил оплату --}}
                    <div class="w-16 h-16 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-6">
                        <i class="fas fa-check text-2xl text-green-600"></i>
                    </div>

                    <h1 class="text-2xl md:text-3xl font-extrabold tracking-tight mb-4">Оплата получена</h1>

                    @if($payment)
                        <div class="flex items-center justify-between gap-4 bg-gray-50 border border-gray-100 rounded-2xl px-5 py-4 mb-6 text-left">
                            <span class="font-bold text-gray-900">{{ $purchaseTitle }}</span>
                            <span class="shrink-0 tabular-nums font-extrabold text-gray-900">{{ number_format($payment->amount, 0, '.', ' ') }} ₽</span>
                        </div>
                    @endif

                    @if($membershipPlan !== null && $membershipPlan['ends_at'] !== null)
                        <p class="text-gray-600 leading-relaxed mb-2">
                            Подписка активна до {{ $membershipPlan['ends_at']->translatedFormat('d F Y') }}.
                            Что входит и как продлить — на главной кабинета.
                        </p>
                    @elseif($opensCourse)
                        <p class="text-gray-600 leading-relaxed mb-2">
                            На странице курса будут видны открытые занятия и материалы.
                        </p>
                    @else
                        <p class="text-gray-600 leading-relaxed mb-2">
                            Проверьте доступ к занятиям и материалам в личном кабинете.
                        </p>
                    @endif
                    <p class="text-sm text-gray-400 mb-8">
                        Кассовый чек придет на почту, указанную при оплате.
                    </p>

                    <a data-testid="payment-learning-next-step" href="{{ $learningUrl }}"
                       class="inline-flex justify-center items-center py-4 px-8 rounded-2xl shadow-lg shadow-orange-200/70 text-lg font-extrabold text-white bg-gradient-to-r from-brand to-brand-hover hover:shadow-xl hover:shadow-orange-300/60 hover:-translate-y-0.5 transition-all duration-200">
                        {{ $opensCourse ? 'Открыть курс' : 'Перейти к обучению' }}
                    </a>

                    {{-- Рекомендация школы (H1294): просьба в момент максимума
                         доверия — сразу после подтвержденной оплаты. Строки:
                         docs/copy/money-referral-invite-ask.md. --}}
                    <div class="mt-10 pt-6 border-t border-gray-100 text-left">
                        <p class="text-sm font-bold text-gray-700 mb-1">Порекомендовать школу</p>
                        <p class="text-sm text-gray-500 leading-relaxed">
                            Если среди ваших знакомых есть человек, которому санскрит был бы в
                            радость, — поделитесь личной ссылкой из
                            <a href="{{ route('student.dashboard') }}#referral" class="font-semibold text-brand hover:underline">кабинета</a>.
                            Когда приглашенный впервые оплатит курс, мы зачислим вам
                            {{ number_format((int) config('referral.credit_amount', 500), 0, '.', ' ') }} ₽
                            в знак благодарности — сумма зачтется при вашей следующей покупке автоматически.
                        </p>
                    </div>
                @else
                    {{-- Состояние 2: банк принял платеж, вебхук еще не подтвердил --}}
                    <div class="w-16 h-16 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-6">
                        <i class="fas fa-clock text-2xl text-amber-600"></i>
                    </div>

                    <h1 class="text-2xl md:text-3xl font-extrabold tracking-tight mb-4">Платеж принят</h1>

                    @if($payment)
                        <div class="flex items-center justify-between gap-4 bg-gray-50 border border-gray-100 rounded-2xl px-5 py-4 mb-6 text-left">
                            <span class="font-bold text-gray-900">{{ $purchaseTitle }}</span>
                            <span class="shrink-0 tabular-nums font-extrabold text-gray-900">{{ number_format($payment->amount, 0, '.', ' ') }} ₽</span>
                        </div>
                    @endif

                    <p class="text-gray-600 leading-relaxed mb-2">
                        Банк подтверждает оплату — обычно это занимает пару минут.
                        Доступ откроется автоматически.
                    </p>
                    <p class="text-gray-600 leading-relaxed mb-2">
                        Если через 10 минут доступа все еще нет — напишите нам в
                        <a href="https://t.me/rusamskrtam" target="_blank" rel="noopener noreferrer" class="font-semibold text-brand hover:underline">Telegram</a>,
                        мы разберемся.
                    </p>
                    <p class="text-sm text-gray-400 mb-8">
                        Кассовый чек придет на почту, указанную при оплате.
                    </p>

                    <a href="{{ route('student.dashboard') }}"
                       class="inline-flex justify-center items-center py-4 px-8 rounded-2xl shadow-lg shadow-orange-200/70 text-lg font-extrabold text-white bg-gradient-to-r from-brand to-brand-hover hover:shadow-xl hover:shadow-orange-300/60 hover:-translate-y-0.5 transition-all duration-200">
                        Перейти в личный кабинет
                    </a>
                @endif
            @else
                {{-- Состояние 3: гость — сессия не пережила редирект через банк --}}
                <div class="w-16 h-16 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-6">
                    <i class="fas fa-clock text-2xl text-amber-600"></i>
                </div>

                <h1 class="text-2xl md:text-3xl font-extrabold tracking-tight mb-4">Платеж принят</h1>

                <p class="text-gray-600 leading-relaxed mb-2">
                    Войдите в аккаунт — доступ откроется в течение пары минут.
                </p>
                <p class="text-gray-600 leading-relaxed mb-8">
                    Если через 10 минут доступа все еще нет — напишите нам в
                    <a href="https://t.me/rusamskrtam" target="_blank" rel="noopener noreferrer" class="font-semibold text-brand hover:underline">Telegram</a>,
                    мы разберемся.
                </p>

                <a href="{{ route('login') }}"
                   class="inline-flex justify-center items-center py-4 px-8 rounded-2xl shadow-lg shadow-orange-200/70 text-lg font-extrabold text-white bg-gradient-to-r from-brand to-brand-hover hover:shadow-xl hover:shadow-orange-300/60 hover:-translate-y-0.5 transition-all duration-200">
                    Войти в аккаунт
                </a>
            @endauth

            <div class="mt-8">
                <a href="{{ url('/') }}" class="text-sm text-gray-400 hover:text-gray-600 transition-colors">
                    На главную
                </a>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
    {{-- H2378: payment_success — session landing counter OR shop-wide counter
         (layouts/shop now includes partials/shop-metrika). --}}
    <script>
    document.addEventListener("DOMContentLoaded", function () {
        {{-- A return URL is not proof of payment; only the webhook-confirmed state is. --}}
        @if($confirmed && $viewerOwnsPayment)
            @if(session('yandex_id'))
                if (typeof ym !== 'undefined') {
                    ym({{ session('yandex_id') }}, 'reachGoal', 'payment_success');
                }
            @elseif(config('analytics.metrika.enabled') && config('analytics.metrika.shop_counter_id'))
                {{-- Напрямую, не через shopReachGoal: тот шлёт ещё и в пиксель ВК
                     витрины, а ВК-цель payment_success ставится ниже отдельно —
                     иначе она ушла бы дважды. --}}
                if (typeof ym !== 'undefined') {
                    ym({{ config('analytics.metrika.shop_counter_id') }}, 'reachGoal', 'payment_success');
                }
            @endif
        @endif
        {{-- Метрика access_renewal_complete (MG 18-09-2026): self-service
             платеж подтвержден = продление завершено (повторная оплата = LTV).
             Truth — access.renewal.complete в activity_events
             (PaymentTelemetryObserver); здесь только браузерный дубль. --}}
        @if($confirmed && $viewerOwnsPayment && ($payment?->is_self_service ?? false))
            if (typeof window.shopReachGoal === 'function') {
                window.shopReachGoal('access_renewal_complete');
            }
        @endif
        {{-- ВК: пиксель промо-воронки из сессии и/или пиксель витрины; если это
             один и тот же ID — цель уходит один раз. VK Ads оптимизирует рекламу
             на эту цель, поэтому шлём её только для ПОДТВЕРЖДЁННОЙ оплаты и один
             раз на платёж (повторное открытие страницы 30-09-2026 дало две
             конверсии на одну тестовую оплату). value — сумма платежа, для
             выручки/ROMI в кабинете VK Ads. --}}
        @if($confirmed && $viewerOwnsPayment && (session('vk_id') || $shopVkPixelId))
            (function () {
                var onceKey = 'vk_payment_success_{{ $payment->id }}';
                try {
                    if (localStorage.getItem(onceKey)) return;
                    localStorage.setItem(onceKey, '1');
                } catch (e) { /* без localStorage — шлём, как раньше */ }
                var _tmr = window._tmr || (window._tmr = []);
                var value = @json((float) $payment->amount);
                @if(session('vk_id'))
                    _tmr.push({ type: 'reachGoal', id: "{{ session('vk_id') }}", goal: 'payment_success', value: value });
                @endif
                @if($shopVkPixelId && (string) session('vk_id') !== $shopVkPixelId)
                    _tmr.push({ type: 'reachGoal', id: "{{ $shopVkPixelId }}", goal: 'payment_success', value: value });
                @endif
            })();
        @endif
    });
    </script>
@endpush
