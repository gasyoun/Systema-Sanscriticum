{{--
    H8804 — инструменты подписки в навигации кабинета.

    До этого /dvaram/concordance, /dvaram/metodichki и /dvaram/kosha не имели
    ни одной ссылки в интерфейсе: попасть туда можно было только зная URL.
    При этом /klub обещает «Поиск по «Конкордансу грамматик» и методички» —
    то есть подписчик платит за то, что потом не находит.

    Показываем ровно те ссылки, на которые у человека есть право: право
    спрашиваем у того же резолвера, что и контроллеры (ClubEntitlement), иначе
    ссылка ведёт в 403. Уровень без права (Чандала) эти поверхности не видит —
    их продаёт /klub, а не тупик в кабинете.

    Видимость поверхностей — по контуру предложения: при выключенном
    MEMBERSHIP_THREE_TIER_OFFER контроллеры отвечают 404, и ссылка была бы
    мёртвой (surfacesVisibleFor — тот же предикат, что в контроллерах).
--}}
@php
    $clubToolsUser = auth()->user();
    $clubToolsEntitlement = app(\App\Services\Membership\ClubEntitlement::class);
    $clubToolsVisible = app(\App\Services\Membership\ThreeTierOffer::class)->surfacesVisibleFor($clubToolsUser);

    $clubTools = $clubToolsVisible ? array_values(array_filter([
        $clubToolsEntitlement->allows($clubToolsUser, 'grammar_concordance')
            ? ['route' => 'student.concordance', 'is' => 'student.concordance', 'icon' => 'fa-magnifying-glass', 'label' => 'Конкорданс грамматик']
            : null,
        $clubToolsEntitlement->allows($clubToolsUser, 'metodichki')
            ? ['route' => 'student.metodichki', 'is' => 'student.metodichki*', 'icon' => 'fa-book', 'label' => 'Методички']
            : null,
        $clubToolsEntitlement->allows($clubToolsUser, 'maximum_tooling')
            ? ['route' => 'student.kosha', 'is' => 'student.kosha', 'icon' => 'fa-book-open-reader', 'label' => 'Коша-словарь']
            : null,
        // 21-12-2026 (MG go, «сервис-остров»): /dvaram/lesson-first не имел ни одной
        // ссылки в продукте — 0 органических заходов за 5 дней при живых читателях
        // Конкорданса. Вход по тому же резолверу прав (lesson_first_concordance).
        $clubToolsEntitlement->allows($clubToolsUser, 'lesson_first_concordance')
            ? ['route' => 'student.lesson-first', 'is' => 'student.lesson-first*', 'icon' => 'fa-list-ol', 'label' => 'Разборы Бюлера']
            : null,
    ])) : [];
@endphp

@if ($clubTools !== [])
    <div class="px-4 pt-5 pb-1 text-[10px] font-bold uppercase tracking-widest text-gray-500">Подписка</div>
    @foreach ($clubTools as $clubTool)
        <a href="{{ route($clubTool['route']) }}"
           class="{{ request()->routeIs($clubTool['is']) ? 'bg-[#2C2C32] text-white border-l-2 border-brand' : 'text-gray-400 hover:bg-[#252529] hover:text-white border-l-2 border-transparent' }} flex items-center px-4 py-3 text-sm font-bold rounded-r-xl transition-all">
            <i class="fas {{ $clubTool['icon'] }} mr-3 w-5 text-center {{ request()->routeIs($clubTool['is']) ? 'text-brand' : 'text-gray-500' }}"></i>
            {{ $clubTool['label'] }}
        </a>
    @endforeach
@endif
