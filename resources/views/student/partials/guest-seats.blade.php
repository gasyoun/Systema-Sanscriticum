{{--
    Бесплатное знакомство: гостевые места на живые занятия ЧУЖИХ курсов
    (01-12-2026). Одна карточка = один курс, у которого в админке включён
    «разовое бесплатное посещение»; показываем ближайшее доступное занятие.

    Право: одно занятие на курс, один раз. Занятые места переезжают в календарь
    (бейдж «Гостевое место»), поэтому здесь их нет.
--}}
@if(!empty($guestSeatsEnabled) && !empty($guestSeatCatalogue) && $guestSeatCatalogue->isNotEmpty())
    @php
        $guestTz = auth()->user()?->effectiveTimezone();
    @endphp

    <div class="mb-16" data-testid="guest-seats">
        <div class="flex flex-wrap items-baseline gap-3 mb-2">
            <h3 class="text-2xl font-extrabold text-gray-900 flex items-center">
                <i class="fas fa-door-open text-[#8B5CF6] mr-3"></i>Бесплатное знакомство
                <div class="ml-3 px-3 py-1 bg-violet-50 text-violet-600 text-sm font-bold rounded-full border border-violet-100">{{ $guestSeatCatalogue->count() }}</div>
            </h3>
        </div>
        <p class="text-gray-500 text-sm mb-6 max-w-3xl">
            Живые занятия других курсов. Одно занятие на курс — бесплатно, один раз:
            занимайте место и приходите как гость.
        </p>

        @if(session('guest_seat_status'))
            <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800">
                {{ session('guest_seat_status') }}
            </div>
        @endif

        @if($errors->has('guest_seat'))
            <div class="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-800">
                {{ $errors->first('guest_seat') }}
            </div>
        @endif

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
            @foreach($guestSeatCatalogue as $item)
                @php
                    /** @var \App\Models\Course $course */
                    $course = $item['course'];
                    /** @var \App\Models\Schedule $schedule */
                    $schedule = $item['schedule'];
                    $start = $schedule->start;
                    $end = $schedule->end ?: ($start ? $start->copy()->addHours(\App\Models\Schedule::DEFAULT_DURATION_HOURS) : null);
                @endphp

                <div class="bg-white rounded-2xl shadow-[0_2px_12px_rgba(0,0,0,0.04)] border border-gray-100 hover:border-[#8B5CF6]/40 hover:shadow-[0_15px_35px_rgba(139,92,246,0.10)] hover:-translate-y-1 transition-all duration-300 flex flex-col p-6">
                    <span class="self-start px-2.5 py-1 bg-violet-50 text-violet-600 text-[10px] font-bold uppercase tracking-widest rounded border border-violet-100 mb-3">
                        Гостевое место
                    </span>

                    <h4 class="text-lg font-bold text-gray-900 mb-1 leading-snug line-clamp-2">
                        {{ $course->title }}
                    </h4>

                    @if($schedule->title)
                        <p class="text-gray-500 text-sm mb-3 line-clamp-2">{{ $schedule->title }}</p>
                    @endif

                    @if($start)
                        <p class="text-gray-400 text-sm mb-1">
                            {{ $start->translatedFormat('d F, l') }}
                        </p>
                        <p class="text-gray-600 text-sm font-semibold mb-3">
                            <i class="far fa-clock mr-1.5 opacity-60"></i>{{ \App\Support\Timezone::render($start, $guestTz) }}
                            @if($end)
                                <span class="opacity-50 mx-1">–</span>{{ \App\Support\Timezone::render($end, $guestTz) }}
                            @endif
                        </p>
                    @else
                        <div class="mb-3"></div>
                    @endif

                    @if($item['seats_left'] !== null)
                        <p class="text-xs text-gray-400 mb-3">
                            Свободных гостевых мест: {{ $item['seats_left'] }}
                        </p>
                    @endif

                    <form method="POST" action="{{ route('student.guest-seat.store', $schedule) }}" class="mt-auto">
                        @csrf
                        <button type="submit"
                                class="w-full flex items-center justify-center px-4 py-2.5 bg-gray-50 text-gray-900 text-sm font-bold rounded-xl hover:bg-[#8B5CF6] hover:text-white transition-all duration-300">
                            <span>Занять место</span>
                            <i class="fas fa-arrow-right ml-2 text-xs opacity-50"></i>
                        </button>
                    </form>
                </div>
            @endforeach
        </div>
    </div>
@endif
