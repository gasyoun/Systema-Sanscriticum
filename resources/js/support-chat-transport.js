import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

export function createTransport() {
    const echo = new Echo({
        broadcaster: 'reverb',
        Pusher,
        key: import.meta.env.VITE_REVERB_APP_KEY,
        wsHost: import.meta.env.VITE_REVERB_HOST,
        wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
        wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    });

    return {
        subscribe(id, onMessage, onStatus) {
            const name = 'support.conversation.' + id;
            const connection = echo.connector.pusher.connection;
            const onConnectionChange = ({ current }) => {
                if (current !== 'connected') onStatus(false);
            };
            const channel = echo.private(name);
            channel.listen('.chat.message', onMessage)
                .subscribed(() => onStatus(true))
                .error(() => onStatus(false));
            connection.bind('state_change', onConnectionChange);

            return () => {
                connection.unbind('state_change', onConnectionChange);
                echo.leave(name);
            };
        },
    };
}
