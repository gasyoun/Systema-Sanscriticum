@push('scripts')
<script>
    (() => {
        const button = document.getElementById('student-calendar-copy-link');
        const status = document.getElementById('student-calendar-copy-status');
        let copying = false;

        button.addEventListener('click', async () => {
            if (copying) return;
            copying = true;
            status.textContent = '';

            try {
                await navigator.clipboard.writeText(button.dataset.feedUrl);
                status.textContent = 'Ссылка скопирована.';
            } catch {
                status.textContent = 'Не удалось скопировать ссылку. Можно нажать «Добавить в календарь».';
            } finally {
                copying = false;
            }
        });
    })();
</script>
@endpush
