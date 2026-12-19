let enginePromise;

function loadMermaid(src) {
    return enginePromise ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = src;
        script.onload = () => {
            try {
                const engine = window.mermaid;
                engine.initialize({ startOnLoad: false, theme: 'neutral' });
                resolve(engine);
            } catch (error) {
                reject(error);
            }
        };
        script.onerror = reject;
        document.head.append(script);
    });
}

async function renderMindmap(node) {
    try {
        const engine = await loadMermaid(node.dataset.mermaidSrc);
        // Keep the readable source until rendering has succeeded.
        const { svg, bindFunctions } = await engine.render('lesson-mindmap-diagram', node.textContent);
        if (!node.isConnected) return;
        node.innerHTML = svg;
        bindFunctions?.(node);
    } catch {
        // The text remains available when the library or diagram cannot load.
    }
}

const node = document.querySelector('[data-mermaid-src]');
if (node?.textContent.trim()) {
    if ('IntersectionObserver' in window) {
        let started = false;
        const observer = new IntersectionObserver((entries) => {
            if (started || !entries.some((entry) => entry.isIntersecting)) return;
            started = true;
            observer.disconnect();
            void renderMindmap(node);
        }, { rootMargin: '200px' });
        observer.observe(node);
    } else {
        void renderMindmap(node);
    }
}
