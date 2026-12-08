{{--
    Карточка членства (H2644) + полка записей клуба.

    Сама карточка — student.partials.membership-status: её же показывает
    гибридная «Сегодня» (на проде CABINET_HYBRID), так что уровень подписки
    и срок читаются одинаково в обоих макетах. Формулировки карточки
    ограничены §2.4 спецификации (заканчивается ПРАВО, а не «доступ будет
    отозван») — править там. Партиал сам решает, рисовать ли себя: без
    платного периода карточки нет, остаётся только полка (или ничего).
--}}
@include('student.partials.membership-status')

{{-- Полка записей клуба: курсы, открытые членством, а не покупкой. --}}
@if(!empty($clubShelf) && $clubShelf->isNotEmpty())
<div class="mb-16">
    <h3 class="text-2xl font-extrabold text-gray-900 mb-6 flex items-center">
        <i class="fas fa-box-archive text-[#38BDF8] mr-3"></i>Записи клуба
        <div class="ml-3 px-3 py-1 bg-sky-50 text-sky-600 text-sm font-bold rounded-full border border-sky-100">{{ $clubShelf->count() }}</div>
    </h3>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
        @foreach($clubShelf as $clubCourse)
            <div class="bg-white rounded-2xl shadow-[0_2px_12px_rgba(0,0,0,0.04)] border border-gray-100 hover:border-[#38BDF8]/40 hover:shadow-[0_15px_35px_rgba(56,189,248,0.08)] hover:-translate-y-1 transition-all duration-300 flex flex-col p-6">
                @php($clubScope = app(\App\Services\Membership\ClubEntitlement::class)->scopeLabelFor($clubCourse))
                <span class="self-start px-2.5 py-1 bg-sky-50 text-sky-600 text-[10px] font-bold uppercase tracking-widest rounded border border-sky-100 mb-3">
                    {{-- H2886: объем назван на карточке. Курс, от которого клуб дает один
                         блок, не должен читаться как курс целиком — иначе полка обещает
                         больше, чем открывает, и разбираться будет уже оплативший. --}}
                    По клубу@if($clubScope) · {{ $clubScope }}@endif
                </span>
                <h4 class="text-lg font-bold text-gray-900 mb-4 leading-snug line-clamp-2">{{ $clubCourse->title }}</h4>
                <a href="{{ route('student.course', $clubCourse->slug) }}"
                   class="mt-auto flex items-center justify-center w-full px-4 py-2.5 bg-gray-50 text-gray-900 text-sm font-bold rounded-xl hover:bg-[#38BDF8] hover:text-white transition-all duration-300">
                    <span>Смотреть записи</span>
                    <i class="fas fa-arrow-right ml-2 text-xs opacity-50"></i>
                </a>
            </div>
        @endforeach
    </div>
</div>
@endif
