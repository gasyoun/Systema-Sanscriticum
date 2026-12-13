{{--
    Кнопки «Кабинет в мессенджере» в шапке витрины (волна W3).
    Рендерятся только при включённом features.mini_app и заполненной
    конфигурации платформы; ссылки строятся из config/miniapp.php,
    никогда не хардкодятся.
--}}
@if(config('features.mini_app'))
@php
    $links = [];

    if ((bool) config('miniapp.tg.enabled') && config('miniapp.tg.bot_username')) {
        $links[] = [
            'url' => 'https://t.me/'.ltrim((string) config('miniapp.tg.bot_username'), '@')
                .'/app?utm_source=site&utm_medium=header&utm_campaign=miniapp',
            'icon' => 'fab fa-telegram-plane',
            'title' => 'Кабинет в Telegram',
        ];
    }

    if ((bool) config('miniapp.vk.enabled') && config('miniapp.vk.app_id')) {
        $links[] = [
            'url' => 'https://vk.com/app'.config('miniapp.vk.app_id'),
            'icon' => 'fab fa-vk',
            'title' => 'Кабинет во ВКонтакте',
        ];
    }

    if ((bool) config('miniapp.max.enabled') && config('miniapp.max.bot_username')) {
        $links[] = [
            'url' => 'https://max.ru/'.ltrim((string) config('miniapp.max.bot_username'), '@').'?startapp=site_header',
            'icon' => 'fa-bolt',
            'title' => 'Кабинет в MAX',
        ];
    }
@endphp
@if($links !== [])
    <div class="hidden lg:flex items-center gap-1.5">
        @foreach($links as $link)
            <a href="{{ $link['url'] }}"
               target="_blank"
               rel="noopener noreferrer"
               title="{{ $link['title'] }}"
               class="w-9 h-9 flex items-center justify-center rounded-xl bg-[#111622] border border-[#1F2636] text-slate-400 hover:text-white hover:border-brand active:scale-95 transition-all">
                <i class="{{ $link['icon'] }} text-sm"></i>
            </a>
        @endforeach
    </div>
@endif
@endif
