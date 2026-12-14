{{--
    H8790 — витрина трёх планов кабинета (Чандала / Шикша / Арий), золотой
    дизайн в стиле страницы входа (тема перенесена с клубного лендинга).

    Источник правды по составу и ценам — handoff H8790 и
    `membership.offer_2026_12`. Страница рендерится ТОЛЬКО при включённом
    `features.membership_three_tier_offer` (default OFF); при выключенном
    флаге MembershipController отдаёт прежнюю 4-карточную `shop.club`.

    Цены на карточке — утверждённая сетка за 1/3/12 мес из ThreeTierOffer
    ($cards); CTA ведёт на чекаут только для активной строки тарифа, иначе
    плашка «Появится к запуску». Тиры из offer_2026_12.coming_soon_tiers
    («Арий») рисуются неактивной карточкой с плашкой «Скоро» и без чекаута.
    Переключатель срока — ванильный JS, без
    Alpine: страница работает и при отключённом JS (видна месячная цена).
--}}
@extends('layouts.shop')

@section('title', 'Тарифы личного кабинета')

@php
    $metaDescription = 'Три плана личного кабинета Общества ревнителей санскрита: Чандала — бесплатно, Шикша — тренажёры, конкорданс грамматик и методички, Арий — записи, библиотека курсов и «Пахтание океана».';
@endphp
@section('meta_description', $metaDescription)

@section('content')
<style>
    :root{
        --kl-stage:#0d0c11;
        --kl-ink:#f3eee6;
        --kl-ink-60:rgba(243,238,230,.62);
        --kl-ink-45:rgba(243,238,230,.45);
        --kl-ink-30:rgba(243,238,230,.30);
        --kl-gold:#e9c47d;
        --kl-gold-line:rgba(233,196,125,.22);
        --kl-card:rgba(255,255,255,.035);
        --kl-card-hi:rgba(255,255,255,.06);
    }
    .kl-stage{
        position:relative;
        background:linear-gradient(180deg,#0A0D14 0%,var(--kl-stage) 220px,var(--kl-stage) 100%);
        color:var(--kl-ink);
        padding-bottom:96px;
        overflow:hidden;
    }
    .kl-stage::before{
        content:"";position:absolute;inset:0;pointer-events:none;opacity:.055;mix-blend-mode:overlay;
        background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='220' height='220'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.85' numOctaves='3' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
    }
    .kl-wrap{position:relative;z-index:1;max-width:1200px;margin:0 auto;padding:52px 22px 0}

    .kl-hero{text-align:center;max-width:820px;margin:0 auto 66px}
    .kl-eyebrow{display:inline-block;color:rgba(233,196,125,.72);font-size:10px;font-weight:800;letter-spacing:.26em;text-transform:uppercase;margin-bottom:18px}
    .kl-h1{margin:0 0 20px;font-size:clamp(30px,5vw,52px);line-height:1.08;font-weight:900;letter-spacing:-.02em;color:#fff}
    .kl-lead{margin:0 auto 12px;font-size:17px;color:var(--kl-ink-60);max-width:660px}
    .kl-lead-2{margin:0 auto;font-size:15px;color:var(--kl-ink-45);max-width:640px}

    .kl-grid{display:flex;flex-wrap:wrap;justify-content:center;gap:20px;margin-bottom:78px}
    .kl-grid>.kl-card{flex:1 1 280px;max-width:420px;min-width:0}

    @property --kl-hot { syntax: '<number>'; inherits: true; initial-value: 0; }
    .kl-card{
        position:relative;display:flex;flex-direction:column;padding:30px 26px 26px;
        border-radius:18px;border:1px solid transparent;
        background-color:var(--kl-card);
        background-image:radial-gradient(260px circle at var(--kl-mx, 50%) var(--kl-my, 0%),
            rgba(240,206,140, calc(.12 * var(--kl-hot, 0))), transparent 65%);
        box-shadow:0 0 14px rgba(240,206,140,.10),
                   0 0 34px rgba(233,196,125,.05),
                   inset 0 0 16px rgba(240,206,140,.03),
                   inset 0 1px 0 rgba(255,255,255,.05);
        transform:perspective(700px) rotateX(var(--kl-rx, 0deg)) rotateY(var(--kl-ry, 0deg)) translateY(calc(var(--kl-hot, 0) * -4px));
        transform-style:preserve-3d;will-change:transform;
        transition:transform .5s cubic-bezier(.2,.8,.2,1), box-shadow .4s ease,
                   background-color .4s ease, --kl-hot .45s ease;
        -webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);
    }
    .kl-card::after{
        content:"";position:absolute;inset:0;border-radius:inherit;padding:1px;pointer-events:none;
        background:
            radial-gradient(180px circle at var(--kl-mx, 50%) var(--kl-my, 0%),
                rgba(255,234,190, calc(.95 * var(--kl-hot, 0))), transparent 70%),
            linear-gradient(135deg, rgba(244,214,156,.55), rgba(233,196,125,.16) 50%, rgba(244,214,156,.55));
        -webkit-mask:linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
        -webkit-mask-composite:xor;mask-composite:exclude;
    }
    .kl-card.kl-tracking{transition:transform .15s ease-out, box-shadow .4s ease, background-color .4s ease, --kl-hot .45s ease}
    .kl-card:hover,.kl-card:focus-within{
        --kl-hot:1;
        background-color:var(--kl-card-hi);
        box-shadow:0 0 24px rgba(240,206,140,.28),
                   0 0 62px rgba(233,196,125,.14),
                   inset 0 0 22px rgba(240,206,140,.07),
                   inset 0 1px 0 rgba(255,255,255,.08);
    }
    .kl-card--feat{
        background-color:var(--kl-card-hi);
        box-shadow:0 0 26px rgba(240,206,140,.16),
                   0 0 62px rgba(233,196,125,.08),
                   inset 0 0 18px rgba(240,206,140,.05),
                   inset 0 1px 0 rgba(255,255,255,.07);
    }
    .kl-card--feat::after{
        background:
            radial-gradient(200px circle at var(--kl-mx, 50%) var(--kl-my, 0%),
                rgba(255,240,205, calc(.95 * var(--kl-hot, 0))), transparent 70%),
            linear-gradient(135deg, rgba(244,214,156,.85), rgba(233,196,125,.38) 50%, rgba(244,214,156,.85));
    }
    .kl-card--feat::before{content:'';position:absolute;left:18px;right:18px;top:0;height:1px;background:linear-gradient(90deg,transparent,rgba(233,196,125,.85),transparent);pointer-events:none}
    .kl-tier{margin:0 0 8px;color:rgba(233,196,125,.65);font-size:10px;font-weight:800;letter-spacing:.22em;text-transform:uppercase}
    .kl-name{margin:0 0 2px;font-size:20px;font-weight:800;color:#fff;letter-spacing:-.01em}
    .kl-price{display:flex;align-items:baseline;gap:6px;margin:10px 0 4px}
    .kl-price b{font-size:34px;font-weight:900;line-height:1;font-variant-numeric:tabular-nums;color:#fff}
    .kl-card--feat .kl-price b{color:#f6dca6}
    .kl-price span{font-size:12px;font-weight:800;color:var(--kl-ink-45)}
    .kl-note{margin:0 0 14px;font-size:13px;color:var(--kl-ink-45)}

    .kl-term-switch{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 16px}
    .kl-term{
        flex:1 1 0;min-width:0;padding:7px 4px;border-radius:9px;border:1px solid rgba(233,196,125,.28);
        background:rgba(0,0,0,.18);color:var(--kl-ink-45);font-size:10.5px;font-weight:800;
        letter-spacing:.04em;cursor:pointer;font-family:inherit;line-height:1.2;
        transition:background .2s,border-color .2s,color .2s;
    }
    .kl-term:hover{color:var(--kl-ink)}
    .kl-term.is-on{background:rgba(233,196,125,.16);border-color:rgba(233,196,125,.7);color:#f6dca6}

    .kl-list{list-style:none;margin:0 0 18px;padding:0;display:flex;flex-direction:column;gap:9px}
    .kl-list li{display:flex;gap:9px;font-size:13.5px;line-height:1.45;color:rgba(243,238,230,.78)}
    .kl-list--out li{color:var(--kl-ink-30)}
    .kl-mark{flex:0 0 15px;text-align:center;font-size:12.5px;line-height:1.5;color:var(--kl-gold)}
    .kl-list--out .kl-mark{color:rgba(243,238,230,.28)}
    .kl-sublabel{margin:0 0 8px;font-size:10px;font-weight:800;letter-spacing:.2em;text-transform:uppercase;color:var(--kl-ink-30)}
    .kl-cta{margin-top:auto}
    .kl-btn{
        display:flex;align-items:center;justify-content:center;gap:8px;width:100%;
        padding:13px 16px;border-radius:12px;font-size:12px;font-weight:800;letter-spacing:.09em;
        text-transform:uppercase;text-decoration:none;cursor:pointer;border:1px solid transparent;
        transition:transform .25s ease,box-shadow .3s ease,filter .3s ease,border-color .3s ease,background .3s ease;
    }
    .kl-btn--primary{
        color:#fff;background:linear-gradient(135deg,#f0803f 0%,#e85c24 50%,#c9461a 100%);
        box-shadow:0 12px 30px -10px rgba(232,92,36,.7),inset 0 1px 0 rgba(255,255,255,.25);
    }
    .kl-btn--primary:hover{transform:translateY(-1px);filter:brightness(1.07);box-shadow:0 16px 40px -10px rgba(232,92,36,.85),inset 0 1px 0 rgba(255,255,255,.3)}
    .kl-btn--ghost{color:#f6dca6;border-color:rgba(233,196,125,.45);background:rgba(233,196,125,.04)}
    .kl-btn--ghost:hover{background:rgba(233,196,125,.1);border-color:rgba(233,196,125,.7)}
    .kl-btn--off{color:var(--kl-ink-30);border-color:rgba(255,255,255,.09);background:rgba(0,0,0,.18);cursor:default}
    .kl-chip{
        display:inline-flex;align-items:center;justify-content:center;padding:6px 11px;border-radius:4px;
        font-size:9.5px;font-weight:800;letter-spacing:.16em;text-transform:uppercase;
        border:1px solid rgba(233,196,125,.3);background:rgba(233,196,125,.08);color:var(--kl-gold);
    }
    .kl-chip--feat{
        position:absolute;top:-12px;left:50%;transform:translateX(-50%);white-space:nowrap;z-index:3;
        padding:6px 12px;border-radius:4px;border:1px solid #6f510d;
        background-color:#cfa63c;
        background-image:
            linear-gradient(115deg,
                rgba(255,255,255,0) 28%, rgba(255,255,255,.34) 40%, rgba(255,255,255,.06) 52%,
                rgba(0,0,0,.10) 68%, rgba(255,255,255,.16) 88%),
            linear-gradient(180deg,#f0d78e 0%,#e0c05f 30%,#cfa63c 58%,#b68d24 86%,#d3b257 100%);
        color:#241905;font-weight:900;letter-spacing:.14em;
        box-shadow:inset 0 1px 0 rgba(255,255,255,.42), 0 2px 5px rgba(0,0,0,.45), 0 0 12px rgba(233,196,125,.26);
    }

    /* ── карточка «Скоро»: неактивна, без покупки ── */
    .kl-chip--soon{
        position:absolute;top:-12px;right:18px;white-space:nowrap;z-index:3;
        padding:6px 12px;border-radius:4px;border:1px solid rgba(255,255,255,.18);
        background:rgba(243,238,230,.10);color:rgba(243,238,230,.75);
    }
    .kl-card--soon{
        border:1px dashed rgba(255,255,255,.12);
        background-color:var(--kl-card);
        box-shadow:none;
    }
    .kl-card--soon::after{
        background:linear-gradient(135deg, rgba(255,255,255,.14), rgba(255,255,255,.04) 50%, rgba(255,255,255,.14));
    }
    .kl-card--soon:hover,.kl-card--soon:focus-within{
        --kl-hot:0;
        background-color:var(--kl-card);
        box-shadow:none;
    }
    .kl-card--soon .kl-name,
    .kl-card--soon .kl-price b,
    .kl-card--soon .kl-tier,
    .kl-card--soon .kl-note,
    .kl-card--soon .kl-list li,
    .kl-card--soon .kl-sublabel{color:rgba(243,238,230,.38)}
    .kl-card--soon .kl-mark{color:rgba(243,238,230,.28)}
    .kl-card--soon .kl-term{cursor:default;opacity:.5}
    .kl-card--soon .kl-term:hover{color:var(--kl-ink-45)}

    /* ── таблица ── */
    .kl-section-head{text-align:center;margin-bottom:26px}
    .kl-h2{margin:0 0 8px;font-size:clamp(23px,3vw,32px);font-weight:900;letter-spacing:-.02em;color:#fff}
    .kl-sub{margin:0;font-size:14px;color:var(--kl-ink-45)}
    .kl-table-wrap{overflow-x:auto;margin-bottom:74px}
    table.kl-table{width:100%;min-width:620px;border-collapse:collapse;font-size:13.5px}
    .kl-table th{padding:12px 8px;text-align:center;font-size:9.5px;font-weight:800;letter-spacing:.18em;text-transform:uppercase;color:var(--kl-ink-30);border-bottom:1px solid rgba(233,196,125,.18)}
    .kl-table th:first-child{text-align:left;padding-left:2px}
    .kl-table th.is-feat{color:var(--kl-gold)}
    .kl-table td{padding:13px 8px;text-align:center;border-bottom:1px solid rgba(255,255,255,.06);color:rgba(243,238,230,.8)}
    .kl-table td:first-child{text-align:left;padding-left:2px;color:rgba(243,238,230,.92)}
    .kl-table tr:last-child td{border-bottom:0}
    .kl-table .yes{color:var(--kl-gold);font-size:12px}
    .kl-table .no{color:rgba(243,238,230,.2);font-size:12px}
    .kl-table .num{color:#fff;font-weight:800;font-variant-numeric:tabular-nums}
    .kl-table .dash{color:var(--kl-ink-30)}
    .kl-table .is-feat{background:linear-gradient(180deg,rgba(233,196,125,.055),rgba(233,196,125,.02))}

    .kl-notes{display:flex;flex-direction:column;gap:14px;max-width:760px;margin:0 auto}
    .kl-note-card{padding:20px 22px;border-radius:16px;background:var(--kl-card);border:1px solid var(--kl-gold-line);border-left:2px solid rgba(233,196,125,.55)}
    .kl-note-card p{margin:0;font-size:13.5px;color:var(--kl-ink-60)}

    @media (prefers-reduced-motion:reduce){
        .kl-btn{transition:none}
        .kl-card{transition:none}
    }
</style>

<div class="kl-stage">
    <div class="kl-wrap">

        <header class="kl-hero">
            <span class="kl-eyebrow">Членство школы</span>
            <h1 class="kl-h1">Тарифы личного кабинета</h1>
            <p class="kl-lead">
                Подписка на кабинет с 1 декабря: тренажёры и игры, напоминания о платежах,
                поиск по оцифрованным грамматикам школы. Живые курсы с преподавателем идут
                отдельно — подписка их не заменяет и не повышает цены онлайн-курсов.
            </p>
        </header>

        <section class="kl-grid" aria-label="Тарифы подписки">

            {{-- Чандала — бесплатно --}}
            <article class="kl-card">
                <p class="kl-tier">Free</p>
                <h2 class="kl-name">Чандала</h2>
                <div class="kl-price"><b>0</b><span>₽/мес</span></div>
                <p class="kl-note">Навсегда и без карты.</p>
                <ul class="kl-list">
                    <li><span class="kl-mark">✓</span><span>{{ $freeLessonsCount }} открытых вводных урока без ограничений</span></li>
                    <li><span class="kl-mark">✓</span><span>Один доступный урок в месяц из ранее купленного курса</span></li>
                    <li><span class="kl-mark">✓</span><span>Открытые уроки других курсов — 1 место в месяц</span></li>
                    @if(config('features.lesson_ai'))
                        <li><span class="kl-mark">✓</span><span>3 пробных запроса к ИИ Сократу</span></li>
                    @endif
                </ul>
                <p class="kl-sublabel">Не входит</p>
                <ul class="kl-list kl-list--out">
                    <li><span class="kl-mark">×</span><span>Непокупные платные курсы, проверка ДЗ и сертификат</span></li>
                </ul>
                <div class="kl-cta">
                    @auth
                        <a class="kl-btn kl-btn--ghost" href="{{ route('student.dashboard') }}">Открыть кабинет</a>
                    @else
                        <a class="kl-btn kl-btn--ghost" href="{{ route('login') }}">Завести бесплатный кабинет</a>
                    @endauth
                </div>
            </article>

            @foreach($cards as $card)
                @php
                    $highlight = $card['tier'] === 'club';
                    $comingSoon = (bool) ($card['coming_soon'] ?? false);
                    $options = collect($card['terms'])->map(fn (array $term) => [
                        'months' => $term['months'],
                        'label' => match ($term['months']) { 3 => '3 мес', 12 => '12 мес', default => '1 мес' },
                        'price' => number_format($term['price'], 0, '.', ' '),
                        'suffix' => match ($term['months']) { 3 => '₽/квартал', 12 => '₽/год', default => '₽/мес' },
                        'url' => ! $comingSoon && ($salesEnabled ?? true) && $term['tariff']
                            ? route('checkout.show', $term['tariff'])
                            : null,
                    ])->values();
                    $first = $options->first();
                @endphp
                <article class="kl-card {{ $highlight ? 'kl-card--feat' : '' }} {{ $comingSoon ? 'kl-card--soon' : '' }}">
                    @if($highlight)
                        <span class="kl-chip kl-chip--feat">Выбор большинства</span>
                    @endif
                    @if($comingSoon)
                        <span class="kl-chip kl-chip--soon">Скоро</span>
                    @endif
                    <p class="kl-tier">{{ $card['tier'] === 'club' ? 'Club' : 'Top' }}</p>
                    <h2 class="kl-name">{{ $card['label'] }}</h2>
                    <div class="kl-price">
                        <b>{{ $first['price'] ?? '—' }}</b>
                        <span>{{ $first['suffix'] ?? '' }}</span>
                    </div>
                    <p class="kl-note">{{ $card['tier'] === 'club' ? 'Инструменты и тексты школы.' : 'Всё из «Шикши» плюс архив.' }}</p>

                    <div class="kl-term-switch">
                        @foreach($options as $idx => $opt)
                            <button type="button"
                                    class="kl-term {{ ! $comingSoon && $idx === 0 ? 'is-on' : '' }}"
                                    data-idx="{{ $idx }}"
                                    data-price="{{ $opt['price'] }}"
                                    data-suffix="{{ $opt['suffix'] }}"
                                    data-url="{{ $opt['url'] ?? '' }}"
                                    @if($comingSoon) disabled aria-disabled="true" @endif>{{ $opt['label'] }}</button>
                        @endforeach
                    </div>

                    <ul class="kl-list">
                        @if($card['tier'] === 'club')
                            <li><span class="kl-mark">✓</span><span>Все тренажёры и интерактивные упражнения</span></li>
                            <li><span class="kl-mark">✓</span><span>Поиск по «Конкордансу грамматик» и методички</span></li>
                            <li><span class="kl-mark">✓</span><span>Напоминания, когда и сколько платить</span></li>
                            <li><span class="kl-mark">✓</span><span>Открытые уроки других курсов — 3 места в месяц</span></li>
                            @if(config('features.lesson_ai'))
                                <li><span class="kl-mark">✓</span><span>Ответы ИИ Сократа по пройденным курсам</span></li>
                            @endif
                        @else
                            <li><span class="kl-mark">✓</span><span>Всё, что входит в «Шикшу»</span></li>
                            <li><span class="kl-mark">✓</span><span>Архив записей и библиотека курсов</span></li>
                            <li><span class="kl-mark">✓</span><span>Веб-поиск «Пахтание океана» по параллельным корпусам</span></li>
                            <li><span class="kl-mark">✓</span><span>Открытые уроки других курсов — 6 мест в месяц</span></li>
                            @if(config('features.lesson_ai'))
                                <li><span class="kl-mark">✓</span><span>Запросы к ИИ Сократу по стенограммам и видео</span></li>
                            @endif
                        @endif
                    </ul>
                    <ul class="kl-list kl-list--out">
                        <li><span class="kl-mark">×</span><span>Без живых занятий, доп. времени куратора и проверки ДЗ</span></li>
                    </ul>

                    <div class="kl-cta">
                        @if($comingSoon)
                            <span class="kl-btn kl-btn--off">Скоро</span>
                        @elseif($first['url'] ?? null)
                            <a class="kl-btn kl-btn--primary kl-buy" href="{{ $first['url'] }}">Оплатить</a>
                            <span class="kl-btn kl-btn--off kl-soon" hidden>Появится к запуску</span>
                        @else
                            <a class="kl-btn kl-btn--primary kl-buy" href="#" hidden>Оплатить</a>
                            <span class="kl-btn kl-btn--off kl-soon">Появится к запуску</span>
                        @endif
                    </div>
                </article>
            @endforeach
        </section>

        <section aria-labelledby="kl-what">
            <div class="kl-section-head">
                <h2 class="kl-h2" id="kl-what">Что входит</h2>
                @if(config('features.lesson_ai'))
                    <p class="kl-sub">Пробные запросы к ИИ Сократу — у всех и только один раз; дальше объём доступа зависит от тарифа.</p>
                @endif
            </div>

            @php
                $rows = [
                    ['Игры и открытые вводные уроки', 'check', 'check', 'check'],
                    ['Открытые уроки других курсов — мест в месяц', '1', '3', '6'],
                    ['Пробные запросы к ИИ Сократу — один раз', '3', '3', '3'],
                    ['Напоминания, когда платить', 'cross', 'check', 'check'],
                    ['Библиотека и стандартные упражнения', 'cross', 'check', 'check'],
                    ['Конкорданс грамматик и методички', 'cross', 'check', 'check'],
                    ['Ответы ИИ Сократа по пройденным курсам', 'cross', 'check', 'check'],
                    ['Запросы к ИИ Сократу по стенограммам и видео', 'dash', 'dash', 'check'],
                    ['Архив записей и библиотека курсов', 'dash', 'dash', 'check'],
                    ['«Пахтание океана» — поиск по параллельным корпусам', 'dash', 'dash', 'check'],
                    ['Проверка домашних заданий', 'dash', 'dash', 'dash'],
                ];

                // H8803: строки про ИИ Сократа — только при включённом флаге.
                if (! config('features.lesson_ai')) {
                    $aiRows = [
                        'Пробные запросы к ИИ Сократу — один раз',
                        'Ответы ИИ Сократа по пройденным курсам',
                        'Запросы к ИИ Сократу по стенограммам и видео',
                    ];
                    $rows = array_values(array_filter(
                        $rows,
                        static fn (array $row): bool => ! in_array($row[0], $aiRows, true),
                    ));
                }

                $labels = ['Чандала', 'Шикша', 'Арий'];
            @endphp

            <div class="kl-table-wrap">
                <table class="kl-table">
                    <thead>
                        <tr>
                            <th><span class="sr-only">Возможность</span></th>
                            <th>Чандала</th>
                            <th class="is-feat">Шикша</th>
                            <th>Арий</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rows as $row)
                            <tr>
                                <td>{{ $row[0] }}</td>
                                @for($i = 1; $i <= 3; $i++)
                                    @php $cell = $row[$i]; @endphp
                                    <td @class(['is-feat' => $i === 2]) data-label="{{ $labels[$i - 1] }}">
                                        @if($cell === 'check')
                                            <span class="yes">✓</span>
                                        @elseif($cell === 'cross')
                                            <span class="no">×</span>
                                        @elseif($cell === 'dash')
                                            <span class="dash">—</span>
                                        @else
                                            <span class="num">{{ $cell }}</span>
                                        @endif
                                    </td>
                                @endfor
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <div class="kl-notes">
            <div class="kl-note-card">
                <p>
                    Подписка оплачивается отдельно от курсов и не отменяет покупки: оплаченные
                    курсы остаются с вами, а отмена в кабинете завершает подписку и её права
                    в конце оплаченного срока.
                </p>
            </div>
            <div class="kl-note-card">
                <p>
                    Подписка поддерживает исследования санскрита в школе и помогает держать
                    цены онлайн-курсов ниже. Проверка домашних заданий, живые созвоны и время
                    куратора в подписку не входят.
                </p>
            </div>
        </div>

    </div>
</div>

<script>
    // Переключатель срока: 1 / 3 / 12 мес — цена и ссылка чекаута на карточке.
    (function () {
        var switches = document.querySelectorAll('.kl-term-switch');
        for (var s = 0; s < switches.length; s++) {
            (function (sw) {
                var card = sw.closest('.kl-card');
                if (!card) return;
                var priceEl = card.querySelector('.kl-price b');
                var suffixEl = card.querySelector('.kl-price span');
                var buy = card.querySelector('.kl-buy');
                var soon = card.querySelector('.kl-soon');
                var buttons = sw.querySelectorAll('.kl-term');

                function select(btn) {
                    for (var b = 0; b < buttons.length; b++) buttons[b].classList.remove('is-on');
                    btn.classList.add('is-on');
                    if (priceEl && btn.dataset.price) priceEl.textContent = btn.dataset.price;
                    if (suffixEl && btn.dataset.suffix) suffixEl.textContent = btn.dataset.suffix;
                    var url = btn.dataset.url;
                    if (url) {
                        if (buy) { buy.href = url; buy.hidden = false; }
                        if (soon) soon.hidden = true;
                    } else {
                        if (buy) buy.hidden = true;
                        if (soon) soon.hidden = false;
                    }
                }

                for (var b = 0; b < buttons.length; b++) {
                    buttons[b].addEventListener('click', function () { select(this); });
                }
            })(switches[s]);
        }
    })();

    // Небольшой наклон карточек за курсором (как на странице входа).
    (function () {
        var fine = window.matchMedia('(hover: hover) and (pointer: fine)').matches;
        var still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!fine || still) return;

        var MAX_X = 8, MAX_Y = 10, PAD = 14;
        var cards = Array.prototype.slice.call(document.querySelectorAll('.kl-card:not(.kl-card--soon)'));
        if (!cards.length) return;
        var active = null, raf = 0;

        function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }

        function apply(card, mx, my) {
            var r = card.getBoundingClientRect();
            if (!r.width || !r.height) return;
            var cx = clamp(mx / r.width, 0, 1);
            var cy = clamp(my / r.height, 0, 1);
            card.style.setProperty('--kl-mx', (cx * 100).toFixed(1) + '%');
            card.style.setProperty('--kl-my', (cy * 100).toFixed(1) + '%');
            card.style.setProperty('--kl-rx', ((0.5 - cy) * MAX_X).toFixed(2) + 'deg');
            card.style.setProperty('--kl-ry', ((cx - 0.5) * MAX_Y).toFixed(2) + 'deg');
            card.classList.add('kl-tracking');
        }

        function reset(card) {
            card.classList.remove('kl-tracking');
            card.style.setProperty('--kl-rx', '0deg');
            card.style.setProperty('--kl-ry', '0deg');
        }

        document.addEventListener('mousemove', function (e) {
            if (raf) return;
            raf = requestAnimationFrame(function () {
                raf = 0;
                var hitCard = null;
                var mx = 0, my = 0;
                for (var i = 0; i < cards.length; i++) {
                    var r = cards[i].getBoundingClientRect();
                    if (e.clientX >= r.left - PAD && e.clientX <= r.right + PAD &&
                        e.clientY >= r.top - PAD && e.clientY <= r.bottom + PAD) {
                        hitCard = cards[i];
                        mx = e.clientX - r.left;
                        my = e.clientY - r.top;
                        break;
                    }
                }
                if (hitCard !== active) {
                    if (active) reset(active);
                    active = hitCard;
                }
                if (active) apply(active, mx, my);
            });
        });
    })();
</script>
@endsection
