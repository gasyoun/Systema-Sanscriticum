<x-filament-panels::page>
    <div>
        <noscript>
            <p class="mb-2 text-sm text-gray-600 dark:text-gray-300">Для календаря нужен JavaScript. Занятия можно посмотреть списком.</p>
        </noscript>

        <a href="{{ \App\Filament\Resources\ScheduleResource::getUrl('index') }}"
           class="text-sm font-medium text-primary-600 underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 dark:text-primary-400">
            Список занятий
        </a>
    </div>

    @livewire(\App\Filament\Widgets\ScheduleCalendarWidget::class)
</x-filament-panels::page>
