// Beim Abmelden die zwischengespeicherten Fahrerseiten vom Gerät löschen.
// Die Workbox-Regel (vite.config.js) legt jede besuchte /driver/…-Seite
// 24 h in diesen Cache — darunter Verlaufsseiten mit der internen Notiz. Ein
// geteiltes Firmenhandy zeigte sie sonst dem nächsten Fahrer ohne Netz.

export const DRIVER_CACHE = 'driver-pages-cache';

export function isLogoutForm(form) {
    if (String(form?.method ?? '').toUpperCase() !== 'POST') return false;
    try {
        return new URL(form.action).pathname.endsWith('/logout');
    } catch {
        return false;
    }
}

export async function clearDriverCache(cachesApi) {
    if (!cachesApi) return;
    try {
        await cachesApi.delete(DRIVER_CACHE);
    } catch {
        // Ein voller oder gesperrter Speicher darf das Abmelden nie verhindern.
    }
}

export function installLogoutCacheClear(doc = document, cachesApi = globalThis.caches) {
    if (!cachesApi) return;

    doc.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!isLogoutForm(form) || form.dataset.cacheCleared) return;

        event.preventDefault();
        await clearDriverCache(cachesApi);
        form.dataset.cacheCleared = '1';
        // Natives submit() löst kein neues submit-Ereignis aus.
        form.submit();
    }, true);
}
