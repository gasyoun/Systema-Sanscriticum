@php
    $items = collect($data['items'] ?? [])
        ->filter(fn ($item) => is_array($item) && (filled($item['value'] ?? null) || filled($item['label'] ?? null)))
        ->values();
@endphp

@if($items->isNotEmpty())
<section class="py-16 lg:py-24 bg-white relative font-nunito overflow-hidden">

    {{-- Легкий декоративный блик на фоне --}}
    <div class="absolute top-0 right-0 w-[30rem] h-[30rem] bg-orange-50 rounded-full blur-[80px] opacity-60 translate-x-1/3 -translate-y-1/4 pointer-events-none"></div>

    <div class="container mx-auto px-4 relative z-10">

        {{-- ========================================== --}}
        {{-- ЗАГОЛОВОК (По нашему стандарту)            --}}
        {{-- ========================================== --}}
        <div class="max-w-3xl mx-auto text-center flex flex-col items-center mb-16 lg:mb-20">
            <h2 class="text-3xl md:text-4xl lg:text-4xl font-extrabold text-[#101010] mb-5 tracking-tight">
                {{ $data['title'] ?? 'Формат обучения' }}
            </h2>
            <div class="w-20 h-1.5 bg-brand rounded-full mx-auto"></div>
        </div>



        {{-- УМНАЯ СЕТКА КАРТОЧЕК --}}
        <div class="flex flex-wrap justify-center gap-6 lg:gap-8 max-w-7xl mx-auto">

            @foreach($items as $item)
                {{-- ПРЕМИАЛЬНАЯ КАРТОЧКА --}}
                <div class="w-full sm:w-[calc(50%-12px)] lg:flex-1 lg:min-w-[240px] max-w-[360px] relative bg-gray-50 rounded-[2rem] p-8 md:p-10 border border-transparent shadow-sm hover:bg-white hover:shadow-[0_20px_40px_rgba(232,92,36,0.08)] hover:border-brand/20 hover:-translate-y-2 transition-all duration-500 group flex flex-col items-center justify-center text-center overflow-hidden">

                    {{-- Декоративный градиентный уголок (появляется при наведении) --}}
                    <div class="absolute -top-10 -right-10 w-32 h-32 bg-gradient-to-bl from-orange-50 to-transparent rounded-full opacity-0 group-hover:opacity-100 transition-opacity duration-500 z-0"></div>

                    {{-- Значение (Уменьшенный и аккуратный шрифт) --}}
                    @if(filled($item['value'] ?? null))
                    <div class="relative z-10 max-w-full break-words text-2xl md:text-2xl font-extrabold text-[#101010] mb-3 group-hover:text-brand group-hover:scale-105 transition-transform duration-500 tracking-tight">
                        {{ $item['value'] }}
                    </div>
                    @endif

                    {{-- Разделительная мини-линия (расширяется при наведении) --}}
                    @if(filled($item['value'] ?? null) && filled($item['label'] ?? null))
                    <div class="w-6 h-1 bg-gray-200 rounded-full mb-4 group-hover:w-12 group-hover:bg-brand/50 transition-all duration-500 relative z-10"></div>
                    @endif

                    {{-- Подпись --}}
                    @if(filled($item['label'] ?? null))
                    <p class="relative z-10 max-w-full break-words text-gray-500 text-xs md:text-sm font-bold uppercase tracking-widest leading-relaxed">
                        {{ $item['label'] }}
                    </p>
                    @endif

                </div>
            @endforeach

        </div>

    </div>
</section>
@endif
