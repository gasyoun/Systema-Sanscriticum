{{-- Действия ждун-строки: голос, отзыв голоса, ссылка при открытой оплате.
     Одна форма на состояние (как раньше) — без дублей «голос / голос учтён»
     в DOM: после успешного голоса весь блок подменяется свежим фрагментом с
     сервера (shop.partials.waitlist-vote-script + PublicWaitlistController),
     поэтому SSR-разметка остаётся единственным источником правды, а страница
     не перезагружается.
     item      — CourseWaitlistItem (votes_count — счётчик студенческих голосов)
     voted     — зритель уже голосовал
     myPref    — его пожелание времени (morning|day|evening|any), если голосовал
     variant   — card (карточка каталога), hero (первый экран курса),
                 inline (строка /online/zhdun)
     application — заявка ближайшего потока (H6559): «Подать заявку», слот не
                 спрашиваем.
     voteLabel  — необязательная подпись кнопки голоса; заявки, отзыв и
                 открытая оплата не меняются. --}}
@props(['item', 'voted' => false, 'myPref' => null, 'variant' => 'card', 'application' => false, 'voteLabel' => null])

@php
    $hero = $variant === 'hero';
    $inline = $variant === 'inline';
    $isDigitalLiteracyHero = $hero
        && $item->slug === 'tsifrovaya-gramotnost'
        && $item->course?->slug === 'cifrovaia-gramotnost';
    $heroPriceLabel = $isDigitalLiteracyHero && ! $application ? $item->confirmedFullCoursePriceLabel() : null;
    if ($heroPriceLabel !== null) {
        $voteLabel = auth()->check() ? 'Хочу в группу, без оплаты' : 'Войти, чтобы проголосовать';
    }
    $size = $hero
        ? 'px-8 py-4 text-sm md:text-base'
        : ($inline ? 'px-3 py-1.5 text-xs' : 'py-2.5 px-4 text-[11px]');
    $radius = $inline ? 'rounded-lg' : 'rounded-xl';
    $prefOptions = \App\Models\WaitlistVote::SLOT_PREFERENCES;
    $prefLabel = $myPref !== null && isset($prefOptions[$myPref]) ? $prefOptions[$myPref] : null;
@endphp

<div class="{{ $inline ? 'flex items-center gap-2' : '' }}"
     data-waitlist-actions="{{ $item->slug }}"
     data-waitlist-state="{{ $voted ? 'voted' : 'vote' }}">

    @if($heroPriceLabel !== null)
        <p class="text-sm font-bold text-slate-200 mb-2" data-testid="course-hero-waitlist-full-course-price">{{ $heroPriceLabel }}</p>
        @guest
            <p class="text-xs text-slate-400 mb-2">Голосование без оплаты. Голос будет учтён после входа.</p>
        @endguest
    @endif
    @if($voted)
        {{-- Голос учтён: повторный клик отзывает его (MG 01-09-2026). --}}
        <form method="POST" action="{{ route('shop.waitlist.unvote') }}"
              class="{{ $inline ? 'contents' : 'w-full' }}"
              data-waitlist-submit="unvote">
            @csrf
            <input type="hidden" name="slug" value="{{ $item->slug }}">
            <button type="submit" data-testid="waitlist-unvote"
                    data-waitlist-unvote="{{ $item->slug }}"
                    title="{{ $application ? 'Отозвать заявку' : 'Отозвать голос' }}"
                    class="flex justify-center items-center {{ $inline ? '' : 'w-full' }} {{ $size }} {{ $inline
                        ? 'text-emerald-400 hover:text-emerald-300 transition'
                        : 'bg-transparent border border-emerald-500/30 hover:border-emerald-500/60 text-emerald-400 font-bold '.$radius.' transition-all' }}">
                <i class="fas fa-check {{ $inline ? 'mr-1' : 'mr-2' }}"></i>
                {{ $application ? 'Заявка учтена' : 'Голос учтен' }}@if($prefLabel) · {{ $prefLabel }}@endif
                <i class="fas fa-times {{ $inline ? 'ml-1' : 'ml-2' }} opacity-60"></i>
            </button>
        </form>
    @elseif($item->status === \App\Models\CourseWaitlistItem::STATUS_PAYMENT_OPEN)
        @if($item->course?->is_visible)
            <a href="{{ route('shop.course.show', $item->course->slug) }}#tariffs"
               data-testid="waitlist-payment-open"
               class="flex justify-center items-center w-full {{ $size }} bg-emerald-600 hover:bg-emerald-500 text-white font-bold {{ $radius }} transition-all">
                Открыта оплата — к курсу
            </a>
        @else
            <span class="block text-center {{ $size }} font-bold text-emerald-400 bg-emerald-500/10 {{ $radius }}">
                Открыта оплата — свяжитесь с куратором
            </span>
        @endif
    @else
        <form method="POST" action="{{ route('shop.waitlist.vote') }}"
              data-testid="waitlist-vote-form"
              class="{{ $inline ? 'contents' : 'w-full' }}"
              data-waitlist-submit="vote"
              data-waitlist-goal="waitlist_join">
            @csrf
            <input type="hidden" name="slug" value="{{ $item->slug }}">
            {{-- Пожелание времени — только когда слот ещё не решён (MG 24-09-2026). --}}
            @if(! $item->slot && ! $application)
                <select name="slot_preference" data-waitlist-pref="{{ $item->slug }}"
                        title="Когда вам удобно?"
                        class="{{ $inline
                            ? 'text-xs font-semibold text-slate-300 bg-[#141A28] border border-[#1F2636] hover:border-brand/50 rounded-lg px-2 py-1.5'
                            : 'w-full mb-2 '.($hero ? 'text-sm' : 'text-xs').' font-semibold text-slate-300 bg-[#141A28] border border-[#1F2636] hover:border-brand/50 rounded-lg px-2 py-2' }}">
                    <option value="">Когда удобно?</option>
                    @foreach($prefOptions as $prefKey => $prefOptionLabel)
                        <option value="{{ $prefKey }}">{{ $prefOptionLabel }}</option>
                    @endforeach
                </select>
            @endif
            <button type="submit" data-testid="waitlist-vote"
                    data-waitlist-vote="{{ $item->slug }}"
                    class="flex justify-center items-center {{ $inline ? 'gap-1' : 'w-full' }} {{ $size }} {{ $hero ? 'bg-brand hover:bg-brand-hover hover:-translate-y-1 shadow-[0_0_20px_rgba(232,92,36,0.3)]' : 'bg-brand hover:opacity-90' }} text-white font-bold {{ $radius }} transition-all">
                <i class="fas fa-hand mr-2"></i>
                {{ $application ? 'Подать заявку' : ($voteLabel ?? 'Намерен участвовать') }}
            </button>
            @if($application)
                <p class="text-xs text-slate-400 mt-2">Заявка сохраняется после входа или регистрации.</p>
            @endif
        </form>
    @endif
</div>
