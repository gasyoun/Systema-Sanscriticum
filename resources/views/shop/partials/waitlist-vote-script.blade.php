{{--
    Голосование ждуна без перезагрузки страницы (MG 14-12-2026: «после нажатия
    на «Намерен участвовать» не нужна перерисовка всей страницы, только
    кнопки»).

    Делегирование на document, а не обработчик на каждой кнопке: блок ждуна
    после голоса подменяется свежим фрагментом с сервера, и новые кнопки
    работают без перевешивания обработчиков.

    Что делает клиент:
      1) POST JSON на action формы (те же маршруты, что у формы без JS);
      2) берёт из ответа готовые фрагменты блоков (regions) и подменяет
         только блоки ждуна ЭТОГО курса на странице (data-waitlist-region);
      3) если фрагмент содержит Alpine-компонент (сердечко), переинициализирует
         его через Alpine.initTree;
      4) стреляет цель Метрики (data-waitlist-goal) — серверный флеш-маркер
         для fetch-пути не ставится, иначе он всплыл бы на следующей загрузке.

    Без JS всё работает по-старому: форма POST → редирект назад.
--}}
<script>
(function () {
    if (window.__waitlistVoteBound) {
        return;
    }
    window.__waitlistVoteBound = true;
    var pendingSlugs = new Set();

    function token(form) {
        var input = form.querySelector('input[name="_token"]');

        return input ? input.value : (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    }

    function regionsFor(slug) {
        var seen = [];
        Array.prototype.forEach.call(
            document.querySelectorAll('[data-waitlist-region][data-waitlist-slug]'),
            function (region) {
                if (region.getAttribute('data-waitlist-slug') !== slug) {
                    return;
                }
                var name = region.getAttribute('data-waitlist-region');
                if (name && seen.indexOf(name) === -1) {
                    seen.push(name);
                }
            }
        );

        return seen;
    }

    function replaceRegions(slug, fragments) {
        if (!fragments) {
            return;
        }

        Array.prototype.forEach.call(
            document.querySelectorAll('[data-waitlist-region][data-waitlist-slug]'),
            function (region) {
                if (region.getAttribute('data-waitlist-slug') !== slug) {
                    return;
                }
                var html = fragments[region.getAttribute('data-waitlist-region')];
                if (typeof html !== 'string' || html === '') {
                    return;
                }

                var template = document.createElement('template');
                template.innerHTML = html.trim();
                var fresh = template.content.firstElementChild;
                if (!fresh) {
                    return;
                }

                region.replaceWith(fresh);

                // Сердечко «Избранное» — Alpine-компонент: новый узел нужно поднять.
                if (window.Alpine && typeof window.Alpine.initTree === 'function') {
                    window.Alpine.initTree(fresh);
                }
            }
        );
    }

    function submit(form) {
        var region = form.closest('[data-waitlist-region]');
        var slug = region ? region.getAttribute('data-waitlist-slug') : '';
        if (!slug || pendingSlugs.has(slug)) {
            return Promise.resolve();
        }
        pendingSlugs.add(slug);

        var button = form.querySelector('button[type="submit"]');
        if (button) {
            button.disabled = true;
        }
        form.setAttribute('aria-busy', 'true');

        var payload = { slug: slug, regions: regionsFor(slug) };
        var select = form.querySelector('[name="slot_preference"]');
        if (select) {
            payload.slot_preference = select.value || null;
        }

        return fetch(form.getAttribute('action'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token(form),
            },
            body: JSON.stringify(payload),
            credentials: 'same-origin',
        }).then(function (response) {
            var type = response.headers.get('content-type') || '';
            var loginRedirect = false;
            if (response.redirected && response.url) {
                var target = new URL(response.url, window.location.origin);
                loginRedirect = target.origin === window.location.origin && target.pathname === '/login';
            }
            if (response.status === 401 || loginRedirect) {
                // Only an authentication response should send a guest to login.
                window.location.href = '/login';

                return;
            }
            if (response.redirected || !response.ok || type.indexOf('application/json') === -1) {
                return;
            }

            return response.json().then(function (data) {
                if (!data || !data.ok) {
                    return;
                }

                replaceRegions(slug, data.regions);

                var goal = form.getAttribute('data-waitlist-goal');
                if (goal && typeof window.shopReachGoal === 'function') {
                    window.shopReachGoal(goal);
                }
            });
        }).catch(function () {
            // Сеть упала: состояние на странице не трогаем — форма остаётся
            // рабочей, повторный клик безопасен (голос идемпотентный).
        }).then(function () {
            pendingSlugs.delete(slug);
            if (button && button.isConnected) {
                button.disabled = false;
            }
            if (form.isConnected) {
                form.removeAttribute('aria-busy');
            }
        });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target && event.target.closest ? event.target.closest('form[data-waitlist-submit]') : null;
        if (!form) {
            return;
        }

        event.preventDefault();
        submit(form);
    });
})();
</script>
