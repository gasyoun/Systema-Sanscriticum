{{--
    Подписка кабинета: какой уровень куплен и до когда (решение Ивана 08-12-2026).

    До этого карточка была только в классическом кабинете и называла любой
    платный уровень «Клуб», а на проде (CABINET_HYBRID) её не было вовсе:
    оплативший «Максимальный» нигде не видел, что именно у него активно.
    Здесь одна карточка на оба макета главной плюс строка на «Записях»
    ($compact = true).

    Кому: действующий ПЛАТНЫЙ период. Бесплатному уровню («Базовый») карточка
    не показывается — «активна, оплачена до» о бесплатном гранте было бы
    неправдой. Название уровня — MembershipLabels: те же имена, что на /klub.

    Это статус купленного, а не оффер: в recovery-состоянии карточка остаётся,
    гасится только кнопка продления (R29: «предложений о покупках нет»).

    Формулировки ограничены §2.4 спецификации членства: заканчивается ПРАВО
    доступа, а не «доступ будет отозван» — открытые уроки у студента не
    отбираются.
--}}
@php
    $membership = $clubMembership ?? null;
    // Уровень — только через MembershipLabels: у строки периода его может не быть
    // (деплой без колонки tier_code, период до уровней), и карточка статуса
    // не имеет права ронять из-за этого кабинет.
    $planTier = $membership instanceof \App\Models\ClubMembership
        ? app(\App\Services\Membership\MembershipLabels::class)->tierForMembership($membership)
        : null;
    $showMembershipStatus = $planTier instanceof \App\Enums\MembershipTier
        && $planTier !== \App\Enums\MembershipTier::Free;
    $buhlerCards = app(\App\Services\Membership\BuhlerPupilSupplements::class)->cardsFor(auth()->user());
@endphp
@foreach($buhlerCards as $chapter => $url)
    <p class="mb-4">
        <a class="font-bold text-brand hover:underline" href="{{ $url }}">
            Бюлер {{ $chapter === 31 ? 'XXXI' : 'XXXII' }}: условия упражнений (PDF)
        </a>
    </p>
@endforeach
@if($showMembershipStatus)
@php
    $labels = app(\App\Services\Membership\MembershipLabels::class);
    $planLabel = $labels->quoted($planTier);
    $planName = $labels->forTier($planTier);
    $renewalOff = $membership->renewalCancelled();
    $paidUntil = $membership->ends_at->translatedFormat('d F Y');
    $landingUrl = config('features.club_membership') ? route('membership.landing') : '';
    // H8973 S-F1: «Оптимальный» (basic) снят с витрины трёхплановым предложением
    // H8790 — на включённой /klub карточки basic нет, и «Продлить» вёл туда, где
    // его план не купить. Уровням витрины остаётся /klub, «Оптимальному» — прямая
    // ссылка на штатный чекаут месячного базового тарифа (тот же builder, что на
    // витрине: route('checkout.show', $tariff)). Строки нет или она не активна —
    // остаётся витрина, маршрут не выдумываем. Только отображение: ни
    // PaymentController, ни цены, ни права доступа это не затрагивает.
    $renewalUrl = $landingUrl;
    if ($planTier === \App\Enums\MembershipTier::Basic && $landingUrl !== '') {
        $basicTariff = \App\Models\Course::query()
            ->where('slug', (string) config('membership.club.course_slug', 'club'))
            ->first()
            ?->tariffs()
            ->where('is_active', true)
            ->where('membership_months', 1)
            ->where('membership_tier', \App\Enums\MembershipTier::Basic->value)
            ->first();
        $renewalUrl = $basicTariff instanceof \App\Models\Tariff
            ? route('checkout.show', $basicTariff)
            : $landingUrl;
    }
    $included = $labels->includesFor($planTier);
@endphp
@if(! empty($compact))
    {{-- «Записи»: одна строка вместо продающей карточки «скоро · осень 2026» --}}
    <div class="mb-3 text-[10px] font-bold uppercase tracking-widest text-gray-400">Подписка</div>
    <section class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm mb-6" aria-label="Подписка" data-membership-status>
        <p class="text-base font-extrabold text-[#101010]">
            Подписка {{ $planLabel }}
            <span class="{{ $renewalOff ? 'text-amber-700' : 'text-emerald-700' }}">{{ $renewalOff ? '· продление отключено, работает до' : '· активна до' }} {{ $paidUntil }}</span>
        </p>
        {{-- Формулировка нейтральна к витрине: «Шикша» записей не открывает
             (архив — только у «Ария»), поэтому не «записи видны здесь». --}}
        <p class="mt-1 text-sm text-gray-600">
            Всё, что открывает подписка, работает, пока она действует.
            Купленные курсы остаются вашими.
            <a href="{{ route('student.dashboard') }}" class="font-bold text-brand hover:underline">Подробнее — на главной кабинета</a>
        </p>
    </section>
@else
    <section class="mb-6 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm" aria-label="Подписка" data-membership-status>
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="text-[10px] font-bold uppercase tracking-widest text-gray-400 mb-1">Подписка</p>
                <h3 class="text-lg font-extrabold text-[#101010]">{{ $planLabel }}</h3>
                <p class="mt-1 flex flex-wrap items-center gap-2 text-sm text-gray-600">
                    <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-extrabold {{ $renewalOff ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800' }}">
                        {{ $renewalOff ? 'Продление отключено' : 'Активна' }}
                    </span>
                    <span>Оплачена до {{ $paidUntil }}</span>
                </p>
            </div>
            {{-- Сказавшему «не продлевать» кнопку продажи не показываем: у него
                 есть «Включить продление обратно», а пара «Продление отключено» +
                 «Продлить» читается как противоречие. --}}
            @if(! $renewalOff && $landingUrl !== '' && empty($suppressOffers))
                <a href="{{ $renewalUrl }}"
                   class="shrink-0 inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold transition-colors">
                    Продлить
                </a>
            @endif
        </div>

        @if($included !== [])
            <ul class="mt-4 flex flex-col gap-1.5 text-sm text-gray-600">
                @foreach ($included as $item)
                    <li class="flex items-start gap-2">
                        <i class="fas fa-check text-emerald-600 text-xs mt-1.5"></i><span>{{ $item }}</span>
                    </li>
                @endforeach
            </ul>
        @endif

        <p class="mt-4 text-xs text-gray-500 leading-relaxed">
            @if ($renewalOff)
                Мы не будем напоминать о продлении; всё перечисленное работает до {{ $paidUntil }}.
            @else
                Продление ручное: подписка не списывает деньги с карты сама, новый срок прибавляется
                к текущему, а не начинается заново.
            @endif
            Когда подписка заканчивается, заканчивается <strong>право доступа</strong>: страницы,
            которые давала подписка, перестают открываться, новые записи в полку не добавляются.
            Уроки, которые вы уже открыли, мы у вас не отбираем — ссылки на видео продолжают
            работать. Купленные курсы, домашние задания и сертификаты подписка не затрагивает.
        </p>

        @if(config('features.membership_cancellation'))
            <div class="mt-4">
                @if ($renewalOff)
                    <form method="POST" action="{{ route('student.membership.resume') }}">
                        @csrf
                        <button type="submit"
                                class="px-4 py-2 bg-gray-900 text-white text-sm font-bold rounded-xl hover:bg-black transition-colors">
                            Включить продление обратно
                        </button>
                    </form>
                @else
                    <form method="POST" action="{{ route('student.membership.cancel') }}"
                          onsubmit="return confirm('Отключить продление? {{ $planName }} продолжит работать до {{ $membership->ends_at->translatedFormat('d.m.Y') }}.');">
                        @csrf
                        <button type="submit"
                                class="px-4 py-2 bg-gray-50 text-gray-900 text-sm font-bold rounded-xl border border-gray-200 hover:bg-gray-100 transition-colors">
                            Не продлевать
                        </button>
                    </form>
                @endif
            </div>
        @endif
    </section>
@endif
@endif
