<x-filament-panels::page>
    <div class="space-y-4">
        <p>Выберите урок и загрузите только сверенный PDF с условиями. Подготовка файла не открывает доступ ученикам.</p>
        <label class="block">
            Урок
            <select wire:model.live="supplement" class="block" required>
                @if(config('buhler_conditions_admin.xxxi_staging', false) === true || config('buhler_conditions_admin.xxxi_prepare', false) === true)
                    <option value="xxxi">XXXI — Имена числительные</option>
                @endif
                @if(config('buhler_conditions_admin.xxxii_staging', false) === true || config('buhler_conditions_admin.xxxii_prepare', false) === true)
                    <option value="xxxii">XXXII — Степени сравнения</option>
                @endif
            </select>
        </label>
    </div>
    @if(config('buhler_conditions_admin.xxxi_staging', false) === true || config('buhler_conditions_admin.xxxii_staging', false) === true)
    <form wire:submit="stage" class="space-y-4">
        <label class="block">
            PDF с условиями
            <input type="file" wire:model="pdf" accept="application/pdf" class="block" required>
        </label>
        @error('pdf')
            <p role="alert">{{ $message }}</p>
        @enderror
        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="pdf,stage">
            Сохранить в закрытом хранилище
        </x-filament::button>
    </form>
    @endif
    @if(config('buhler_conditions_admin.xxxi_prepare', false) === true || config('buhler_conditions_admin.xxxii_prepare', false) === true)
    <form wire:submit="prepare" class="space-y-4">
        <label class="block">
            <input type="checkbox" wire:model="confirmPreparation" required>
            Подготовить выбранный урок из закрытого черновика, не открывая доступ ученикам.
        </label>
        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="prepare">
            Подготовить к выпуску
        </x-filament::button>
    </form>
    @endif
</x-filament-panels::page>
