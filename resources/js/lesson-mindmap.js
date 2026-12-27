const MERMAID_LOAD_TIMEOUT_MS = 30_000;

let enginePromise;

function loadMermaid(src) {
    if (enginePromise) return enginePromise;

    const script = document.createElement('script');
    enginePromise = new Promise((resolve, reject) => {
        let finished = false;
        const finish = (settle, value) => {
            if (finished) return;
            finished = true;
            clearTimeout(timeout);
            script.onload = null;
            script.onerror = null;
            settle(value);
        };
        const timeout = setTimeout(() => finish(reject, new Error('Mermaid load timed out')), MERMAID_LOAD_TIMEOUT_MS);

        try {
            script.src = src;
            script.onload = () => {
                if (finished) return;
                try {
                    const engine = window.mermaid;
                    engine.initialize({ startOnLoad: false, theme: 'neutral' });
                    finish(resolve, engine);
                } catch (error) {
                    finish(reject, error);
                }
            };
            script.onerror = (error) => finish(reject, error);
            document.head.append(script);
        } catch (error) {
            finish(reject, error);
        }
    }).catch((error) => {
        script.remove();
        enginePromise = undefined;
        throw error;
    });
    return enginePromise;
}

function setupMindmap(node) {
    const source = node.textContent;
    let pending = false;
    let rendered = false;
    let status;
    let retry;

    async function render() {
        if (pending || rendered || !node.isConnected) return;
        pending = true;
        if (retry) {
            retry.setAttribute('aria-disabled', 'true');
            status.textContent = 'Загружаем схему…';
        }

        try {
            const engine = await loadMermaid(node.dataset.mermaidSrc);
            if (!node.isConnected) return;
            // Keep the readable source until rendering has succeeded.
            const { svg, bindFunctions } = await engine.render('lesson-mindmap-diagram', source);
            if (!node.isConnected) return;
            node.innerHTML = svg;
            bindFunctions?.(node);
            rendered = true;

            if (retry) {
                status.textContent = 'Схема готова.';
                if (document.activeElement === retry) {
                    node.setAttribute('tabindex', '-1');
                    node.focus();
                }
                retry.remove();
            }
        } catch {
            if (!node.isConnected) return;
            node.textContent = source;
            if (!retry) {
                status = document.createElement('p');
                status.className = 'my-2 text-sm text-gray-700';
                status.setAttribute('role', 'status');
                retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'rounded-xl border border-gray-300 px-3 py-2 text-sm font-bold text-gray-800 hover:border-brand focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-900 aria-disabled:opacity-60';
                retry.textContent = 'Повторить загрузку схемы';
                retry.addEventListener('click', render);
                node.after(status, retry);
            }
            status.textContent = 'Не удалось показать схему. Исходный текст доступен.';
            retry.removeAttribute('aria-disabled');
        } finally {
            pending = false;
        }
    }

    if ('IntersectionObserver' in window) {
        let started = false;
        const observer = new IntersectionObserver((entries) => {
            if (started || !entries.some((entry) => entry.isIntersecting)) return;
            started = true;
            observer.disconnect();
            void render();
        }, { rootMargin: '200px' });
        observer.observe(node);
    } else {
        void render();
    }
}

const node = document.querySelector('[data-mermaid-src]');
if (node?.textContent.trim()) setupMindmap(node);
