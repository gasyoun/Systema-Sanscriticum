/**
 * We'll load the axios HTTP library which allows us to easily issue requests
 * to our Laravel back-end. This library automatically handles sending the
 * CSRF token as a header based on the value of the "XSRF" token cookie.
 */

import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Зеркало серверного rate-limit'а LeadController::store (1 / 5 сек / IP) —
// чтобы юзер видел "Отправка..." вместо голой 429.
let lastLeadSubmitAt = 0;

document.addEventListener('submit', function (event) {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (!form.action || !form.action.includes('/leads/store')) return;

    const now = Date.now();
    if (now - lastLeadSubmitAt < 5000) {
        event.preventDefault();
        return;
    }
    lastLeadSubmitAt = now;

    const button = form.querySelector('button[type="submit"]');
    if (!button) return;

    const originalText = button.innerHTML;
    button.disabled = true;
    button.innerHTML = 'Отправка...';

    setTimeout(() => {
        button.disabled = false;
        button.innerHTML = originalText;
    }, 5000);
}, true);

// Keep the WebSocket libraries out of builds without Reverb. The support
// widget polls until Echo is ready (or indefinitely if initialization fails).
if (import.meta.env.VITE_REVERB_APP_KEY) {
    Promise.all([import('laravel-echo'), import('pusher-js')])
        .then(([{ default: Echo }, { default: Pusher }]) => {
            window.Pusher = Pusher;
            window.Echo = new Echo({
                broadcaster: 'reverb',
                key: import.meta.env.VITE_REVERB_APP_KEY,
                wsHost: import.meta.env.VITE_REVERB_HOST,
                wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
                wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
                forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
                enabledTransports: ['ws', 'wss'],
            });
            window.dispatchEvent(new Event('support-chat:echo-ready'));
        })
        .catch((error) => {
            console.warn('Support chat realtime unavailable; using polling.', error);
        });
}
