import { SyncQueue, currentOwner } from './sync-queue.js';
import { clearDriverCache } from './logout-cache.js';

const MAX_RETRIES = 3;
// Wartezeit bis zum nächsten Versuch nach einem Halt (Index = Zahl der Fehlversuche - 1).
const RETRY_DELAYS_MS = [60_000, 300_000];
const CSRF_RETRY_DELAY_MS = 300_000;
// Bei schwachem Netz darf ein hängendes Foto die Warteschlange nicht festhalten.
const PHOTO_TIMEOUT_MS = 120_000;

function photoForm(photo, fields) {
    const form = new FormData();
    for (const [name, value] of Object.entries(fields)) {
        if (value !== null && value !== undefined) form.append(name, value);
    }
    form.append('photo', new Blob([photo.bytes], { type: photo.type }), photo.name);
    return form;
}

export class ForegroundSync {
    constructor() {
        this.queue = new SyncQueue();
        this.syncing = false;
        this._again = false;
        this._timer = null;
        this._bound = {
            onOnline: () => this.flush(),
            onVisibilityChange: () => {
                if (document.visibilityState === 'visible') this.flush();
            },
        };
    }

    async init() {
        await this.queue.init();

        window.addEventListener('online', this._bound.onOnline);
        document.addEventListener('visibilitychange', this._bound.onVisibilityChange);

        if (navigator.onLine) {
            this.flush();
        }

        return this;
    }

    destroy() {
        window.removeEventListener('online', this._bound.onOnline);
        document.removeEventListener('visibilitychange', this._bound.onVisibilityChange);
        this._clearTimer();
    }

    _clearTimer() {
        clearTimeout(this._timer);
        this._timer = null;
    }

    async flush() {
        if (!navigator.onLine) return;
        // Während eines Laufs hinzugekommene Einträge: danach noch einmal.
        if (this.syncing) {
            this._again = true;
            return;
        }
        this.syncing = true;
        this._clearTimer();
        try {
            let stopped;
            do {
                this._again = false;
                stopped = await this._flush();
                // Nach einem Halt wiederholt der Timer; ein sofortiger Lauf verbrauchte Versuche.
            } while (this._again && !stopped);
        } catch {
            // IndexedDB o. ä. kaputt: der Aufrufer (Ereignis-Listener) kann nichts damit anfangen.
        } finally {
            this.syncing = false;
        }
    }

    _retryIn(ms) {
        this._clearTimer();
        this._timer = setTimeout(() => this.flush(), ms);
        this._timer?.unref?.(); // Node (Tests): ein wartender Timer hält den Prozeß nicht offen
    }

    async _flush() {
        const pending = await this.queue.getPending();
        if (pending.length === 0) return false;

        window.dispatchEvent(new CustomEvent('sync:start', { detail: { count: pending.length } }));

        let csrfToken;
        try {
            csrfToken = await this._refreshCsrfToken();
        } catch (e) {
            // signed_out: ohne den Fahrer geht es nicht weiter (Hinweis in layouts/driver.blade.php).
            const reason = e.signedOut ? 'signed_out' : 'csrf_refresh_failed';
            window.dispatchEvent(new CustomEvent('sync:error', { detail: { reason } }));
            this._retryIn(CSRF_RETRY_DELAY_MS);
            return true;
        }

        let syncedCount = 0;
        let failedCount = 0;
        let stopped = false;
        let photosDown = false;

        for (const entry of pending) {
            if (entry.photo && photosDown) continue;
            // Das `_token` im Formular stammt aus der alten Sitzung und würde vor dem
            // Header geprüft (VerifyCsrfToken) — also weg damit, auch bei Altbeständen.
            const { _token, ...data } = entry.data || {};
            let error = null;
            let ok = false;
            let sentAt;
            try {
                // Wann der Fahrer wirklich gedrückt hat — der Server prüft
                // den Wert auf Plausibilität (App\Support\ClientMoment).
                const fields = { ...data, client_occurred_at: data.client_occurred_at ?? entry.timestamp };
                const response = await window.axios({
                    url: entry.url,
                    method: entry.method,
                    data: entry.photo ? photoForm(entry.photo, fields) : fields,
                    ...(entry.photo && { timeout: PHOTO_TIMEOUT_MS }),
                    headers: {
                        ...entry.headers,
                        'X-CSRF-TOKEN': csrfToken,
                    },
                });
                // Einer Umleitung folgt der Browser: 200 allein heißt nicht, daß das Foto ankam.
                if (entry.photo && !response.data?.id) throw new Error('photo not confirmed');
                ok = response.status >= 200 && response.status < 300;
                sentAt = Date.parse(response.headers?.date);
            } catch (e) {
                error = e;
            }

            if (ok) {
                // Nur das Senden entscheidet über Erfolg. Scheitert das Merken, bleibt der
                // Eintrag offen; ein erneutes Senden erkennt der Server als Wiederholung.
                try {
                    await this.queue.markSynced(entry.id, sentAt);
                    syncedCount++;
                } catch {
                    this._retryIn(RETRY_DELAYS_MS[0]);
                    stopped = true;
                    break;
                }
                continue;
            }
            if (!error) continue;

            failedCount++;
            try {
                // Keep it, do not delete it. A dropped entry is an action
                // the driver performed and nobody has any record of.
                const status = error.response?.status;
                if (status === 422 || status === 413) {
                    // Der Server lehnt den Eintrag endgültig ab; die späteren
                    // sind davon unabhängig.
                    const reason = status === 413 ? 'too_large' : 'rejected';
                    await this.queue.markFailed(entry.id, reason, error.response.data?.message);
                    this._emitError(entry, reason);
                    continue;
                }

                const retryCount = (entry.retryCount || 0) + 1;
                if (retryCount >= MAX_RETRIES) {
                    await this.queue.markFailed(entry.id, 'max_retries');
                    this._emitError(entry, 'max_retries');
                    continue;
                }
                await this._updateRetryCount(entry.id, retryCount);
                if (entry.photo) {
                    // Auf ein Foto baut nichts auf: Aktionen gehen weiter hinaus, weitere Fotos nicht.
                    this._retryIn(RETRY_DELAYS_MS[retryCount - 1]);
                    photosDown = stopped = true;
                    continue;
                }
                // Vorübergehend: spätere Einträge bauen auf diesem auf, also
                // später hier weitermachen.
                this._retryIn(RETRY_DELAYS_MS[retryCount - 1]);
            } catch {
                // Merken gescheitert: Lauf sauber beenden, der Eintrag bleibt wie er war.
                this._retryIn(RETRY_DELAYS_MS[0]);
            }
            stopped = true;
            break;
        }

        await this.queue.removeSynced();

        window.dispatchEvent(new CustomEvent('sync:complete', {
            detail: {
                synced: syncedCount,
                failed: failedCount,
                failedStored: await this.queue.failedCount(),
            },
        }));
        return stopped;
    }

    _emitError(entry, reason) {
        window.dispatchEvent(new CustomEvent('sync:error', {
            detail: { entryId: entry.id, reason, url: entry.url },
        }));
    }

    // Holt das Token frisch aus einer HTML-Seite: Ist die Sitzung abgelaufen,
    // meldet das Erinnerungs-Cookie den Fahrer dabei neu an. Eine Umleitung
    // (z. B. auf /login) zählt als Fehler — deren Token gehört keinem Fahrer.
    async _refreshCsrfToken() {
        const response = await fetch('/driver', {
            headers: { Accept: 'text/html' },
            credentials: 'same-origin',
            redirect: 'manual',
        });
        if (!response.ok) {
            // Umgeleitet = Sitzung weg oder Datenschutzhinweise neu zu bestätigen:
            // die zwischengespeicherten Seiten dieses Fahrers gehören nicht mehr
            // auf das Gerät.
            const signedOut = response.type === 'opaqueredirect';
            if (signedOut) {
                await clearDriverCache(globalThis.caches);
            }
            throw Object.assign(new Error('csrf refresh http ' + response.status), { signedOut });
        }
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const token = doc.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
        if (!token) {
            throw new Error('No CSRF token found');
        }
        // Eine offen gebliebene Seite von Fahrer A darf nicht unter der
        // Server-Sitzung von Fahrer B nachsenden.
        const sessionOwner = doc.querySelector('meta[name="driver-id"]')?.getAttribute('content') ?? null;
        if (sessionOwner !== currentOwner()) {
            throw new Error('Session belongs to another driver');
        }
        document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
        return token;
    }

    async _updateRetryCount(id, retryCount) {
        const db = this.queue.db;
        if (!db) return;
        const entry = await db.get('pending_requests', id);
        if (!entry) return;
        entry.retryCount = retryCount;
        await db.put('pending_requests', entry);
    }
}

export const foregroundSync = new ForegroundSync();
