{{--
    Бесплатное знакомство: гостевые места на живые занятия ЧУЖИХ курсов
    (01-12-2026). Одна карточка = один курс, у которого в админке включён
    «разовое бесплатное посещение»; показываем ближайшее доступное занятие.

    Право: одно занятие на курс, один раз. Занятые места переезжают в календарь
    (бейдж «Гостевое место»), поэтому здесь их нет.

    Дизайн — по мотивам agenthere.ru/pricing: карточки без подложки и без
    обрамления + фирменный акцент --color-brand. Кнопки/плашки прямоугольные,
    карточки компактные.
--}}
@if(!empty($guestSeatsEnabled) && !empty($guestSeatCatalogue) && $guestSeatCatalogue->isNotEmpty())
    @php
        $guestTz = auth()->user()?->effectiveTimezone();
    @endphp

    <section class="mb-8" data-testid="guest-seats" aria-label="Открытые уроки">
        <div class="mb-4">
            <h2 class="text-2xl md:text-3xl font-extrabold text-[#101010] leading-tight">
                Открытые уроки
            </h2>
            <p class="mt-1 text-gray-500 text-sm md:text-base max-w-3xl">
                Только для наших студентов — одно бесплатное живое занятие другого курса.
                @if (config('features.cross_course_guest_recordings'))
                    Если урок запишут, после публикации вы сможете пересмотреть его в кабинете.
                @endif
            </p>
        </div>

        @if(session('guest_seat_status'))
            <div class="mb-3 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm font-semibold text-emerald-800">
                {{ session('guest_seat_status') }}
            </div>
        @endif

        @if($errors->has('guest_seat'))
            <div class="mb-3 rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm font-semibold text-rose-800">
                {{ $errors->first('guest_seat') }}
            </div>
        @endif

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach($guestSeatCatalogue as $item)
                @php
                    /** @var \App\Models\Course $course */
                    $course = $item['course'];
                    /** @var \App\Models\Schedule $schedule */
                    $schedule = $item['schedule'];
                    $start = $schedule->start;
                    $end = $start && $schedule->end?->gt($start)
                        ? $schedule->end
                        : $start?->copy()->addHours(\App\Models\Schedule::DEFAULT_DURATION_HOURS);
                @endphp

                <div class="flex flex-col p-4">
                    <div class="flex items-center justify-between mb-2">
                        <span class="rounded bg-brand/10 border border-brand/30 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-brand">
                            Бесплатно
                        </span>
                        <i class="fas fa-gift text-brand text-sm"></i>
                    </div>

                    <h3 class="text-base font-bold text-[#101010] mb-1 leading-snug line-clamp-2">
                        {{ $course->title }}
                    </h3>

                    @if(filled($schedule->title))
                        <p class="text-gray-500 text-xs mb-2 line-clamp-2">{{ $schedule->title }}</p>
                    @endif

                    @if($start)
                        <p class="text-gray-400 text-xs mb-0.5">
                            {{ $start->copy()->timezone($guestTz ?? config('app.timezone'))->translatedFormat('d F, l') }}
                        </p>
                        <p class="text-gray-600 text-xs font-semibold mb-2">
                            <i class="far fa-clock mr-1 opacity-70"></i>{{ \App\Support\Timezone::render($start, $guestTz) }}
                            @if($end)
                                <span class="opacity-50 mx-0.5">–</span>{{ \App\Support\Timezone::render($end, $guestTz) }}
                            @endif
                        </p>
                    @else
                        <div class="mb-2"></div>
                    @endif

                    @if($item['seats_left'] !== null)
                        <p class="text-gray-400 text-[11px] mb-2">
                            Свободных гостевых мест: {{ $item['seats_left'] }}
                        </p>
                    @endif

                    <form method="POST" action="{{ route('student.guest-seat.store', $schedule) }}" class="mt-auto">
                        @csrf
                        <button type="submit"
                                class="w-full flex items-center justify-center gap-1.5 px-3 py-2 rounded-md bg-brand hover:bg-brand-hover text-white text-xs font-bold transition-all duration-300 active:scale-[0.97]">
                            <span>Занять место</span>
                            <i class="fas fa-arrow-right text-[10px]"></i>
                        </button>
                    </form>
                </div>
            @endforeach
        </div>
    </section>
@endif
