{{--
    Ссылки на все публичные документы из public/docs/ для подвала.
    Заголовки и порядок — из config/docs.php; незнакомые PDF дописываются в конец.
    Цвет ссылок настраивается через $linkClass (под тему конкретного layout'а).
--}}
@php
    $labels = config('docs', []);
    $order = array_keys($labels);

    $files = collect(glob(public_path('docs/*.pdf')))
        ->map(fn ($f) => pathinfo($f, PATHINFO_FILENAME))
        ->sortBy(function ($slug) use ($order) {
            $pos = array_search($slug, $order, true);

            return $pos === false ? PHP_INT_MAX : $pos;
        })
        ->values();

    $linkClass = $linkClass ?? 'text-gray-500 hover:text-brand transition-colors';
@endphp

{{-- H6373: веб-страница политики — живой URL /privacy нужен Google-верификации
     (consent screen, sensitive scope calendar); PDF остаётся ниже по списку. --}}
<a href="{{ route('privacy') }}" class="{{ $linkClass }}">Политика конфиденциальности</a>
@foreach ($files as $slug)
    <a href="{{ route('docs.show', $slug) }}" class="{{ $linkClass }}">
        {{ $labels[$slug] ?? \Illuminate\Support\Str::headline($slug) }}
    </a>
@endforeach
<a href="{{ route('refund.show') }}" class="{{ $linkClass }}">Условия возврата</a>
{{-- 152-ФЗ: согласие на аналитику можно отозвать в любой момент — переоткрывает баннер cookie. --}}
<button type="button" onclick="if (window.ssConsent) { window.ssConsent.reopen(); } return false;" class="{{ $linkClass }} cursor-pointer" data-cookie-settings>Настройки cookie</button>
