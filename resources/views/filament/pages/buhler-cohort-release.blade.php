<x-filament-panels::page>
    @if ($course && $groups->isNotEmpty())
        <p>{{ $course->title }} · ID {{ $course->id }}. Оплаты не меняются.</p>
        <ul class="list-disc pl-6">
            @foreach ($groups as $group)
                @php($state = $states->get($group->id))
                <li>
                    {{ $group->name }} · ID {{ $group->id }} · {{ $group->statusLabel() }}:
                    @if ($state)
                        завершён {{ $state->last_completed_chapter }},
                        выдача {{ $state->enabled ? 'включена' : 'выключена' }},
                        версия {{ $state->generation }}
                    @else
                        отметки нет, выдача выключена, версия 0
                    @endif
                </li>
            @endforeach
        </ul>
        <form wire:submit="save" class="grid max-w-lg gap-4">
            <label>Поток
                <select wire:model="data.group_id" class="block w-full rounded border">
                    <option value="">Выберите поток</option>
                    @foreach ($groups as $group)
                        <option value="{{ $group->id }}">{{ $group->name }} ({{ $group->id }})</option>
                    @endforeach
                </select>
            </label>
            <label>Номер последнего полностью пройденного урока (0, если ни одного)
                <input type="number" min="0" max="48" wire:model="data.last_completed_chapter" class="block w-full rounded border">
            </label>
            <label>Текущая версия потока
                <input type="number" min="0" wire:model="data.expected_generation" class="block w-full rounded border">
            </label>
            <label>Время подтверждения (UTC, ГГГГ-ММ-ДД ЧЧ:ММ:СС)
                <input type="text" wire:model="data.confirmed_at" class="block w-full rounded border">
            </label>
            <label>Служебный ID подтверждения, без личных данных
                <input type="text" maxlength="120" wire:model="data.evidence" class="block w-full rounded border">
            </label>
            <label><input type="checkbox" wire:model="data.correction"> Обоснованная поправка ранее записанной границы</label>
            <label><input type="checkbox" wire:model="data.enabled"> Включить выдачу для этого потока после проверки ролей</label>
            @foreach ($errors->all() as $error)
                <span role="alert">{{ $error }}</span>
            @endforeach
            <x-filament::button type="submit">Записать отметку</x-filament::button>
        </form>
    @else
        <p>Канонический курс или однозначный поток не найден. Запись недоступна.</p>
    @endif
</x-filament-panels::page>
