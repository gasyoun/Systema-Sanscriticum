{{--
    Финальный CTA (H1085/R7, H1068 audit §3.6): раньше жестко писал «начать
    изучать санскрит», что неверно для курсов по философии/хинди/календарю.
    Если тема не указана, используем нейтральный заголовок.
    Если доступен только лист ожидания, ведём к нему. Если действий нет, ведём в каталог.
--}}
@php
    $ctaSubject = trim((string) $course->cta_subject);
    $ctaHeading = match (true) {
        $waitlistOnly => 'Хотите присоединиться?',
        $noTariffActions => 'Хотите выбрать другой курс?',
        $ctaSubject !== '' => 'Готовы начать изучать '.$ctaSubject.'?',
        default => 'Готовы начать?',
    };
    $ctaLabel = match (true) {
        $waitlistOnly => 'Перейти к листу ожидания',
        $noTariffActions => $catalogFallbackLabel,
        default => 'Выбрать тариф',
    };
@endphp
<section class="mb-16 lg:mb-20" data-analytics="final-cta">
    <div class="relative overflow-hidden rounded-3xl border border-brand/30 bg-gradient-to-br from-[#1A2235] to-[#111622] p-8 lg:p-14 text-center">
        <div class="absolute top-[-30%] left-1/2 -translate-x-1/2 w-[500px] h-[500px] bg-brand/10 rounded-full blur-[120px] pointer-events-none"></div>
        <div class="relative z-10">
            <h2 class="text-3xl lg:text-4xl font-extrabold text-white mb-4">{{ $ctaHeading }}</h2>
            <p class="text-slate-400 max-w-2xl mx-auto mb-8 leading-relaxed">
                @if($waitlistOnly)
                    Оставьте заявку на курс «{{ $displayCourseTitle ?? $course->title }}». Сейчас оплата не требуется.
                @elseif($noTariffActions)
                    Посмотрите, какие курсы и записи доступны в каталоге.
                @else
                    Присоединяйтесь к курсу «{{ $displayCourseTitle ?? $course->title }}».
                @endif
            </p>
            <a href="{{ $noTariffActions ? $catalogFallbackUrl : '#tariffs' }}"
               class="inline-flex justify-center items-center px-10 py-4 text-base font-bold rounded-xl text-black bg-brand hover:bg-brand-hover transition-all hover:-translate-y-1 shadow-[0_0_30px_rgba(232,92,36,0.35)]">
                {{ $ctaLabel }}
            </a>
        </div>
    </div>
</section>
