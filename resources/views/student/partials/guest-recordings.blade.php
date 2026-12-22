@if (isset($guestRecordings) && $guestRecordings->isNotEmpty())
    @php
        $guestTz = auth()->user()->effectiveTimezone() ?? config('app.timezone');
    @endphp
    <section class="mb-8" aria-labelledby="guest-recordings-title">
        <h2 id="guest-recordings-title" class="mb-4 text-2xl font-extrabold text-gray-900">Записи гостевых уроков</h2>
        <div class="space-y-3">
            @foreach ($guestRecordings as $recording)
                @php
                    $start = $recording->session_start->copy()->timezone($guestTz);
                    $players = array_filter([
                        'kinescope' => \App\Support\KinescopePilot::embedForLesson($recording, $recording->course_id) ? 'Kinescope' : null,
                        'rutube' => \App\Http\Controllers\StudentController::parseVideoId($recording->rutube_url, 'rutube') ? 'RuTube' : null,
                        'youtube' => \App\Http\Controllers\StudentController::parseVideoId($recording->youtube_url, 'youtube') ? 'YouTube' : null,
                        'vk' => \App\Http\Controllers\StudentController::parseVideoId($recording->video_url, 'vk') ? 'VK Видео' : null,
                    ]);
                    if (!$players && str_starts_with((string) $recording->video_url, 'https://')) {
                        $players['video'] = 'Видео';
                    }
                @endphp
                @continue(!$players)
                <details class="group rounded-2xl border border-gray-200 bg-white"
                         x-data="{ expanded: false, player: '{{ array_key_first($players) }}' }"
                         @toggle="expanded = $el.open">
                    <summary class="flex cursor-pointer flex-col gap-3 rounded-2xl p-4 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-700 sm:flex-row sm:items-center sm:justify-between">
                        <span class="min-w-0 break-words">
                            <span class="block text-sm text-gray-600">{{ $recording->course_title }} · <time datetime="{{ $start->toAtomString() }}">{{ $start->translatedFormat('j F Y') }}</time></span>
                            <span class="font-bold text-gray-900">{{ $recording->title }}</span>
                        </span>
                        <span class="shrink-0 text-sm font-bold text-sky-800">
                            <span class="group-open:hidden">Смотреть запись</span>
                            <span class="hidden group-open:inline">Закрыть запись</span>
                        </span>
                    </summary>
                    {{-- Плеер запрашивает видео только при раскрытии. Закрытие останавливает воспроизведение. --}}
                    <div class="px-4 pb-4">
                        @foreach ($players as $key => $label)
                            <template x-if="expanded && player === '{{ $key }}'">
                                <iframe src="{{ route('student.recording.gate', [$recording->course_slug, $recording->id, $key]) }}"
                                        title="{{ $recording->title }} · {{ $label }}" class="aspect-video w-full rounded-xl bg-black"
                                        allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen></iframe>
                            </template>
                        @endforeach
                        @if (count($players) > 1)
                            <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Выбор плеера">
                                @foreach ($players as $key => $label)
                                    <button type="button" @click="player = '{{ $key }}'" :aria-pressed="player === '{{ $key }}'"
                                            class="min-h-11 rounded-xl border border-gray-200 px-4 text-sm font-bold text-gray-800 aria-pressed:bg-sky-800 aria-pressed:text-white focus-visible:outline-offset-2">
                                        {{ $label }}
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </details>
            @endforeach
        </div>
    </section>
@endif
