/*
 * H7590 — поисковый движок шапки: Fuse.js по клиентскому индексу
 * public/search/index-{hash}.json (артикул SearchIndexBuilder::write()).
 * Грузится динамически из global-search.js — см. комментарий там.
 */
// Поиск принимает обычную строку, поэтому расширенные режимы Fuse не нужны.
import Fuse from 'fuse.js/basic';

/**
 * @param {string} indexUrl — URL актуального index-{hash}.json (из манифеста).
 * @returns {Promise<{search: (q: string, limit?: number) =>
 *   Array<{type: string, title: string, url: string, hint: ?string}>}>}
 */
export async function boot(indexUrl) {
    const response = await fetch(indexUrl, { headers: { Accept: 'application/json' } });
    if (!response.ok) {
        throw new Error('search index fetch failed: ' + response.status);
    }

    const payload = await response.json();

    const fuse = new Fuse(payload.items ?? [], {
        // Русские запросы короткие и падежные: ищем вхождение в любом месте,
        // порог мягче дефолтного (0.6), минимум 2 символа.
        threshold: 0.35,
        ignoreLocation: true,
        minMatchCharLength: 2,
        keys: [
            { name: 'title', weight: 0.75 },
            { name: 'hint', weight: 0.25 },
        ],
    });

    // Повторный фокус может запросить те же результаты. Не сканируем индекс снова.
    let lastSearch = null;

    return {
        search(q, limit = 5) {
            if (!lastSearch || lastSearch.query !== q || lastSearch.limit !== limit) {
                lastSearch = {
                    query: q,
                    limit,
                    items: fuse.search(q, { limit }).map((hit) => hit.item),
                };
            }

            return lastSearch.items.slice();
        },
    };
}
