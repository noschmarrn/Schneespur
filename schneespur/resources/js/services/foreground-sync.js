import { SyncQueue, currentOwner } from './sync-queue.js';
import { clearDriverCache } from './logout-cache.js';

const MAX_RETRIES = 3;

export class ForegroundSync {
    constructor() {
        this.queue = new SyncQueue();
        this.syncing = false;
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
    }

    async flush() {
        if (this.syncing || !navigator.onLine) return;
        this.syncing = true;
        try {
            await this._flush();
        } finally {
            this.syncing = false;
        }
    }

    async _flush() {
        const pending = await this.queue.getPending();
        if (pending.length === 0) return;

        window.dispatchEvent(new CustomEvent('sync:start', { detail: { count: pending.length } }));

        let csrfToken;
        try {
            csrfToken = await this._refreshCsrfToken();
        } catch {
            window.dispatchEvent(new CustomEvent('sync:error', { detail: { reason: 'csrf_refresh_failed' } }));
            return;
        }

        let syncedCount = 0;
        let failedCount = 0;

        for (const entry of pending) {
            // Das `_token` im Formular stammt aus der alten Sitzung und würde vor dem
            // Header geprüft (VerifyCsrfToken) — also weg damit, auch bei Altbeständen.
            const { _token, ...data } = entry.data || {};
            try {
                const response = await window.axios({
                    url: entry.url,
                    method: entry.method,
                    // Wann der Fahrer wirklich gedrückt hat — der Server prüft
                    // den Wert auf Plausibilität (App\Support\ClientMoment).
                    data: {
                        ...data,
                        client_occurred_at: data.client_occurred_at ?? entry.timestamp,
                    },
                    headers: {
                        ...entry.headers,
                        'X-CSRF-TOKEN': csrfToken,
                    },
                });

                if (response.status >= 200 && response.status < 300) {
                    await this.queue.markSynced(entry.id);
                    syncedCount++;
                }
            } catch (error) {
                failedCount++;
                // Keep it, do not delete it. A dropped entry is an action
                // the driver performed and nobody has any record of.
                if (error?.response?.status === 422) {
                    // Der Server lehnt den Eintrag endgültig ab; die späteren
                    // sind davon unabhängig.
                    await this.queue.markFailed(entry.id, 'rejected');
                    window.dispatchEvent(new CustomEvent('sync:error', {
                        detail: { entryId: entry.id, reason: 'rejected', url: entry.url },
                    }));
                    continue;
                }

                const retryCount = (entry.retryCount || 0) + 1;
                if (retryCount >= MAX_RETRIES) {
                    await this.queue.markFailed(entry.id, 'max_retries');
                    window.dispatchEvent(new CustomEvent('sync:error', {
                        detail: { entryId: entry.id, reason: 'max_retries', url: entry.url },
                    }));
                    continue;
                }
                await this._updateRetryCount(entry.id, retryCount);
                // Vorübergehend: spätere Einträge bauen auf diesem auf, also
                // beim nächsten Lauf hier weitermachen.
                break;
            }
        }

        await this.queue.removeSynced();

        window.dispatchEvent(new CustomEvent('sync:complete', {
            detail: {
                synced: syncedCount,
                failed: failedCount,
                failedStored: await this.queue.failedCount(),
            },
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
            // Umgeleitet = Sitzung weg: die zwischengespeicherten Seiten dieses
            // Fahrers gehören nicht mehr auf das Gerät.
            if (response.type === 'opaqueredirect') {
                await clearDriverCache(globalThis.caches);
            }
            throw new Error('csrf refresh http ' + response.status);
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
