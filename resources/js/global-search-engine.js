/*
 * H7590 — поисковый движок шапки: Fuse.js по клиентскому индексу
 * public/search/index-{hash}.json (артикул SearchIndexBuilder::write()).
 * Грузится динамически из global-search.js — см. комментарий там.
 */
import Fuse from 'fuse.js';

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

    const items = payload.items ?? [];
    const fuse = new Fuse(items, {
        // Русские запросы короткие и падежные: ищем вхождение в любом месте,
        // порог мягче дефолтного (0.6), минимум 2 символа.
        threshold: 0.35,
        ignoreLocation: true,
        minMatchCharLength: 2,
        getFn(item, path) {
            const value = Fuse.config.getFn(item, path);
            return typeof value === 'string' ? value.normalize('NFC') : value;
        },
        keys: [
            { name: 'title', weight: 0.75 },
            { name: 'hint', weight: 0.25 },
        ],
    });

    return {
        search(q, limit = 5) {
            const ranked = fuse
                .search(q.normalize('NFC'), { limit })
                .map((hit) => hit.item);
            const normalized = q.normalize('NFC').toLowerCase();
            const terms = normalized.split(/[\s\p{Z}]+/u).filter(Boolean);
            if (terms.length < 2) return ranked;

            // Match title + teacher terms exactly, as /poisk does, even when
            // Fuse's whole-query fuzzy match cannot span two index fields.
            const matches = (item, term) => [item.title, item.hint].some(value =>
                typeof value === 'string' && value.normalize('NFC').toLowerCase().includes(term));
            const exactCourses = new Set(items.filter(item => item.type === 'курс' && item.hint
                && terms.every(term => matches(item, term))));
            const rankedSet = new Set(ranked);
            const missing = [...exactCourses].filter(item => !rankedSet.has(item));
            if (!missing.length) return ranked;

            // Keep Fuse's order for existing literal matches of every type
            // and exact course matches; fill in missing courses before fuzzy-only hits.
            const isExact = item => exactCourses.has(item) || matches(item, normalized);
            const combined = [...ranked.filter(isExact), ...missing, ...ranked.filter(item => !isExact(item))];
            return limit >= 0 ? combined.slice(0, limit) : combined;
        },
    };
}
