<!DOCTYPE html>
<html lang="ru" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ \App\Support\SeoTitle::plain($page?->title) }}</title>

    @php
        // SEO-META-1: promo pages had no meta description at all — Yandex built the
        // snippet from whatever it could. Prefer the constructor block text,
        // then the legacy description, then a per-title fallback.
        $seoDescription = trim(strip_tags((string) ($page?->showcase_description ?? '')));
        if ($seoDescription === '') {
            $seoDescription = trim(strip_tags((string) ($page?->description ?? '')));
        }
        if ($seoDescription === '') {
            $seoDescription = '«'.($page?->title ?? 'Общество ревнителей санскрита').'» — курсы, вебинары и материалы по санскриту.';
        }
        $seoDescription = \Illuminate\Support\Str::limit(
            preg_replace('/\s+/u', ' ', $seoDescription) ?? $seoDescription,
            160
        );
    @endphp
    <meta name="description" content="{{ $seoDescription }}">
    <link rel="canonical" href="{{ url()->current() }}">

    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=2">
    {{-- H6211 Low-1: PNG 512 + apple-touch + публичный манифест (иконка в мобильной выдаче) --}}
    <link rel="icon" type="image/png" sizes="512x512" href="{{ asset('images/icon-512.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/icon-180.png') }}">
    <link rel="manifest" href="{{ asset('manifest-site.webmanifest') }}">
    
    {{-- === SEO И OPEN GRAPH === --}}
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:title" content="{{ \App\Support\SeoTitle::plain($page?->title) }}">
    <meta property="og:description" content="{{ $seoDescription }}">

    @php
        // OG-картинка берется СТРОГО из «Главного изображения» (поле image_path
        // в legacy-настройках лендинга). Curator хранит ID медиафайла, а не путь,
        // поэтому резолвим его через Media — как во всех блоках конструктора.
        // Заглушка-фолбэк, если изображение не задано или запись удалена из медиатеки.
        $ogImage = asset('images/logo.png');

        if (!empty($page->image_path)) {
            $mainImg = is_numeric($page->image_path)
                ? \Awcodes\Curator\Models\Media::find($page->image_path)?->url
                : url(Storage::url($page->image_path));

            if (!empty($mainImg)) {
                $ogImage = $mainImg;
            }
        }
    @endphp

    <meta property="og:image" content="{{ $ogImage }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    {{-- === КОНЕЦ SEO === --}}

    {{-- FONTS & STYLES --}}
    @vite('resources/css/fonts.css')

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @vite('resources/js/alpine-standalone.js')
    @vite('resources/js/global-search.js') {{-- H7590 — лоадер поиска в шапке (Fuse.js лениво) --}}

    <style>
        body { font-family: 'Montserrat', sans-serif; }
        [x-cloak] { display: none !important; }
    </style>

    {{-- BOTFAQTOR (должен быть выше Метрики и Analytics) --}}
    {{-- 152-ФЗ: антибот собирает отпечаток браузера и IP — тоже только после согласия. --}}
    @include('partials.analytics-gate')
    <script type="text/javascript">
        window._ab_id_ = 170518;
        ssConsent.onAnalytics(function () {
            var s = document.createElement('script');
            s.src = 'https://cdn.botfaqtor.ru/one.js';
            document.head.appendChild(s);
        });
    </script>

    {{-- ANALYTICS --}}
    @if($page?->yandex_metrika_id)
    @include('partials.analytics-gate')
<script type="text/javascript">ssConsent.onAnalytics(function () {
       (function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
       m[i].l=1*new Date();
       for (var j = 0; j < document.scripts.length; j++) {if (document.scripts[j].src === r) { return; }}
       k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
       (window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");

       ym({{ $page?->yandex_metrika_id }}, "init", {
           clickmap:true,
           trackLinks:true,
           accurateTrackBounce:true,
           webvisor:true
       });
});
    </script>
    @endif

    @if($page?->vk_pixel_id)
    @include('partials.analytics-gate')
<script type="text/javascript">ssConsent.onAnalytics(function () {
      var _tmr = window._tmr || (window._tmr = []);
      _tmr.push({id: "{{ $page->vk_pixel_id }}", type: "pageView", start: (new Date()).getTime()});
      (function (d, w, id) {
        if (d.getElementById(id)) return;
        var ts = d.createElement("script"); ts.type = "text/javascript"; ts.async = true; ts.id = id;
        ts.src = "https://top-fwz1.mail.ru/js/code.js";
        var f = function () {var s = d.getElementsByTagName("script")[0]; s.parentNode.insertBefore(ts, s);};
        if (w.opera == "[object Opera]") { d.addEventListener("DOMContentLoaded", f, false); } else { f(); }
      })(document, window, "tmr-code");
});
    </script>
    @endif
</head>
<body class="bg-white text-gray-900 antialiased overflow-x-hidden"
      x-data="{ 
          openConsent: false, 
          targetUrl: '', 
          agreed: false,
          openDoc: false, docTitle: '', docUrl: '',

          askConsent(url) {
              this.targetUrl = url;
              this.agreed = false;
              this.openConsent = true;
          },
          proceed() {
              if (this.agreed) {
                  // Отправка целей
                  @if($page?->yandex_metrika_id)
                      if (typeof ym !== 'undefined') ym({{ $page->yandex_metrika_id }}, 'reachGoal', 'begin_checkout');
                  @endif
                  @if($page?->vk_pixel_id)
                      if (typeof _tmr !== 'undefined') _tmr.push({ type: 'reachGoal', id: {{ $page->vk_pixel_id }}, goal: 'begin_checkout' });
                  @endif
                  setTimeout(() => { window.location.href = this.targetUrl; }, 300);
              }
          },
          viewDocument(title, url) {
              this.docTitle = title;
              this.docUrl = url;
              this.openDoc = true;
          }
      }">

    <x-public-header variant="light" :show-login="false"
        :show-nav="! (isset($page) && $page->hide_default_nav)"
        :note-text="isset($page) ? $page->header_note_text : null"
        :note-url="isset($page) ? $page->header_note_url : null" />

    {{-- СЮДА БУДУТ ВСТАВЛЯТЬСЯ НАШИ БЛОКИ --}}
    @yield('content')

    {{-- ФУТЕР (Теплый тон, трехколоночный) --}}
    <footer class="bg-[#F2EBE1] border-t border-brand/10 text-gray-600 py-10 md:py-14">
        <div class="container mx-auto px-4">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 items-center text-center md:text-left">

                {{-- 1. ЛЕВАЯ КОЛОНКА: Текстовые ссылки (Временно скрыты) --}}
                <div class="flex flex-col space-y-3 items-center md:items-start">
                    {{-- 
                    <a href="#about" class="text-sm font-semibold hover:text-brand transition-colors duration-300">О преподавателе</a>
                    <a href="#courses" class="text-sm font-semibold hover:text-brand transition-colors duration-300">Программа курса</a>
                    <a href="#otz" class="text-sm font-semibold hover:text-brand transition-colors duration-300">Отзывы учеников</a>
                    <a href="#faq" class="text-sm font-semibold hover:text-brand transition-colors duration-300">Частые вопросы</a>
                    --}}
                </div>

                {{-- 2. ЦЕНТР: Брендинг, Документы и Копирайт --}}
                <div class="flex flex-col items-center justify-center text-center">
                    
                    {{-- Название --}}
                    <div class="font-bold text-[#101010] text-lg md:text-xl leading-tight mb-3" style="font-family: 'Charter', 'Bitstream Charter', 'Sitka Text', 'Georgia', serif;">
                        Общество ревнителей санскрита
                    </div>
                    
                    {{-- Документы --}}
                    <div class="flex flex-wrap justify-center items-center gap-x-4 gap-y-2 text-[13px] md:text-sm font-medium mb-4">
                        @include('partials.footer-docs', ['linkClass' => 'text-gray-500 hover:text-brand transition-colors duration-300'])
                    </div>

                    {{-- Копирайт --}}
                    <p class="text-gray-400 text-[13px] md:text-sm">
                        &copy; {{ date('Y') }} Все права защищены
                    </p>

                    {{-- Реквизиты ИП --}}
                    <div class="mt-3">
                        @include('partials.legal-requisites', ['class' => 'text-gray-400 text-[12px] md:text-[13px]'])
                    </div>

                </div>

                {{-- 3. ПРАВАЯ КОЛОНКА: Соцсети (В фирменном стиле) --}}
                <div class="flex justify-center md:justify-end gap-4">
                    {{-- Ссылка ВКонтакте --}}
                    <a href="https://vk.com/samskrtamru" target="_blank" rel="noopener noreferrer" 
                       class="w-12 h-12 flex items-center justify-center rounded-full bg-white border border-brand/20 text-brand hover:bg-brand hover:text-white hover:border-brand shadow-sm hover:shadow-md transition-all duration-300 group">
                        <i class="fab fa-vk text-xl group-hover:scale-110 transition-transform"></i>
                    </a>
                    
                    {{-- Ссылка Telegram --}}
                    <a href="https://t.me/rusamskrtam" target="_blank" rel="noopener noreferrer" 
                       class="w-12 h-12 flex items-center justify-center rounded-full bg-white border border-brand/20 text-brand hover:bg-brand hover:text-white hover:border-brand shadow-sm hover:shadow-md transition-all duration-300 group">
                        <i class="fab fa-telegram-plane text-xl group-hover:scale-110 transition-transform"></i>
                    </a>
                </div>

            </div>
        </div>
    </footer>

    {{-- МОДАЛКИ (PDF и Согласие) --}}
    @include('promo.partials.modals')

    {{-- СКРИПТЫ (Таймер и Скролл) --}}
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // 60 секунд
            setTimeout(function() {
                @if($page?->yandex_metrika_id)
                if (typeof ym !== 'undefined') ym({{ $page->yandex_metrika_id }}, 'reachGoal', 'time_60s');
                @endif
                @if($page?->vk_pixel_id)
                if (typeof _tmr !== 'undefined') _tmr.push({ type: 'reachGoal', id: {{ $page->vk_pixel_id }}, goal: 'time_60s'});
                @endif
            }, 60000); 

            // Скролл к форме (ищем ID order-form-anchor)
            let formBlock = document.getElementById('order-form-anchor');
            if (formBlock) {
                let observer = new IntersectionObserver(function(entries) {
                    if (entries[0].isIntersecting) {
                        @if($page?->yandex_metrika_id)
                        if (typeof ym !== 'undefined') ym({{ $page->yandex_metrika_id }}, 'reachGoal', 'scroll_bottom');
                        @endif
                        @if($page?->vk_pixel_id)
                        if (typeof _tmr !== 'undefined') _tmr.push({ type: 'reachGoal', id: {{ $page->vk_pixel_id }}, goal: 'scroll_bottom'});
                        @endif
                        observer.disconnect(); 
                    }
                });
                observer.observe(formBlock);
            }
        });
    </script>

    @include('partials.cookie-consent')
    @include('partials.newsletter-subscribe-popup')
    @if(config('support_promo_widget.geography_enabled') && auth()->guest() && request()->is('geography'))
        @include('partials.support-chat-widget', ['supportChatManualOpenOnly' => true])
    @endif
</body>
</html>