@extends('layouts.shop')

@section('title', $page->title)
@section('meta_description', 'Выберите курс и проголосуйте за открытие новой группы. Посмотрите, какие группы уже занимаются.')

@section('content')
<div class="min-h-screen bg-[#0A0D14] text-white py-16 lg:py-24 relative overflow-hidden font-sans">

    {{-- Голос учтён: тост показываем после входа/регистрации гостя
         (CastPendingWaitlistVote) и на запасном пути без JS; при голосе
         без перезагрузки блок ждуна сам меняется на «Голос учтен».
         Тот же тост инклюдится в каталоге и на странице курса. --}}
    @include('shop.partials.waitlist-voted-toast')

    <div class="absolute top-0 left-1/4 w-96 h-96 bg-brand/10 rounded-full blur-[120px] pointer-events-none"></div>
    <div class="absolute bottom-1/4 right-0 w-[500px] h-[500px] bg-indigo-500/10 rounded-full blur-[150px] pointer-events-none"></div>

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-12 relative z-10">

        <header class="text-center mb-14">
            <p class="text-sm font-semibold tracking-wide text-[#38BDF8] mb-4">Набор в новые группы</p>
            <h1 class="text-4xl md:text-5xl font-extrabold text-white tracking-tight mb-6">
                Список ожидания
            </h1>
            <p class="text-lg md:text-xl text-slate-400 max-w-3xl mx-auto leading-relaxed">
                За какой курс голосовать? Голосуйте за будущие группы при
                «Обществе ревнителей санскрита»: наберется необходимый минимум
                голосов — откроется оплата; нужное число оплат к сроку — группа
                стартует.
            </p>

            {{-- H5475 (MG 24-09-2026): итоги шапки — «ждун» против «уже идут»,
                 точные ссылки на идущие курсы и разница двух режимов.
                 MG 24-09-2026 (numbered lists): обе колонки — нумерованные
                 <ol class="list-decimal"> — слева ждун, справа «уже идут». --}}
            @php
                $runningCount = $runningCourses->count();
                $summaryItems = $items->filter(fn ($item) => filled($item->course_title));
                $summaryTitleCounts = $summaryItems->countBy('course_title');
            @endphp
            <div class="mt-8 max-w-3xl mx-auto text-left rounded-2xl bg-[#111622] border border-[#1F2636] p-5 md:p-6">
                <p class="text-sm text-slate-400 leading-relaxed mb-4">
                    Два режима: <span class="font-bold text-slate-200">ждун</span> — будущая
                    группа, которой ещё нет, её старт зависит от голосов и оплат;
                    <span class="font-bold text-slate-200">уже идут</span> — настоящие группы,
                    занятия идут по расписанию прямо сейчас.
                </p>
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Под вопросом (ждун)</p>
                        <p class="text-sm text-slate-300 leading-relaxed">
                            {{ $zhdunCourseCount }} {{ \App\Support\Plural::ru($zhdunCourseCount, 'курс', 'курса', 'курсов') }} · {{ $zhdunTeacherCount }} {{ \App\Support\Plural::ru($zhdunTeacherCount, 'преподаватель', 'преподавателя', 'преподавателей') }} — будущие группы, которых ещё нет:
                        </p>
                        @if($summaryItems->isNotEmpty())
                            <ol class="text-sm mt-2 leading-relaxed list-decimal list-inside space-y-1">
                                @foreach($summaryItems as $item)
                                    @php
                                        // Если публичной страницы курса ещё нет, у строки уже есть своя карточка.
                                        $summaryUrl = $item->course?->is_visible
                                            ? route('shop.course.show', $item->course->slug)
                                            : '#wl-'.$item->slug;
                                    @endphp
                                    <li>
                                        <a href="{{ $summaryUrl }}" class="text-[#38BDF8] hover:text-[#7DD3FC] transition-colors">
                                            {{ $item->course_title }}@if($summaryTitleCounts->get($item->course_title) > 1 && filled($item->teacher_name)) — {{ $item->teacher_name }}@endif
                                        </a>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                        <p class="text-xs text-slate-500 mt-2 leading-relaxed">
                            Дата «не раньше» сдвинется, пока не соберётся кворум: нужное число голосов открывает оплату, нужное число оплат к сроку запускает группу.
                        </p>
                    </div>
                    <div>
                        <p class="text-[11px] font-black uppercase tracking-widest text-emerald-400 mb-2">Уже идут</p>
                        @if($runningCount === 0)
                            <p class="text-sm text-slate-300 leading-relaxed">
                                Сейчас по расписанию ничего не идёт — голосуйте за будущие группы ниже.
                            </p>
                        @else
                            <p class="text-sm text-slate-300 leading-relaxed">
                                {{ $runningCount }} {{ \App\Support\Plural::ru($runningCount, 'курс', 'курса', 'курсов') }} · {{ $runningTeacherCount }} {{ \App\Support\Plural::ru($runningTeacherCount, 'преподаватель', 'преподавателя', 'преподавателей') }} — реальные группы, занятия идут по расписанию:
                            </p>
                            <ol class="text-sm mt-2 leading-relaxed list-decimal list-inside space-y-1">
                                @foreach($runningCourses as $running)
                                    <li>
                                        <a href="{{ $running['url'] }}"
                                           class="text-[#38BDF8] hover:text-[#7DD3FC] transition-colors">{{ $running['title'] }}</a>
                                    </li>
                                @endforeach
                            </ol>
                            <p class="text-xs text-slate-500 mt-2 leading-relaxed">
                                Присоединиться можно и позже — записи помогают догнать.
                            </p>
                        @endif
                    </div>
                </div>
            </div>
        </header>

        @if($sections->isEmpty())
            <div class="text-center rounded-2xl bg-[#111622] border border-[#1F2636] p-10">
                <p class="text-slate-400 mb-4">Пока список пуст — заглядывайте позже.</p>
                <a href="{{ route('shop.index') }}"
                   class="inline-flex items-center gap-2 px-6 py-3 bg-brand hover:bg-brand/85 text-white text-sm font-bold rounded-xl transition-all">
                    Весь каталог курсов
                </a>
            </div>
        @else
            @foreach($sections as $section)
                <section class="mb-12" data-waitlist-season="{{ $section['label'] }}">
                    <h2 class="text-xl md:text-2xl font-extrabold text-white tracking-tight mb-6 flex items-center gap-3">
                        {{ $section['label'] }}
                        <span class="h-px flex-1 bg-[#1F2636]"></span>
                    </h2>

                    <div class="grid gap-4 md:grid-cols-2" data-analytics="waitlist-grid">
                        @foreach($section['items'] as $item)
                            @php
                                $already = in_array($item->getKey(), $votedItemIds, true);
                                $teacherUrl = $itemTeacherUrls[$item->getKey()] ?? null;
                                $myPref = $votedItemPrefs[$item->getKey()] ?? null; // H4206
                                // Если публичной страницы курса ещё нет, оставить
                                // название на карточке голосования, как в итогах шапки.
                                $titleUrl = $item->course?->is_visible
                                    ? route('shop.course.show', $item->course->slug)
                                    : null;
                                // Обложка — та же плашка, что на карточке каталога,
                                // баннером на всю ширину карточки: дизайнерский
                                // баннер 4:3 → фолбэк image_path
                                // (Course::catalogBadgeUrl()). Нет курса или обложки —
                                // баннера нет, строка узнаваема названием.
                                // Скрытый курс не отдаёт обложку: строка ждуна остаётся публичной, карточка курса — нет.
                                $itemCoverUrl = $item->course?->is_visible ? $item->course->catalogBadgeUrl() : null;
                                $fullCoursePriceLabel = $item->confirmedFullCoursePriceLabel();
                            @endphp
                            <div id="wl-{{ $item->slug }}" tabindex="-1" class="group flex flex-col rounded-2xl bg-[#111622] border border-[#1F2636] hover:border-brand/50 transition-all scroll-mt-24 overflow-hidden"
                                 data-waitlist-row="{{ $item->slug }}">
                                @if($itemCoverUrl)
                                    {{-- Обложка на всю ширину карточки — как на каталоге:
                                         плашка 4:3, затухание в фон карточки. Декоративная —
                                         название рядом текстом, alt пуст. --}}
                                    @if($titleUrl)
                                        <a href="{{ $titleUrl }}" tabindex="-1" aria-hidden="true"
                                           class="relative block w-full aspect-[4/3] bg-gradient-to-br from-slate-800 to-[#0A0D14] border-b border-[#1F2636] overflow-hidden">
                                            <x-responsive-image :src="$itemCoverUrl" alt=""
                                                 :width="533" :height="400"
                                                 loading="lazy" decoding="async"
                                                 data-waitlist-cover="{{ $item->slug }}"
                                                 sizes="(min-width: 1024px) 30vw, 92vw"
                                                 class="absolute inset-0 w-full h-full object-cover group-hover:scale-105 transition-transform duration-700 opacity-80" />
                                            <div class="absolute inset-0 bg-gradient-to-t from-[#111622] via-transparent to-transparent opacity-80"></div>
                                        </a>
                                    @else
                                        <div class="relative w-full aspect-[4/3] bg-gradient-to-br from-slate-800 to-[#0A0D14] border-b border-[#1F2636] overflow-hidden">
                                            <x-responsive-image :src="$itemCoverUrl" alt=""
                                                 :width="533" :height="400"
                                                 loading="lazy" decoding="async"
                                                 data-waitlist-cover="{{ $item->slug }}"
                                                 sizes="(min-width: 1024px) 30vw, 92vw"
                                                 class="absolute inset-0 w-full h-full object-cover opacity-80" />
                                            <div class="absolute inset-0 bg-gradient-to-t from-[#111622] via-transparent to-transparent opacity-80"></div>
                                        </div>
                                    @endif
                                @endif
                                <div class="p-5 flex flex-col flex-grow">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h3 class="text-base font-bold text-white leading-snug">
                                            @if($titleUrl)
                                                <a href="{{ $titleUrl }}"
                                                   class="hover:text-[#38BDF8] transition-colors">{{ $item->course_title }}</a>
                                            @else
                                                {{ $item->course_title }}
                                            @endif
                                        </h3>
                                        <p class="text-xs text-slate-500 mt-1">
                                            @if($teacherUrl)
                                                <a href="{{ $teacherUrl }}"
                                                   class="hover:text-slate-300 transition-colors">{{ $item->teacher_name }}</a>
                                            @else
                                                {{ $item->teacher_name }}
                                            @endif
                                            @if($item->slot) · {{ $item->slot }} @endif
                                            @if($item->earliest_start_at)
                                                · не раньше {{ $item->earliest_start_at->format('d.m.Y') }}
                                            @endif
                                        </p>
                                    </div>
                                    @if($item->block_price_rub && ! $fullCoursePriceLabel)
                                        <span class="text-xs font-bold text-slate-200 whitespace-nowrap bg-[#1F2636] rounded-lg px-2 py-1">
                                            {{ number_format($item->block_price_rub, 0, ',', ' ') }} ₽
                                        </span>
                                    @endif
                                </div>

                                @if($fullCoursePriceLabel)
                                    <p class="text-sm font-bold text-slate-200 mt-3" data-testid="waitlist-full-course-price">
                                        {{ $fullCoursePriceLabel }}
                                    </p>
                                @endif

                                {{-- Прогресс голосов + сердечко + голос/отзыв:
                                     блок целиком перерисовывается с сервера
                                     (regions.showcase) — страница не
                                     перезагружается (MG 14-12-2026). --}}
                                @include('shop.partials.waitlist-region-showcase', [
                                    'item' => $item,
                                    'voted' => $already,
                                    'myPref' => $myPref,
                                    'favorited' => in_array(($item->course_id && $item->course?->is_visible) ? 'c:'.$item->course_id : 'w:'.$item->slug, $favoriteKeys, true),
                                ])
                                </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach
        @endif

        <section class="mt-12 mb-8 text-center">
            <p class="text-slate-400 mb-4">Ищете курс, который уже идет?</p>
            <a href="{{ route('shop.index') }}"
               class="inline-flex items-center gap-2 px-6 py-3 bg-[#141A28] border border-[#1F2636] hover:border-brand/60 hover:bg-brand/5 text-white text-sm font-bold rounded-xl transition-all">
                Весь каталог курсов
            </a>
        </section>

    </div>
</div>

@include('shop.partials.favorites-script')
@endsection
