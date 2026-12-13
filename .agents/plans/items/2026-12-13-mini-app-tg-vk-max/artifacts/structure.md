# Структура — где что лежит

_Created: 13-12-2026 · Статус: черновик_

## 1. Новые файлы (в этом же репозитории, без нового проекта)

```text
app/
  MiniApp/
    Platform.php                 # enum: Telegram, Vk, Max, Web
    LaunchData.php               # DTO: platform, externalId, issuedAt, payloadHash
    MiniContext.php              # что известно о текущем запуске (для views/middleware)
    LaunchVerifier.php           # интерфейс verify(string $raw, Platform): ?LaunchData
    Verifiers/
      TelegramVerifier.php       # HMAC по initData
      VkVerifier.php             # vk_* + sign, base64url
      MaxVerifier.php            # WebAppData + hash, \n-строка
    IdentityBinder.php           # поиск users.*, привязка (только пустое поле), конфликты
    LaunchRecorder.php           # запись mini_app_launches
    MiniTokenIssuer.php          # выдача/отзыв mini_app_tokens
  Http/
    Controllers/MiniApp/
      EntryController.php        # GET /app — загрузчик или сразу кабинет
      SessionController.php      # POST /app/session — проверка, вход, токен
      CatalogController.php      # GET /app/catalog — витрина
      MoreController.php         # GET /app/more — расписание/оплата/поддержка/выход
    Middleware/
      ResolveMiniPlatform.php    # кладёт MiniContext в контейнер и в сессию
      MiniAppEnabled.php         # флаговый гейт (404 при OFF)
config/
  miniapp.php                    # TTL, флаги, id приложений (без секретов в коде)
resources/
  views/
    miniapp/
      entry.blade.php            # страница-загрузчик (boot.js)
      login.blade.php            # вход почта+пароль в каркасе
      catalog.blade.php
      more.blade.php
      partials/
        chrome.blade.php         # каркас: вкладки, safe-area, тема
        tabs.blade.php
        course-card.blade.php
  js/
    miniapp/
      boot.js                    # определяет платформу, шлёт POST, редиректит
      bridge.js                  # единый интерфейс
      adapters/{telegram,vk,max,web}.js
routes/
  mini.php                       # подключается из RouteServiceProvider с префиксом /app
database/migrations/
  2026_12_13_000001_create_mini_app_launches_table.php
  2026_12_13_000002_create_mini_app_tokens_table.php
tests/Feature/MiniApp/
  TelegramAuthTest.php           # вектор подписи, свежесть, replay, чужой hash
  VkAuthTest.php                 # вектор из документации VK
  MaxAuthTest.php                # вектор по алгоритму MAX
  BindingTest.php                # пустое поле / занятое / конфликт
  FlagOffTest.php                # при OFF /app = 404, кабинет не изменился
  MiniChromeTest.php             # вкладки только при mini-контексте
```

## 2. Правки существующих файлов (минимальные)

| Файл | Правка |
|---|---|
| `config/features.php` | флаг `mini_app` (+ `miniapp_tg/vk/max` при желании) |
| `app/Providers/RouteServiceProvider.php` (или `bootstrap/app.php`) | подключить `routes/mini.php` |
| `resources/views/layouts/student.blade.php` | одно условное `@include('miniapp.partials.chrome')` |
| `resources/js/app.js` | импорт `miniapp/boot.js` (или отдельный entry в `vite.config.js`) |
| `app/Http/Middleware/AddCspReportOnly.php` | `frame-ancestors` + `vk.com` / `vk.ru` / `max.ru`; `script-src` + `https://telegram.org` |
| `.env.example` + `docs/ENVIRONMENT_VARIABLES.md` | новые ключи; инвентарь **перегенерировать** (`php scripts/generate_env_inventory.php`) |
| `README.md` (роадмап) | одна строка «мини-приложение» в Next, когда начнём код |
| `docs/ROADMAP_MINI_APP_TG_VK_MAX_2026_2027.md` | появляется на волне W1, не раньше |

## 3. Чего в структуре не будет

- Отдельного каталога `mobile-app/` или второго `package.json` — это не новый фронтенд.
- Дублирующих контроллеров кабинета: страницы кабинета остаются на своих местах.
- Копий Blade-шаблонов урока/ДЗ/расписания — только каркас и витрина.
- Хардкода id приложений и секретов: всё через `config/miniapp.php` + `.env`.

## 4. Сборка и проверка

```bash
npm run build                     # Vite: boot.js / bridge.js
C:\php83\php.exe artisan test --filter=MiniApp
C:\php83\php.exe artisan pint --dirty
php scripts/generate_env_inventory.php --check
```

Ручная проверка после деплоя — по чек-листу в `deploy.md` §5.
