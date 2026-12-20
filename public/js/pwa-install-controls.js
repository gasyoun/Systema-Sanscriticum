(() => {
    const root = document.querySelector('[data-pwa-install]');
    if (!root || !window.isSecureContext) return;

    const actions = root.querySelector('[data-pwa-actions]');
    const button = root.querySelector('[data-pwa-button]');
    const guide = root.querySelector('[data-pwa-guide]');
    const status = root.querySelector('[data-pwa-status]');
    if (!actions || !button || !guide || !status) return;

    const standalone = window.matchMedia?.('(display-mode: standalone)');
    let deferred = null;
    let prompting = false;
    let installedHere = false;

    const inApp = () => installedHere || standalone?.matches || navigator.standalone === true;

    function render() {
        const hideActions = inApp();
        if (hideActions && actions.contains(document.activeElement)) {
            if (!status.textContent) status.textContent = 'Кабинет уже открыт как приложение.';
            status.focus();
        }
        actions.hidden = hideActions;
        button.hidden = hideActions || !deferred || prompting;
        button.disabled = button.hidden;
    }

    function usableButton() {
        return document.visibilityState !== 'hidden' && button.isConnected
            && !button.hidden && !button.matches(':disabled')
            && !button.closest('[inert], [aria-hidden="true" i]')
            && button.getClientRects().length > 0
            && window.getComputedStyle(button).visibility === 'visible';
    }

    const mutationWatch = typeof window.MutationObserver === 'function'
        ? new window.MutationObserver(dropUnavailable) : null;
    const sizeWatch = typeof window.ResizeObserver === 'function'
        ? new window.ResizeObserver(dropUnavailable) : null;

    function forgetPrompt() {
        deferred = null;
        mutationWatch?.disconnect();
        sizeWatch?.disconnect();
    }

    function dropUnavailable() {
        if (!deferred || usableButton()) return false;
        forgetPrompt();
        render();
        return true;
    }

    function watchAvailability() {
        // Watch the affordance and its ancestors, not the whole dynamic cabinet.
        if (mutationWatch) {
            for (let node = button; node; node = node.parentElement) {
                mutationWatch.observe(node, {
                    childList: true,
                    attributes: true,
                    attributeFilter: ['inert', 'aria-hidden', 'disabled', 'hidden', 'style', 'class'],
                });
            }
        }
        sizeWatch?.observe(button);
    }

    function report(message) {
        status.textContent = message;
        if (document.activeElement === button) status.focus();
    }

    window.addEventListener('beforeinstallprompt', (event) => {
        // Leave the browser's install UI alone if our button cannot serve this event.
        if (inApp() || prompting || document.visibilityState === 'hidden'
            || !event.cancelable || typeof event.prompt !== 'function') return;
        forgetPrompt();
        deferred = event;
        render();
        if (dropUnavailable()) return;
        watchAvailability();
        event.preventDefault();
    });

    button.addEventListener('click', async () => {
        if (!deferred || inApp() || prompting || dropUnavailable()) return;
        const event = deferred;
        forgetPrompt(); // One native event can only be used once.
        prompting = true;
        try {
            const request = event.prompt(); // Still in the user's click; do not await before this call.
            report('Запрос установки передан браузеру.');
            render();
            const result = await request;
            const choice = result?.outcome ? result : await event.userChoice;
            if (inApp()) return;
            if (choice?.outcome === 'accepted') {
                report('Запрос принят. Когда установка завершится, откройте кабинет с нового значка.');
            } else if (choice?.outcome === 'dismissed') {
                guide.open = true;
                report('Вы закрыли запрос. Ниже есть инструкция по установке из меню браузера.');
            } else {
                guide.open = true;
                report('Браузер не сообщил результат. Сверьтесь с инструкцией ниже.');
            }
        } catch {
            if (!inApp()) {
                guide.open = true;
                report('Не удалось открыть запрос установки. Сверьтесь с инструкцией ниже.');
            }
        } finally {
            prompting = false;
            render();
        }
    });

    window.addEventListener('appinstalled', () => {
        installedHere = true;
        forgetPrompt();
        report('Браузер подтвердил установку. Значок может появиться не сразу.');
        render();
    });

    standalone?.addEventListener?.('change', () => {
        if (inApp()) forgetPrompt();
        render();
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) forgetPrompt();
        render();
    });
    document.addEventListener('visibilitychange', dropUnavailable);
    window.addEventListener('resize', dropUnavailable);
    render();
})();
