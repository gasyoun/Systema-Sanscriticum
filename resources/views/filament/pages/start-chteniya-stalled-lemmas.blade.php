<x-filament-panels::page>
    @php
        $rows = $this->stalledLemmas();
    @endphp

    <x-filament::section>
        <x-slot name="heading">Топ застрявших лемм</x-slot>
        <x-slot name="description">
            Слова, которые студенты открывают снова и снова, но не добавляют в свою колоду.
        </x-slot>

        @if($rows->isEmpty())
            <p class="text-sm text-gray-500">Пока нет данных — ни один студент еще не открывал слова в текстах курса.</p>
        @else
            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Прокрутка таблицы застрявших лемм">
                <table class="w-full text-sm">
                    <caption class="sr-only">Топ застрявших лемм</caption>
                    <thead>
                        <tr class="text-left text-gray-500 border-b border-gray-700/60">
                            <th scope="col" class="py-2 pr-4">Ключ леммы</th>
                            <th scope="col" class="py-2 pr-4">Пакет</th>
                            <th scope="col" class="py-2 pr-4">Открытий</th>
                            <th scope="col" class="py-2 pr-4">Студентов</th>
                            <th scope="col" class="py-2 pr-4">В колоде у</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rows as $row)
                            <tr class="border-b border-gray-800/60">
                                <td class="py-2 pr-4">
                                    <code class="font-semibold">{{ $row['lemma_slp1'] }}</code>
                                    @if(filled($row['surface']) && $row['surface'] !== $row['lemma_slp1'])
                                        <div>В тексте: <span lang="sa-Latn">{{ $row['surface'] }}</span></div>
                                    @endif
                                </td>
                                <td class="py-2 pr-4 text-gray-400">{{ $row['pack'] }}</td>
                                <td class="py-2 pr-4">{{ $row['lookups'] }}</td>
                                <td class="py-2 pr-4">{{ $row['students'] }}</td>
                                <td class="py-2 pr-4">{{ $row['added'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
