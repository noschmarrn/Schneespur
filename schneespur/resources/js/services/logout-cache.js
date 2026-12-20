// Beim Abmelden die zwischengespeicherten Fahrerseiten vom Gerät löschen.
// Die Workbox-Regel (vite.config.js) legt die Fahreransicht und jede besuchte /driver/…-Seite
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

const LAST_DRIVER_KEY = 'schneespur-last-driver';

// Meldet sich der Vorgänger nicht ab, räumt niemand seine Seiten weg. Deshalb
// merkt sich das Gerät den zuletzt gesehenen Fahrer.
export async function clearCacheOnDriverChange(doc, storage, cachesApi) {
    const id = doc.querySelector('meta[name="driver-id"]')?.getAttribute('content');
    if (!id) return;
    try {
        if (storage.getItem(LAST_DRIVER_KEY) === id) return;
    } catch {
        // Gesperrter Speicher: Besitzer unbekannt, also verwerfen.
    }
    await clearDriverCache(cachesApi);
    try {
        storage.setItem(LAST_DRIVER_KEY, id);
    } catch {
        // Dann wird beim nächsten Aufruf erneut geleert.
    }
}

// Beim allerersten Aufruf steuert der Service Worker die Seite noch nicht, und
// nach einem Fahrerwechsel ist sie gerade verworfen worden. Ohne Nachladen
// ließe sich die App dann im Funkloch nicht neu öffnen. Nach einem Update
// verweist eine alte Seite auf gelöschte Dateien; maßgeblich ist die offene Seite.
export async function storeDriverPages(cachesApi, fetchApi = globalThis.fetch, doc = globalThis.document) {
    if (!cachesApi) return;
    const assets = Array.from(doc?.querySelectorAll('script[src*="/build/"], link[href*="/build/"]') ?? [],
        (el) => new URL(el.src || el.href).pathname);
    try {
        const cache = await cachesApi.open(DRIVER_CACHE);
        for (const [url, accept] of [['/driver', 'text/html'], ['/driver/job/active', 'application/json']]) {
            const cached = await cache.match(url);
            if (cached) {
                const html = url === '/driver' && assets.length ? await cached.text() : null;
                if (html === null || assets.every((path) => html.includes(path))) continue;
            }
            const response = await fetchApi(url, { headers: { Accept: accept }, credentials: 'same-origin', redirect: 'manual' });
            if (response.status === 200) await cache.put(url, response);
        }
    } catch {
        // Ohne Netz oder Speicher: der nächste Aufruf holt es nach.
    }
}

// Wartendes bleibt an den Fahrer gebunden auf dem Gerät liegen und geht erst
// hinaus, wenn er sich hier wieder anmeldet. Das muß er vor dem Abmelden wissen.
async function mayLogOut(text, queue) {
    const count = await Promise.race([
        Promise.all([queue.getCount(), queue.failedCount()]).then(([open, failed]) => open + failed).catch(() => 0),
        new Promise((resolve) => setTimeout(resolve, 3000, 0)),
    ]);
    return count === 0 || window.confirm(text.replace(':count', count));
}

export function installLogoutCacheClear(doc = document, cachesApi = globalThis.caches) {

    doc.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!isLogoutForm(form)) return;

        // Schon unterwegs: ein zweites Antippen (Handschuhe!) wird verworfen.
        // Sonst gingen zwei Abmeldungen hinaus, die zweite mit dem schon
        // ungültigen CSRF-Token — „Page Expired".
        event.preventDefault();
        if (form.dataset.logoutPending) return;
        form.dataset.logoutPending = '1';

        const text = form.dataset.pendingConfirm;
        const queue = globalThis.window?.foregroundSync?.queue;
        if (text && queue && !(await mayLogOut(text, queue))) {
            delete form.dataset.logoutPending;
            return;
        }

        await clearDriverCache(cachesApi);
        // Natives submit() löst kein neues submit-Ereignis aus.
        form.submit();
    }, true);
}
