{{--
    Каркас мини-приложения: нижние вкладки + мост платформы.
    Подключается из layouts.student и layouts.shop безусловно; сам решает,
    показываться ли (только при запуске из мессенджера и включённом флаге).
    Для обычного браузера рендерит ноль байт.
--}}
@if(($miniContext ?? null) && config('features.mini_app'))
@php
    $route = (string) (request()->route()?->getName() ?? '');
    $tabs = [
        ['label' => 'Сегодня',  'icon' => 'fa-home',      'route' => 'student.dashboard', 'active' => in_array($route, ['student.dashboard'], true)],
        ['label' => 'Учёба',    'icon' => 'fa-graduation-cap', 'route' => 'student.library', 'active' => in_array($route, ['student.library'], true)],
        ['label' => 'Колода',   'icon' => 'fa-layer-group','route' => 'student.srs',     'active' => in_array($route, ['student.srs', 'student.srs.decks', 'student.srs.stats', 'student.srs.deck'], true)],
        ['label' => 'Каталог',  'icon' => 'fa-store',      'route' => 'shop.index',      'active' => in_array($route, ['shop.index', 'shop.index.facets', 'shop.start', 'shop.pathway'], true)],
        ['label' => 'Ещё',      'icon' => 'fa-bars',       'route' => 'mini.more',       'active' => in_array($route, ['mini.more'], true)],
    ];
@endphp
<nav class="mini-tabs" role="navigation" aria-label="Навигация мини-приложения">
    @foreach($tabs as $tab)
        <a href="{{ route($tab['route']) }}" class="{{ $tab['active'] ? 'mini-tab-active' : '' }}">
            <i class="fas {{ $tab['icon'] }} text-base"></i>
            <span>{{ $tab['label'] }}</span>
        </a>
    @endforeach
</nav>
<style>
    body.mini-mode { padding-bottom: 76px; }
    .mini-tabs {
        position: fixed; left: 0; right: 0; bottom: 0; z-index: 60;
        display: flex; background: #ffffff;
        border-top: 1px solid #e7e2d8;
        padding-bottom: env(safe-area-inset-bottom, 0px);
        box-shadow: 0 -4px 16px rgba(16, 16, 16, 0.06);
    }
    .mini-tabs a {
        flex: 1 1 0; display: flex; flex-direction: column; align-items: center; gap: 2px;
        padding: 7px 2px 6px; font-size: 10px; line-height: 1.1;
        color: #8a8577; text-decoration: none; -webkit-tap-highlight-color: transparent;
    }
    .mini-tabs a.mini-tab-active { color: #b45309; font-weight: 700; }
</style>
<script>
(function () {
    var platform = @json($miniContext->platform->value);

    function isExternal(href) {
        if (!href || href.charAt(0) === '#') return false;
        if (/^(mailto:|tel:)/i.test(href)) return true;
        if (!/^https?:\/\//i.test(href)) return false;
        try { return new URL(href, location.origin).host !== location.host; } catch (e) { return true; }
    }

    // Оплата — всегда в системном браузере (решение D3): /checkout/* выходим
    // из WebView даже на свой же хост.
    function isCheckout(href) {
        try { return new URL(href, location.origin).pathname.indexOf('/checkout') === 0; }
        catch (e) { return href.indexOf('/checkout') === 0; }
    }

    // Внешние ссылки (оплата, документы, почта) — в системный браузер мессенджера,
    // никогда не внутрь WebView. Внутренние переходы не трогаем.
    document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a') : null;
        if (!a) return;
        var href = a.getAttribute('href') || '';
        var mustExit = isExternal(href) || isCheckout(href)
            || a.hasAttribute('data-mini-external') || a.target === '_blank';
        if (!mustExit) return;
        e.preventDefault();
        var target = href;
        try { target = new URL(href, location.origin).href; } catch (err) { /* leave as-is */ }
        var opened = false;
        try {
            if (platform === 'tg' && window.Telegram && window.Telegram.WebApp && window.Telegram.WebApp.openLink) {
                window.Telegram.WebApp.openLink(target, { try_instant_view: false }); opened = true;
            } else if (platform === 'vk' && window.vkBridge) {
                window.vkBridge.send('VKWebAppOpenLink', { url: target }); opened = true;
            } else if (platform === 'max' && window.WebApp && typeof window.WebApp.openLink === 'function') {
                window.WebApp.openLink(target); opened = true;
            }
        } catch (err) { opened = false; }
        if (!opened) window.open(target, '_blank');
    }, true);

    function initTg() {
        var w = window.Telegram && window.Telegram.WebApp;
        if (!w) return;
        try { w.ready(); w.expand(); } catch (e) {}
        try {
            if (w.colorScheme === 'dark') { w.setHeaderColor('#101828'); w.setBackgroundColor('#101828'); }
            else { w.setHeaderColor('#F4F1EA'); w.setBackgroundColor('#F4F1EA'); }
        } catch (e) {}
    }

    function initVk() {
        try { window.vkBridge.send('VKWebAppInit', {}); } catch (e) {}
    }

    if (platform === 'tg') {
        if (window.Telegram && window.Telegram.WebApp) { initTg(); }
        else {
            var s = document.createElement('script');
            s.src = 'https://telegram.org/js/telegram-web-app.js';
            s.onload = initTg;
            document.head.appendChild(s);
        }
    } else if (platform === 'vk') {
        if (window.vkBridge) { initVk(); }
        else {
            var v = document.createElement('script');
            v.src = 'https://unpkg.com/@vkontakte/vk-bridge/dist/browser.min.js';
            v.onload = initVk;
            document.head.appendChild(v);
        }
    }
})();
</script>
@endif
