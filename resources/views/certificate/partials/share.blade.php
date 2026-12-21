@props([
    'url' => '',
    'text' => '',
])

<div data-certificate-share class="mt-5 bg-[#111622] border border-[#1F2636] rounded-3xl p-6 md:p-8">
    <div class="text-[11px] uppercase tracking-widest text-slate-500 font-bold mb-3">Поделиться</div>
    <div class="flex flex-wrap items-center gap-3">
        <a href="https://t.me/share/url?{{ http_build_query(['url' => $url, 'text' => $text]) }}"
           target="_blank"
           rel="noopener"
           class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#1F2636] border border-[#2A3348] text-sm font-semibold text-slate-200 hover:border-brand hover:text-white transition-colors">
            <i class="fab fa-telegram text-sky-400"></i> Telegram
        </a>
        <a href="https://vk.com/share.php?url={{ urlencode($url) }}"
           target="_blank"
           rel="noopener"
           class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#1F2636] border border-[#2A3348] text-sm font-semibold text-slate-200 hover:border-brand hover:text-white transition-colors">
            <i class="fab fa-vk text-blue-400"></i> ВКонтакте
        </a>
        <button type="button"
                data-copy-url="{{ $url }}"
                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#1F2636] border border-[#2A3348] text-sm font-semibold text-slate-200 hover:border-brand hover:text-white transition-colors">
            <i class="fas fa-link"></i> <span class="js-copy-label" aria-live="polite">Скопировать ссылку</span>
        </button>
    </div>
    <div hidden data-copy-fallback class="mt-4">
        <label class="block text-sm text-slate-200">
            Скопируйте ссылку вручную:
            <input type="text" readonly value="{{ $url }}"
                   class="mt-2 block w-full rounded-xl border border-[#2A3348] bg-[#1F2636] px-3 py-2 text-sm text-slate-200">
        </label>
    </div>
</div>

<script>
document.querySelectorAll('[data-certificate-share]').forEach(function (share) {
    var button = share.querySelector('[data-copy-url]');
    var label = share.querySelector('.js-copy-label');
    var fallback = share.querySelector('[data-copy-fallback]');
    var field = fallback.querySelector('input');
    var originalLabel = label.textContent;
    var restoreTimer;
    var latestCopy = 0;

    button.addEventListener('click', async function () {
        var attempt = ++latestCopy;
        clearTimeout(restoreTimer);
        label.textContent = originalLabel;
        fallback.hidden = true;

        var copied = false;
        try {
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                await navigator.clipboard.writeText(button.getAttribute('data-copy-url'));
                copied = true;
            }
        } catch (error) {
            // Some browsers deny clipboard writes. Leave the address on the page instead.
        }
        if (attempt !== latestCopy) {
            return;
        }

        if (!copied) {
            fallback.hidden = false;
            field.focus();
            field.select();
            return;
        }

        label.textContent = 'Скопировано';
        restoreTimer = setTimeout(function () {
            label.textContent = originalLabel;
        }, 2000);
    });
});
</script>
