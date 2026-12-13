{{--
    GET /app — точка входа мини-приложения (публичная, без layouts).
    Boot-скрипт: обнаруживает платформу, проверяет запуск POST /app/session,
    либо тихо переподключается по запасному токену; без данных платформы
    показывает статичный экран-заставку со входом и каталогом.
--}}
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Кабинет самскрте</title>
    <style>
        :root { color-scheme: light dark; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            min-height: 100vh; display: flex; align-items: center; justify-content: center;
            background: #0A0D14; color: #e2e8f0;
            font-family: 'Nunito Sans', system-ui, -apple-system, 'Segoe UI', sans-serif;
            padding: 24px;
        }
        .card { max-width: 340px; width: 100%; text-align: center; }
        .brand { font-size: 28px; font-weight: 800; letter-spacing: 0.04em; color: #c9a24b; }
        .sub { margin-top: 8px; color: #94a3b8; font-size: 14px; line-height: 1.5; }
        .btn {
            display: block; margin: 12px auto 0; width: 100%; max-width: 260px;
            padding: 13px 16px; border-radius: 12px; text-decoration: none;
            font-size: 15px; font-weight: 700; text-align: center;
        }
        .btn-primary { background: #c9a24b; color: #101828; }
        .btn-ghost { border: 1px solid #334155; color: #cbd5e1; background: transparent; }
        .spinner { margin: 0 auto 12px; width: 28px; height: 28px; border: 3px solid #334155; border-top-color: #c9a24b; border-radius: 50%; animation: spin 0.9s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
    </style>
</head>
<body>
    <div class="card">
        <div id="mini-loading">
            <div class="spinner"></div>
            <div class="sub">Открываю кабинет…</div>
        </div>
        <div id="mini-static" style="display: none;">
            <div class="brand">самскрте</div>
            <div class="sub">Кабинет ученика — теперь прямо в мессенджере. Уроки, домашние задания, расписание и повторение.</div>
            <a class="btn btn-primary" href="{{ route('mini.login') }}">Войти</a>
            <a class="btn btn-ghost" href="{{ route('shop.index') }}">Каталог курсов</a>
            <a class="btn btn-ghost" href="{{ url('/') }}">Открыть сайт</a>
        </div>
    </div>
    <script>
    (function () {
        function csrf() {
            var m = document.querySelector('meta[name="csrf-token"]');
            return m ? m.getAttribute('content') : '';
        }
        function post(path, body, extraHeaders) {
            return fetch(path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: Object.assign({
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                }, extraHeaders || {}),
                body: JSON.stringify(body),
            }).then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
        }
        function launchPayload() {
            var h = location.hash;
            if (window.Telegram && window.Telegram.WebApp && window.Telegram.WebApp.initData) {
                return { platform: 'tg', data: window.Telegram.WebApp.initData };
            }
            var m = h.match(/tgWebAppData=([^&]+)/);
            if (m) return { platform: 'tg', data: decodeURIComponent(m[1]) };
            if (window.WebApp && window.WebApp.initData) {
                return { platform: 'max', data: window.WebApp.initData };
            }
            var m2 = h.match(/WebAppData=([^&]+)/);
            if (m2) return { platform: 'max', data: decodeURIComponent(m2[1]) };
            var q = location.search.replace(/^\?/, '');
            if (/vk_user_id=/.test(q) && /sign=/.test(q)) return { platform: 'vk', data: q };
            return null;
        }
        function showStatic() {
            var l = document.getElementById('mini-loading');
            var s = document.getElementById('mini-static');
            if (l) l.style.display = 'none';
            if (s) s.style.display = '';
        }
        function tokenGet() {
            try { return localStorage.getItem('samskrte_mini_token'); } catch (e) { return null; }
        }
        function tokenDrop() {
            try { localStorage.removeItem('samskrte_mini_token'); } catch (e) {}
        }
        function goLaunch() {
            var lp = launchPayload();
            if (!lp) { showStatic(); return; }
            post('/app/session', lp).then(function (res) {
                if (res && res.ok && res.status === 'home') {
                    if (res.token) { try { localStorage.setItem('samskrte_mini_token', res.token); } catch (e) {} }
                    location.replace('/app');
                } else if (res && res.ok && res.status === 'login') {
                    location.replace(@json(route('mini.login')));
                } else {
                    showStatic();
                }
            }).catch(function () { showStatic(); });
        }
        function tryToken() {
            var t = tokenGet();
            if (!t) { goLaunch(); return; }
            var lp = launchPayload();
            post('/app/session/token', { platform: lp ? lp.platform : 'tg', token: t }, { 'X-Mini-Token': t })
                .then(function (res) {
                    if (res && res.ok) { location.replace('/app'); }
                    else { tokenDrop(); goLaunch(); }
                })
                .catch(function () { goLaunch(); });
        }
        function boot() {
            if (!launchPayload()) { showStatic(); return; }
            tryToken();
        }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); }
        else { boot(); }
    })();
    </script>
</body>
</html>
