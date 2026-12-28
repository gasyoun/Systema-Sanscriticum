<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Презентация книги А. А. Зализняка — 18 декабря, регистрация</title>
    @include('partials.share-card', ['shareTitle' => 'Презентация книги А. А. Зализняка', 'shareDescription' => 'Регистрация на встречу Книжного клуба 18 декабря.'])
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; background: #f5f4f0; color: #1f2937; line-height: 1.5; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 32px 16px 64px; }
        h1 { font-size: 24px; line-height: 1.35; }
        .card { background: #fff; border-radius: 12px; padding: 24px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        .lead { color: #4b5563; }
        label { display: block; font-size: 14px; font-weight: 600; margin-bottom: 4px; }
        input[type="text"], input[type="email"] { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 16px; background: #fff; }
        .field { margin-bottom: 14px; }
        .hint { font-size: 13px; color: #6b7280; margin-top: 2px; }
        .errors { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; }
        .errors ul { margin: 4px 0 0; padding-left: 20px; }
        button { display: block; width: 100%; padding: 16px; font-size: 18px; font-weight: 700; color: #fff; background: #4338ca; border: 0; border-radius: 12px; cursor: pointer; }
        button:hover { background: #3730a3; }
        .consent { display: flex; gap: 8px; align-items: flex-start; font-size: 13px; font-weight: 400; }
        .consent input { margin-top: 3px; }
    </style>
</head>
<body>
<div class="wrap">
    <h1>🎙 Презентация книги А. А. Зализняка «Из жизни слов и языков. Лекции о лингвистике для школьников» — сборник из 10 лекций, прочитанных в московской школе ≪Муми-тролль≫ в 2005–2017 годах.</h1>
    <p class="lead">📅 18 декабря 2026, 14:50 (МСК)<br>
        Участие бесплатное, онлайн в Zoom, официальная часть длиной в час.</p>

    <nav aria-label="Презентация и доставка книги">
        <ul>
            <li><a href="https://planeta.ru/campaigns/zazaz/news/147314">Анонс презентации на Planeta</a></li>
            <li><a href="/knizhny-klub/dostavka">Оформить доставку книги</a> · <a href="https://planeta.ru/campaigns/zazaz/news/147315">Новость о доставке на Planeta</a></li>
        </ul>
    </nav>

    @if ($errors->any())
        <div class="errors">
            <strong>Проверьте форму:</strong>
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card">
        <p>Нет Telegram? Запишитесь здесь — <strong>ссылку на Zoom пришлём на этот e-mail за 30 минут до начала</strong>, запись эфира придёт сюда же после стрима. Ссылку не публикуем в открытых местах, поэтому регистрация нужна.</p>
        <form action="{{ route('leads.store') }}" method="POST">
            @csrf
            <input type="hidden" name="utm_source" value="zaliznyak_18dec">
            <input type="hidden" name="form_name" value="zaliznyak_presentation">
            <input type="hidden" name="source_article_slug" value="zaliznyak-18-12">

            <div class="field">
                <label for="name">Имя *</label>
                <input type="text" id="name" name="name" required minlength="2" value="{{ old('name') }}">
            </div>
            <div class="field">
                <label for="contact">Email *</label>
                <input type="email" id="contact" name="contact" required value="{{ old('contact') }}">
                <div class="hint">На этот адрес придёт ссылка на Zoom. Проверьте написание — и после записи загляните в «Спам».</div>
            </div>
            <div class="field">
                <label class="consent">
                    <input type="checkbox" name="pd_consent" value="1" required @checked(old('pd_consent'))>
                    <span>Согласен на обработку персональных данных (email и имя — только для рассылки ссылки на эфир и записи).</span>
                </label>
            </div>
            <div class="field">
                <label class="consent">
                    <input type="checkbox" name="is_promo_agreed" value="1" @checked(old('is_promo_agreed'))>
                    <span>Присылать анонсы следующих презентаций книжного клуба (необязательно).</span>
                </label>
            </div>

            <button type="submit">Записаться на презентацию</button>
        </form>
    </div>

    <p class="hint">Есть Telegram? Та же запись — у бота <a href="https://t.me/zaliznjak_bot">t.me/zaliznjak_bot</a>: кнопка «✅ Я иду», ссылка придёт в чат.</p>
</div>
</body>
</html>
