{{-- GET /app/login — вход почтой/паролем внутри мини-приложения --}}
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Вход — Кабинет самскрте</title>
    <style>
        :root { color-scheme: light dark; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            min-height: 100vh; display: flex; align-items: center; justify-content: center;
            background: #0A0D14; color: #e2e8f0;
            font-family: 'Nunito Sans', system-ui, -apple-system, 'Segoe UI', sans-serif;
            padding: 24px;
        }
        .card { max-width: 340px; width: 100%; }
        .brand { font-size: 22px; font-weight: 800; letter-spacing: 0.04em; color: #c9a24b; text-align: center; }
        .sub { margin: 6px 0 16px; color: #94a3b8; font-size: 13px; line-height: 1.5; text-align: center; }
        label { display: block; margin: 12px 0 4px; font-size: 12px; color: #94a3b8; }
        input[type="email"], input[type="password"] {
            width: 100%; padding: 12px; border-radius: 10px; border: 1px solid #334155;
            background: #101828; color: #e2e8f0; font-size: 15px;
        }
        input:focus { outline: 2px solid #c9a24b; outline-offset: 1px; }
        .btn {
            display: block; margin: 16px auto 0; width: 100%; padding: 13px 16px;
            border: none; border-radius: 12px; background: #c9a24b; color: #101828;
            font-size: 15px; font-weight: 700; cursor: pointer;
        }
        .alt { display: block; margin-top: 14px; text-align: center; color: #94a3b8; font-size: 13px; text-decoration: none; }
        .err { margin-top: 12px; padding: 10px 12px; border-radius: 10px; background: rgba(220, 38, 38, 0.12); border: 1px solid rgba(220, 38, 38, 0.4); color: #fca5a5; font-size: 13px; }
        .ok { margin-top: 12px; padding: 10px 12px; border-radius: 10px; background: rgba(34, 197, 94, 0.12); border: 1px solid rgba(34, 197, 94, 0.4); color: #86efac; font-size: 13px; }
        .remember { display: flex; align-items: center; gap: 8px; margin-top: 12px; font-size: 13px; color: #cbd5e1; }
    </style>
</head>
<body>
    <div class="card">
        <div class="brand">самскрте</div>
        <div class="sub">Войдите, чтобы привязать кабинет к этому мессенджеру. После первого входа пароль больше не понадобится.</div>

        @if(session('status'))
            <div class="ok">{{ session('status') }}</div>
        @endif

        <form method="POST" action="{{ route('mini.login.post') }}">
            @csrf
            <label for="email">Почта</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email" autofocus>

            <label for="password">Пароль</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">

            <label class="remember"><input type="checkbox" name="remember" value="1"> Запомнить меня</label>

            @error('email')
                <div class="err">{{ $message }}</div>
            @enderror

            <button type="submit" class="btn">Войти</button>
        </form>

        <a class="alt" href="{{ route('mini.entry') }}">← Назад</a>
        <a class="alt" href="{{ route('password.request') }}">Забыли пароль?</a>
    </div>
</body>
</html>
