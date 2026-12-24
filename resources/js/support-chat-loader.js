// The widget starts polling immediately; request push only for an active conversation.
if (import.meta.env.VITE_REVERB_APP_KEY) {
    let pending;
    window.loadSupportChatTransport = () => pending ??= import('./support-chat-transport')
        .then(({ createTransport }) => createTransport());
    document.dispatchEvent(new Event('support-chat-transport-ready'));
}
