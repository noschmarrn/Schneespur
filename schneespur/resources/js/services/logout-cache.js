// Beim Abmelden die zwischengespeicherten Fahrerseiten vom Gerät löschen.
// Die Workbox-Regel (vite.config.js) legt jede besuchte /driver/…-Seite
// 24 h in diesen Cache — darunter Verlaufsseiten mit der internen Notiz. Ein
// geteiltes Firmenhandy zeigte sie sonst dem nächsten Fahrer ohne Netz.

export const DRIVER_CACHE = 'driver-pages-cache';

// Auch beim Anmelden: Nach einer abgelaufenen Sitzung meldet sich womöglich
// ein anderer Fahrer an, der die Seiten des vorigen nicht sehen soll.
export function isLogoutForm(form) {
    if (String(form?.method ?? '').toUpperCase() !== 'POST') return false;
    try {
        const path = new URL(form.action).pathname;
        return path.endsWith('/logout') || path.endsWith('/login');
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
        if (!isLogoutForm(form)) return;

        // Schon unterwegs: ein zweites Antippen (Handschuhe!) wird verworfen.
        // Sonst gingen zwei Abmeldungen hinaus, die zweite mit dem schon
        // ungültigen CSRF-Token — „Page Expired".
        event.preventDefault();
        if (form.dataset.logoutPending) return;
        form.dataset.logoutPending = '1';

        await clearDriverCache(cachesApi);
        // Natives submit() löst kein neues submit-Ereignis aus.
        form.submit();
    }, true);
}
