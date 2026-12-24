@extends('layouts.student')

@section('title', 'Оплата и доступ')
@section('header', 'Оплата и доступ')

@section('content')
@php
    /** @var \App\Services\Cabinet\RecoveryState $recovery */
    $recovery = $recovery ?? \App\Services\Cabinet\RecoveryState::normal();
    // Гибридная «Оплата и доступ» недобирала два действия, которые классическая
    // вкладка «Мои долги» умеет: «Погасить всё» по графику и «Перенести дату»
    // (один раз, ≤14 дней). Флаг OFF — разметка ровно как раньше.
    $debtActions = (bool) config('features.hybrid_access_debt_actions');
@endphp

<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-8 font-nunito">
    @include('student.partials.flash-messages')
    <h2 class="text-3xl font-extrabold text-[#101010] mb-2">Оплата и доступ</h2>
    <p class="text-gray-500 mb-6">Что требует внимания и что уже открыто.</p>

    @if ($recovery->active)
        <section class="mb-6 rounded-2xl border border-red-200 bg-red-50 p-5" aria-label="Проблема с доступом" id="why">
            <h3 class="text-lg font-extrabold text-red-900 mb-2">{{ $recovery->headline }}</h3>
            <p class="text-sm text-red-800/90 leading-relaxed">{{ $recovery->detail }}</p>
        </section>
    @endif

    {{-- Always offer-suppressed on this page (R2 / B v2 access.html) --}}
    <div class="mb-3 text-[10px] font-bold uppercase tracking-widest text-gray-400">Требует внимания</div>

    @if ($debts->isEmpty() && ! $recovery->active)
        <div class="rounded-2xl border border-emerald-100 bg-emerald-50/50 p-5 mb-8">
            <p class="text-sm font-bold text-emerald-800">Сейчас нет открытых проблем с оплатой.</p>
        </div>
    @else
        <div class="space-y-3 mb-8">
            @foreach ($debts as $debt)
                @php $opts = $debtPayOptions[$debt->course_id] ?? null; @endphp
                <article id="debt-course-{{ $debt->course_id }}" class="rounded-2xl border border-amber-100 bg-white p-5 shadow-sm scroll-mt-24">
                    <h3 class="font-extrabold text-[#101010]">{{ $debt->course->title ?? 'Курс' }}</h3>
                    @if (! empty($debt->debt_label))
                        <p class="text-sm text-gray-600 mt-1">{{ $debt->debt_label }}</p>
                    @endif
                    @if ($debt->has_arrangement && ! $debt->is_installment && $debt->promise)
                        {{-- Одиночное обещание: дата оплаты видна сразу, как в классической вкладке «Мои долги». --}}
                        <div class="mt-3 rounded-xl border border-emerald-100 bg-emerald-50/60 px-4 py-3" data-testid="debt-promise-date">
                            <div class="text-[10px] font-bold uppercase tracking-widest {{ $debt->promise_overdue ? 'text-red-600' : 'text-emerald-700' }}">
                                {{ $debt->promise_overdue ? 'Срок оплаты прошел' : 'Договоренность' }}
                            </div>
                            <div class="text-sm font-semibold text-gray-800 mt-0.5">
                                Оплата до {{ $debt->promise->promised_at?->format('d.m.Y') }}
                                @if ($debt->promise->amount)
                                    · {{ number_format((float) $debt->promise->amount, 0, ',', ' ') }} ₽
                                @endif
                            </div>
                            @if ($debt->promise->note)
                                <div class="text-xs text-gray-500 mt-1">{{ $debt->promise->note }}</div>
                            @endif
                        </div>
                    @endif
                    @if ($debt->has_arrangement && $debt->is_installment)
                        {{-- Рассрочка: полный график платежей с отметками статуса — как во
                             вкладке «Мои долги» классического кабинета (dashboard.blade.php).
                             Данные те же: StudentDebtsService::forUser() (отменённые взносы
                             туда не попадают). --}}
                        <div class="mt-3 rounded-xl border border-gray-100 bg-gray-50/70 px-4 py-3" data-testid="installment-schedule">
                            <div class="flex items-center justify-between gap-3">
                                <span class="text-[10px] font-bold uppercase tracking-widest text-gray-400">Рассрочка</span>
                                @if ($debt->overdue_count > 0)
                                    <span class="text-xs font-bold text-red-600">Просрочено взносов: {{ $debt->overdue_count }}</span>
                                @endif
                            </div>
                            <ul class="mt-2 space-y-1.5">
                                @foreach ($debt->promises as $p)
                                    @php
                                        $paid = $p->isPaid();
                                        $late = ! $paid && $p->isOverdueOrExpired();
                                        $rowStatus = $paid ? 'paid' : ($late ? 'overdue' : 'upcoming');
                                        $rowText = $paid ? 'text-gray-400 line-through' : ($late ? 'text-red-700 font-bold' : 'text-gray-800');
                                    @endphp
                                    <li class="flex items-center justify-between gap-3 text-sm" data-status="{{ $rowStatus }}">
                                        <span class="flex items-center gap-2">
                                            @if ($paid)
                                                <span class="text-emerald-600 font-bold" aria-hidden="true">✓</span>
                                                <span class="sr-only">Оплачено:</span>
                                            @elseif ($late)
                                                <span class="text-red-600 font-bold" aria-hidden="true">!</span>
                                                <span class="sr-only">Срок прошел:</span>
                                            @else
                                                <span class="text-gray-400" aria-hidden="true">○</span>
                                                <span class="sr-only">Предстоит:</span>
                                            @endif
                                            <span class="{{ $rowText }}">{{ $p->promised_at?->format('d.m.Y') }}</span>
                                        </span>
                                        @if ($p->amount)
                                            <span class="{{ $rowText }}">{{ number_format((float) $p->amount, 0, ',', ' ') }} ₽</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            @if ($debt->plan_remaining)
                                <div class="mt-2 pt-2 border-t border-gray-200/70 flex items-center justify-between gap-3 text-sm">
                                    <span class="text-gray-500">Осталось внести</span>
                                    <span class="font-extrabold text-[#101010]">{{ number_format((float) $debt->plan_remaining, 0, ',', ' ') }} ₽</span>
                                </div>
                            @endif
                        </div>
                    @endif
                    @if (config('features.payment_recovery_cta') && is_array($opts) && ! empty($opts['next']['amount']))
                        <p class="text-sm text-gray-500 mt-1">К оплате: {{ number_format((float) $opts['next']['amount'], 0, ',', ' ') }} ₽</p>
                    @endif
                    @if (is_array($opts) && ! empty($opts['renew']))
                        <a href="{{ $opts['renew']['url'] ?? '#' }}"
                           class="mt-3 inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand text-white text-sm font-bold">
                            Оплатить / продлить
                        </a>
                    @elseif (is_array($opts) && ! empty($opts['next']))
                        {{-- student.debt.promise.pay — POST-маршрут: голая ссылка давала
                             405 (30-09-2026). Форма — как в старом кабинете и на главной. --}}
                        <form method="POST" action="{{ $opts['next']['url'] }}" class="mt-3">
                            @csrf
                            <button type="submit" data-track-event="access.renewal.start" data-track-kind="promise-next"
                                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold">
                                Внести платеж
                            </button>
                        </form>
                    @elseif (config('features.debt_pay_per_block') && is_array($opts) && ($opts['type'] ?? null) === 'tariff')
                        {{-- Поблочный долг (features.debt_pay_per_block): всё разом ИЛИ по
                             одному блоку. Кнопки блоков — штатный чекаут тарифа block_N
                             (DebtPaymentResolver), bundle — как в старом кабинете:
                             GET на bundle-тариф или POST-фолбэк pay-bundle. --}}
                        @php
                            // 17-12-2026: тариф, закрытый гейтом BuhlerBlockClubGate
                            // (блок 13+ Бюлера без «Шикши»/«Ария»), кнопкой не рисуем —
                            // чекаут возвращал на эту же страницу без пояснения, и кнопка
                            // «просто перезагружала» кабинет. Вместо неё — цена
                            // приглушенной плашкой и пояснение под кнопками.
                            $gate = $opts['club_gate'] ?? null;
                            $gatedBlocks = is_array($gate) ? array_map('intval', $gate['blocks'] ?? []) : [];
                            $showWhole = ! is_array($gate) || empty($gate['whole']);
                        @endphp
                        <div class="mt-3 flex flex-wrap gap-2" data-testid="debt-pay-per-block">
                            @if (! empty($opts['full']) && $showWhole)
                                <a href="{{ $opts['full']['url'] }}" data-track-event="access.renewal.start" data-track-kind="full"
                                   class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold">
                                    Оплатить курс
                                </a>
                            @endif
                            @if (! empty($opts['bundle']) && $showWhole)
                                @php $bundleLabel = 'Оплатить все блоки — '.number_format((float) $opts['bundle']['amount'], 0, ',', ' ').' ₽'; @endphp
                                @if (($opts['bundle']['method'] ?? 'POST') === 'GET')
                                    <a href="{{ $opts['bundle']['url'] }}" data-track-event="access.renewal.start" data-track-kind="bundle"
                                       class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold">
                                        {{ $bundleLabel }}
                                    </a>
                                @else
                                    <form method="POST" action="{{ $opts['bundle']['url'] }}">
                                        @csrf
                                        <button type="submit" data-track-event="access.renewal.start" data-track-kind="bundle"
                                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold">
                                            {{ $bundleLabel }}
                                        </button>
                                    </form>
                                @endif
                            @endif
                        </div>
                        @php $hasWhole = $showWhole && (! empty($opts['bundle']) || ! empty($opts['full'])); @endphp
                        @if (! empty($opts['blocks']))
                            @if ($hasWhole)
                                <p class="mt-3 text-xs font-bold uppercase tracking-widest text-gray-400">Или по одному блоку</p>
                            @endif
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach ($opts['blocks'] as $b)
                                    @if (in_array((int) $b['number'], $gatedBlocks, true))
                                        <span aria-disabled="true"
                                              class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-gray-200 text-gray-400 text-sm font-bold cursor-not-allowed">
                                            Блок №{{ $b['number'] }}@if (isset($b['amount'])) — {{ number_format((float) $b['amount'], 0, ',', ' ') }} ₽@endif
                                        </span>
                                    @else
                                        <a href="{{ $b['url'] }}" data-track-event="access.renewal.start" data-track-kind="block"
                                           class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-bold {{ $hasWhole ? 'border border-brand/40 text-brand hover:bg-orange-50' : 'bg-brand hover:bg-brand-hover text-white' }}">
                                            Блок №{{ $b['number'] }}@if (isset($b['amount'])) — {{ number_format((float) $b['amount'], 0, ',', ' ') }} ₽@endif
                                        </a>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                        @if (is_array($gate))
                            <p class="mt-3 rounded-xl border border-amber-100 bg-amber-50/60 px-4 py-3 text-sm text-gray-700" data-testid="debt-club-gate" role="status">
                                {{ $gate['message'] }}
                                <a href="{{ $gate['url'] }}" class="ml-1 font-bold text-brand underline hover:no-underline">Оформить подписку</a>
                            </p>
                        @endif
                        @if (! empty($opts['unpriced_blocks']))
                            <p class="mt-3 text-sm text-gray-500">
                                Блоки №{{ implode(', №', $opts['unpriced_blocks']) }} — оплата через
                                <a href="https://t.me/rusamskrtam" target="_blank" rel="noopener noreferrer" class="text-brand underline hover:no-underline">куратора</a>.
                            </p>
                        @endif
                    @endif

                    @if (config('features.student_self_deferral') && is_array($opts) && ! empty($opts['self_defer']))
                        {{-- Самостоятельная отсрочка плоского долга: дата ≤ 14 дней вперёд,
                             создаётся одиночное обещание на сумму долга. Доступ не открывает. --}}
                        <details class="mt-2 text-xs text-gray-500" data-testid="debt-self-defer">
                            <summary class="cursor-pointer select-none hover:text-gray-700">Отсрочить платёж</summary>
                            <form method="POST" action="{{ $opts['self_defer']['url'] }}" class="mt-2 flex gap-1.5">
                                @csrf
                                <input type="date" name="new_date" required
                                       value="{{ $opts['self_defer']['default_date'] }}"
                                       min="{{ $opts['self_defer']['min_date'] }}"
                                       max="{{ $opts['self_defer']['max_date'] }}"
                                       class="flex-1 rounded border-gray-300 text-xs">
                                <button type="submit" class="px-2.5 py-1 border border-gray-300 hover:bg-gray-50 rounded-lg text-xs font-semibold">ОК</button>
                            </form>
                            <p class="mt-1 text-gray-400">Один раз, не более чем на 2 недели вперёд. Доступ откроется после оплаты.</p>
                        </details>
                    @endif

                    {{-- Флаг hybrid_access_debt_actions: «Погасить всё» и «Перенести дату»,
                         которых в гибридной оболочке не было вовсе (классическая
                         вкладка «Мои долги» их умела). Ссылки на POST-роуты — только
                         формами, иначе 405. --}}
                    @if ($debtActions)
                        @if (is_array($opts) && ! empty($opts['whole']))
                            <form method="POST" action="{{ $opts['whole']['url'] }}" class="mt-2" data-testid="debt-pay-all">
                                @csrf
                                <button type="submit" data-track-event="access.renewal.start" data-track-kind="promise-whole"
                                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-brand/40 text-brand hover:bg-orange-50 text-sm font-bold">
                                    Погасить всё{{ ! empty($opts['whole']['amount']) ? ' ('.number_format((float) $opts['whole']['amount'], 0, '.', ' ').' ₽)' : '' }}
                                </button>
                            </form>
                        @endif

                        {{-- Перенос даты ближайшего обещания (один раз, ≤14 дней) --}}
                        @if (is_array($opts) && ! empty($opts['reschedule']))
                            <details class="mt-2 text-xs text-gray-500" data-testid="debt-reschedule">
                                <summary class="cursor-pointer select-none hover:text-gray-700">Перенести дату</summary>
                                <form method="POST" action="{{ $opts['reschedule']['url'] }}" class="mt-2 flex gap-1.5">
                                    @csrf
                                    <input type="date" name="new_date" value="{{ $opts['reschedule']['current_date'] }}" class="flex-1 rounded border-gray-300 text-xs">
                                    <button type="submit" class="px-2.5 py-1 border border-gray-300 hover:bg-gray-50 rounded-lg text-xs font-semibold">ОК</button>
                                </form>
                                <p class="mt-1 text-gray-400">Не более чем на 2 недели вперед, один раз.</p>
                            </details>
                        @endif
                    @endif

                    {{-- H2060: FAQ payment link + curator contact + installment CTA copy, behind payment_recovery_cta --}}
                    @if (config('features.payment_recovery_cta'))
                        <div class="mt-4 pt-4 border-t border-gray-100 text-sm text-gray-600 leading-relaxed" data-testid="payment-recovery-cta">
                            <p>
                                Если вопрос в сумме — можно оформить курс в рассрочку вместо разового платежа.
                                А если остались сомнения или вопросы по программе — куратор с радостью ответит лично.
                            </p>
                            <p class="mt-2">
                                <a href="{{ route('faq.payment') }}" class="text-brand underline hover:no-underline">Как оплатить / если платеж не прошел</a>
                                &middot;
                                <a href="https://t.me/rusamskrtam" class="text-brand underline hover:no-underline">Написать куратору</a>
                            </p>
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif

    {{-- «Продление» (MG 12-10-2026): курсы без долга, где следующий блок
         уже можно оплатить самому — тариф block_N, цена как в чекауте. --}}
    @if (($renewals ?? collect())->isNotEmpty())
        <div class="mb-3 text-[10px] font-bold uppercase tracking-widest text-gray-400">Продление</div>
        <div class="space-y-3 mb-8" data-testid="next-block-renewals">
            @foreach ($renewals as $renewal)
                <article class="rounded-2xl border border-emerald-100 bg-white p-5 shadow-sm flex flex-col sm:flex-row sm:items-center gap-3 justify-between">
                    <div class="min-w-0">
                        <h3 class="font-extrabold text-[#101010]">{{ $renewal->courseTitle }}</h3>
                        <p class="text-sm text-gray-600 mt-1">
                            Оплачено до: блок №{{ $renewal->paidBlock->number }}
                            @if ($renewal->paidBlock->ends_at)
                                (до {{ $renewal->paidBlock->ends_at->format('d.m.Y') }})
                            @endif
                            @if ($renewal->deadline)
                                · следующий платеж до {{ $renewal->deadline->format('d.m.Y') }}
                            @endif
                        </p>
                    </div>
                    <a href="{{ $renewal->pay['url'] }}"
                       data-track-event="access.renewal.start" data-track-kind="block" data-track-surface="access-page"
                       class="shrink-0 inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold">
                        Оплатить блок №{{ $renewal->pay['number'] }}@if($renewal->pay['amount'] > 0) — {{ number_format((float) $renewal->pay['amount'], 0, ',', ' ') }} ₽@endif
                    </a>
                </article>
            @endforeach
        </div>
    @endif

    <p class="text-xs text-gray-400">
        Промо и офферы на этой странице не показываются — сначала доступ, потом предложения (R2).
    </p>
</div>
@endsection
