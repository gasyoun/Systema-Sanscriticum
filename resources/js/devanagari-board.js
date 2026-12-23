/**
 * H6327 — постоянная доска прописи (Devanagari) в кабинете.
 *
 * @excalidraw/excalidraw — React-библиотека (официальная; «Vue» из постановки
 * задачи невозможно технически — у Excalidraw нет Vue-билда). Ставим React
 * только в ЭТОЙ точке входа: основной кабинет (Alpine/Livewire) её не тянет,
 * чанк грузится лениво через dynamic import на странице /dvaram/propisi.
 *
 * Сохранение: сцена (JSON) уходит на сервер (PUT) по debounce 800мс после
 * последнего изменения и на beforeunload. Загрузка: initialData с сервера.
 * Трафареты букв (прописи): initialData.libraryItems из
 * /libraries/devanagari-stencils.excalidrawlib — доступны в пикере Library
 * и сохраняются в localStorage после первой загрузки.
 */
import { createRoot } from 'react-dom/client';
import { createElement } from 'react';

const mount = document.getElementById('devanagari-board-root');

if (mount) {
    const sceneUrl = mount.dataset.sceneUrl;
    const saveUrl = mount.dataset.saveUrl;
    const libraryUrl = mount.dataset.libraryUrl;

    Promise.all([
        import('@excalidraw/excalidraw'),
        fetch(libraryUrl)
            .then((r) => (r.ok ? r.json() : { libraryItems: [] }))
            .then((payload) => (payload && Array.isArray(payload.libraryItems) ? payload : { libraryItems: [] }))
            .catch(() => ({ libraryItems: [] })),
        fetch(sceneUrl, { headers: { Accept: 'application/json' } }).then((response) => {
            if (!response.ok) throw new Error('Scene request failed: ' + response.status);
            return response.json();
        }),
    ])
        .then(([ExcalidrawModule, libraryPayload, scenePayload]) => {
            const Excalidraw = ExcalidrawModule.Excalidraw;

            let saveTimer = null;
            let saving = false;
            let dirty = false;

            const doSave = async () => {
                if (!dirty || saving || !window.__excalidrawApi) return;

                clearTimeout(saveTimer);
                dirty = false;
                saving = true;
                const status = document.getElementById('board-save-status');
                if (status) status.textContent = 'Сохранение…';
                try {
                    const api = window.__excalidrawApi;
                    // Отправляем элементы и цвет фона, но не личные настройки.
                    const scene = {
                        type: 'excalidraw',
                        version: 2,
                        source: 'https://samskrte.ru',
                        elements: api.getSceneElements(),
                        appState: { viewBackgroundColor: api.getAppState().viewBackgroundColor },
                    };
                    const response = await fetch(saveUrl, {
                        method: 'PUT',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            Accept: 'application/json',
                        },
                        body: JSON.stringify({ scene }),
                    });
                    if (!response.ok || response.redirected || (await response.json())?.saved !== true) {
                        throw new Error('Board save was not acknowledged');
                    }
                    if (status && !dirty) status.textContent = 'Сохранено ' + new Date().toLocaleTimeString('ru-RU');
                } catch {
                    dirty = true;
                    if (status) {
                        status.textContent = 'Не удалось сохранить доску. ';
                        const retry = document.createElement('button');
                        retry.type = 'button';
                        retry.className = 'underline';
                        retry.textContent = 'Повторить сохранение';
                        retry.addEventListener('click', doSave);
                        status.append(retry);
                    }
                    return; // Keep the drawing; retry on demand, not in a failure loop.
                } finally {
                    saving = false;
                }

                if (dirty) doSave(); // A newer change arrived while this write was in flight.
            };

            const guardUnsaved = (event) => {
                if (!dirty && !saving) return;
                event.preventDefault();
                event.returnValue = '';
                doSave();
            };

            const scheduleSave = () => {
                dirty = true;
                if (saving) return;
                clearTimeout(saveTimer);
                saveTimer = setTimeout(doSave, 800);
            };

            const root = createRoot(mount);
            const savedBackground = scenePayload.scene?.appState?.viewBackgroundColor;

            root.render(
                createElement(Excalidraw, {
                    initialData: {
                        elements: scenePayload.scene ? scenePayload.scene.elements : [],
                        appState: {
                            viewBackgroundColor: typeof savedBackground === 'string' && savedBackground.trim() !== ''
                                ? savedBackground : '#ffffff',
                        },
                        libraryItems: libraryPayload.libraryItems || [],
                        scrollToContent: true,
                    },
                    onChange: () => scheduleSave(),
                    UIOptions: {
                        canvasActions: {
                            loadScene: false,
                            saveToActiveFile: false,
                            export: { saveFileToDisk: true },
                            saveAsImage: true,
                            clearCanvas: true,
                        },
                    },
                    excalidrawAPI: (api) => {
                        window.__excalidrawApi = api;
                        window.addEventListener('beforeunload', guardUnsaved);
                    },
                }),
            );
        })
        .catch(() => {
            const message = document.createElement('p');
            message.className = 'text-red-600 p-4';
            message.setAttribute('role', 'alert');
            message.textContent = 'Доска прописи не загрузилась. Обновите страницу и попробуйте снова.';
            mount.replaceChildren(message);
        });
}
