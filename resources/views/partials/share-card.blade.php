{{-- Blade's two-argument @section already escapes its content. Decode once before escaping the attribute. --}}
@php
    $sectionText = static fn (string $key) => trim(html_entity_decode($__env->yieldContent($key), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $shareTitle = $shareTitle ?? ($sectionText('og_title') ?: $sectionText('title'));
    $shareDescription = $shareDescription ?? ($sectionText('og_description') ?: $sectionText('meta_description'));
    $shareTitle = \Illuminate\Support\Str::squish($shareTitle) ?: 'Общество ревнителей санскрита';
    $shareDescription = \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish($shareDescription), 240)
        ?: 'Курсы санскрита и хинди, открытые занятия, статьи и словарь Общества ревнителей санскрита.';
    [$shareUrl, $shareWidth, $shareHeight, $shareMime] = \App\Support\ShareImage::resolve($shareImage ?? $sectionText('og_image'));
@endphp
<meta property="og:type" content="{{ $shareType ?? ($sectionText('og_type') ?: 'website') }}">
<meta property="og:site_name" content="Общество ревнителей санскрита">
<meta property="og:locale" content="ru_RU">
<meta property="og:url" content="{{ url()->current() }}">
<meta property="og:title" content="{{ $shareTitle }}">
<meta property="og:description" content="{{ $shareDescription }}">
<meta property="og:image" content="{{ $shareUrl }}">
<meta property="og:image:type" content="{{ $shareMime }}">
<meta property="og:image:width" content="{{ $shareWidth }}">
<meta property="og:image:height" content="{{ $shareHeight }}">
<meta property="og:image:alt" content="{{ $shareTitle }}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $shareTitle }}">
<meta name="twitter:description" content="{{ $shareDescription }}">
<meta name="twitter:image" content="{{ $shareUrl }}">
<meta name="twitter:image:alt" content="{{ $shareTitle }}">
