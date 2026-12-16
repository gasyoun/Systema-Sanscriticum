@extends('layouts.student')

@section('title', 'Коша-словарь')
@section('header', 'Коша: частотный указатель и словари CDSL')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 pb-12 space-y-6">
    <div class="bg-white rounded-xl border border-gray-200 p-5 text-sm text-gray-600">
        Топ-{{ number_format(5000, 0, '.', ' ') }} самых частотных лемм корпуса DCS (из {{ number_format($totalIndexed, 0, '.', ' ') }} индексированных) с указанием корпусной частоты и словарей CDSL (`MW`, `PWG`, `PWK`, `AP`, `GRA`, `SKD` и др.).
    </div>

    <form method="GET" action="{{ route('student.kosha') }}" class="bg-white rounded-xl border border-gray-200 p-4 flex flex-col sm:flex-row gap-3">
        <input
            type="text"
            name="q"
            value="{{ $q }}"
            placeholder="Поиск по лемме (IAST или SLP1, например dharma, rAma)..."
            class="flex-1 rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
        />
        <select name="dict" class="rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
            <option value="">Все словари</option>
            @foreach(['MW', 'PWG', 'PWK', 'AP', 'GRA', 'BUR', 'CAE', 'CCS', 'MD', 'SCH', 'SKD', 'VCP'] as $code)
                <option value="{{ $code }}" @selected($dict === $code)>{{ $code }}</option>
            @endforeach
        </select>
        <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">
            Искать
        </button>
    </form>

    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 py-2.5 border-b border-gray-100 text-xs text-gray-500">
            Найдено: {{ number_format($matchCount, 0, '.', ' ') }} (показаны первые {{ count($items) }})
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-stone-50 text-xs text-gray-600 uppercase">
                    <tr>
                        <th class="px-4 py-2.5 text-left">Лемма (IAST)</th>
                        <th class="px-4 py-2.5 text-left">SLP1</th>
                        <th class="px-4 py-2.5 text-right">Частота (DCS)</th>
                        <th class="px-4 py-2.5 text-right">Текстов</th>
                        <th class="px-4 py-2.5 text-left">Словари</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($items as $row)
                        <tr class="hover:bg-stone-50">
                            <td class="px-4 py-2 font-medium text-gray-900">{{ $row['iast'] }}</td>
                            <td class="px-4 py-2 font-mono text-xs text-gray-500">{{ $row['slp1'] }}</td>
                            <td class="px-4 py-2 text-right tabular-nums text-gray-700">{{ number_format((int) $row['evidence_count'], 0, '.', ' ') }}</td>
                            <td class="px-4 py-2 text-right tabular-nums text-gray-600">{{ $row['n_texts'] }}</td>
                            <td class="px-4 py-2 font-mono text-xs text-indigo-700">{{ $row['dicts'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-6 text-center text-gray-500">Совпадений не найдено.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
