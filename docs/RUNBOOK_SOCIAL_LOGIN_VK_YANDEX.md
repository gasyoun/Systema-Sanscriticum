# Ранбук: соцвход ВКонтакте + Яндекс (Google — нет)

_Created: 01-12-2026 · Решение MG: «соцвход делаем ВК и Яндекс, Гугл не делаем»_

Код готов целиком: `laravel/socialite` + `socialiteproviders/vkontakte` + `socialiteproviders/yandex`
установлены, драйверы зарегистрированы в `EventServiceProvider` (`SocialiteWasCalled`),
маршруты `/auth/{provider}/redirect|callback` живут до catch-all, кнопки на `/login`
рисуются из `SocialAuthService::enabledProviders()` — **только для провайдеров с
заданным `client_id`**.

Значит вся работа сводится к четырём значениям из двух консолей и одной правке `.env`
на проде. Пока их нет — блока «или войдите через» на `/login` просто не существует
(проверено 01-12-2026: `VK_CLIENT_ID`, `YANDEX_CLIENT_ID`, `GOOGLE_*` в прод-`.env`
отсутствуют, кнопок нет).

---

## 1. Приложение VK ID

1. Открыть <https://id.vk.com/about/business/go> → «Создать приложение» (нужен вход
   в аккаунт, который останется владельцем; телефон подтверждён).
2. Тип — **Веб-сайт / «Сайт»**; базовый домен — `samskrte.ru`.
3. В настройках указать **Redirect URI** ровно:
   ```
   https://samskrte.ru/auth/vkontakte/callback
   ```
   Схема обязательна (`https`), хвостовой слэш не добавлять, `www` не подставлять.
4. Права (scope): **email** — без него VK не отдаст адрес, и студент получит
   аккаунт-заглушку (см. §5).
5. Забрать из настроек:
   - **ID приложения** → `VK_CLIENT_ID`
   - **Защищённый ключ** → `VK_CLIENT_SECRET`

Драйвер ходит на `https://oauth.vk.ru/authorize` (VK ID, не старый `oauth.vk.com`),
API-версия 5.199 — приложение должно быть создано именно в VK ID, старые «Standalone»
приложения не подойдут.

## 2. Приложение Яндекс

1. Открыть <https://oauth.yandex.ru/client/new>.
2. Платформа — **Веб-сервисы**; Redirect URI ровно:
   ```
   https://samskrte.ru/auth/yandex/callback
   ```
3. Доступы: **«Логин в Яндексе»** → `login:email`, `login:info` (без `login:email`
   не вернётся адрес почты).
4. Забрать **ClientID** → `YANDEX_CLIENT_ID`, **Client secret** → `YANDEX_CLIENT_SECRET`.

## 3. Правка `.env` на проде

Файл: `/var/www/html/.env` (владелец `www-data`, права как у остальных строк).
Добавить рядом с остальными ключами соцвхода (сейчас этих строк в файле нет):

```dotenv
# Соцвход: ВКонтакте + Яндекс. Google НЕ включаем (решение MG 01-12-2026).
VK_CLIENT_ID=
VK_CLIENT_SECRET=
VK_REDIRECT_URI=https://samskrte.ru/auth/vkontakte/callback

YANDEX_CLIENT_ID=
YANDEX_CLIENT_SECRET=
YANDEX_REDIRECT_URI=https://samskrte.ru/auth/yandex/callback

# Google: оставить пустым — иначе на /login появится третья кнопка.
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
```

`VK_REDIRECT_URI`/`YANDEX_REDIRECT_URI` дублируют то, что записано в консолях
намеренно: конфиг по умолчанию относительный (`/auth/vkontakte/callback`), а
провайдеры сверяют строку целиком — расхождение даёт `redirect_uri` mismatch.

## 4. Применить

На проде **включён кэш конфига** (`bootstrap/cache/config.php`), поэтому одного
`config:clear` мало:

```bash
cd /var/www/html
php artisan config:cache          # пересобрать кэш с новыми ключами
php artisan queue:restart         # воркеры подхватят новый конфиг
systemctl reload php8.3-fpm       # если php-fpm кэширует окружение
```

Без `config:cache` кнопки не появятся: `env()` читается только на этапе сборки кэша.

## 5. Проверка (без входа в аккаунты)

```bash
# 1) кнопки отрисовались — ровно две, без Google
curl -s https://samskrte.ru/login | grep -o -E 'ВКонтакте|Яндекс|Google' | sort | uniq -c

# 2) редирект уходит на провайдера (302 + Location с client_id)
curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' https://samskrte.ru/auth/vkontakte/redirect
curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' https://samskrte.ru/auth/yandex/redirect

# 3) до правки оба отдавали 404 — это нормальное состояние «провайдер выключен»
```

Ожидаемо: `302 → https://oauth.vk.ru/authorize?...` и
`302 → https://oauth.yandex.ru/authorize?...`. Если 404 — `client_id` пуст или кэш
конфига не пересобран. Если провайдер отвечает `invalid_client`/`redirect_uri` —
сверять строку redirect URI посимвольно.

Живой вход проверяется только руками владельцем аккаунта VK/Яндекса: кнопка →
согласие → возврат на `/dvaram`. После успеха в `social_accounts` появляется строка
с `provider = vkontakte|yandex`.

## 6. Что важно знать до включения

- **Анти-угон работает как задумано.** `SocialAuthController::providerVerifiedEmail()`
  считает email подтверждённым только у Google. Для VK и Яндекс `emailVerified = false`,
  поэтому если такой email **уже есть** в `users`, вход отклоняется с сообщением
  «Этот email уже привязан к аккаунту. Войдите по паролю…». Это не баг: без
  подтверждённого владения email автолинковка была бы захватом аккаунта.
- **Новый студент через VK/Яндекс получает email-заглушку**
  (`vkontakte_<id>@social.local`), а реальный адрес сохраняется только в
  `social_accounts`. Следствие: магические ссылки, чеки и письма такому студенту
  не уходят. Если это неприемлемо — отдельное решение: считать email от VK/Яндекса
  подтверждённым (оба провайдера отдают только подтверждённые адреса при scope
  `email`) и снимать заглушку. Менять это «по ходу» нельзя — это денежно-доступная
  семантика, нужен рулинг.
- **iOS-обёртка** (`User-Agent: SystemaIOS/…`) кнопки не показывает — Apple
  Guideline 4.8, так и задумано; Safari и остальные клиенты не затронуты.
- **Google** остаётся в `SocialAuthService::SUPPORTED` как код, но без `client_id`
  не включается. Пустые `GOOGLE_*` — единственный переключатель; заводить
  приложение в Google Cloud не нужно.
- **Старые привязки.** Если в `social_accounts` уже есть строки `provider = google`,
  их владельцы входят по паролю/магии — соцвход у них просто исчезнет из UI.

## 7. Откат

Убрать четыре значения (или закомментировать), затем `php artisan config:cache` —
кнопки исчезают, маршруты снова 404. Никаких миграций и данных ранбук не трогает.
