{{-- H2333: self-service “where is lesson 1?” when this shell starts mid-programme --}}
@if (! empty($continuationBanner))
    @php
        $banner = $continuationBanner;
        $from = (int) ($banner['continues_from'] ?? 2);
        $enrolled = (bool) ($banner['student_enrolled'] ?? false);
        // H2442: the banner follows one predecessor link, not the whole chain.
        $previousPart = ! empty($banner['predecessor']->predecessor_course_id);
    @endphp
    <aside class="mb-6 rounded-2xl border border-sky-200 bg-sky-50/80 p-5 shadow-sm"
           data-testid="course-continuation-banner"
           aria-label="{{ $previousPart ? 'Где предыдущая часть программы' : 'Где начало программы' }}">
        <p class="text-[10px] font-bold uppercase tracking-widest text-sky-700/80 mb-2">
            Продолжение программы
        </p>
        <p class="text-sm text-sky-950 leading-relaxed">
            В этом курсе в кабинете записи
            <strong>с {{ $from }}-го занятия</strong>.
            @if ($previousPart)
                Предыдущая часть — в курсе
            @else
                Начало (с 1-го) — в курсе
            @endif
            <strong>«{{ $banner['predecessor_title'] }}»</strong>.
        </p>
        <div class="mt-4 flex flex-wrap gap-2">
            @if ($enrolled && ! empty($banner['first_lesson_url']))
                <a href="{{ $banner['first_lesson_url'] }}"
                   class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#A94D1F] text-white text-sm font-bold hover:bg-[#8B3E19] transition-colors"
                   data-testid="continuation-first-lesson">
                    @if ($previousPart)
                        Открыть первое опубликованное занятие
                    @else
                        Открыть 1-е занятие
                    @endif
                </a>
            @endif
            <a href="{{ $banner['course_url'] }}"
               class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-sky-300 bg-white text-sky-900 text-sm font-bold hover:border-brand hover:text-[#A94D1F] transition-colors"
               data-testid="continuation-predecessor-course">
                @if ($previousPart)
                    {{ $enrolled ? 'К предыдущему курсу' : 'Страница предыдущего курса' }}
                @elseif ($enrolled)
                    К курсу с началом
                @else
                    Страница курса с началом
                @endif
            </a>
        </div>
        @unless ($enrolled)
            <p class="mt-3 text-xs text-sky-800/80">
                @if ($previousPart)
                    Если курса нет в «Мои курсы» — напишите куратору, откроем доступ к записям предыдущей части.
                @else
                    Если курса нет в «Мои курсы» — напишите куратору, откроем доступ к архиву начала.
                @endif
            </p>
        @endunless
    </aside>
@endif
