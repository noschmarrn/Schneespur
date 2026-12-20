import { openDB } from 'idb';

const DB_NAME = 'schneespur_sync';
const DB_VERSION = 2;
const STORE_NAME = 'pending_requests';

// The `synced` index carries the state. A third value needs no schema change:
// getPending() reads 0 and removeSynced() reads 1, so 2 falls out of both.
const SYNC_PENDING = 0;
const SYNC_DONE = 1;
const SYNC_FAILED = 2;

// Wem ein Eintrag gehört: die ID aus <meta name="driver-id"> der Fahrerseite.
// Auf einem geteilten Gerät darf ein Eintrag nie unter der Sitzung eines
// anderen Fahrers nachgesendet werden (Audit 2026-11). Einträge von vor diesem
// Feld haben keinen Besitzer und werden für angemeldete Fahrer übergangen.
export function currentOwner() {
    return globalThis.document?.querySelector?.('meta[name="driver-id"]')?.getAttribute('content') ?? null;
}

const ownedByCurrent = (entry) => (entry.userId ?? null) === currentOwner();

export class SyncQueue {
    constructor() {
        this.db = null;
    }

    async init() {
        this.db = await openDB(DB_NAME, DB_VERSION, {
            async upgrade(db, oldVersion, newVersion, tx) {
                if (!db.objectStoreNames.contains(STORE_NAME)) {
                    const store = db.createObjectStore(STORE_NAME, {
                        keyPath: 'id',
                        autoIncrement: true,
                    });
                    store.createIndex('by_synced', 'synced');
                    store.createIndex('by_timestamp', 'timestamp');
                }

                if (oldVersion > 0 && oldVersion < 2) {
                    // Migrate legacy boolean `synced` values to numbers (0/1) —
                    // boolean index keys are invalid and broke getAllFromIndex.
                    const store = tx.objectStore(STORE_NAME);
                    let cursor = await store.openCursor();
                    while (cursor) {
                        const value = cursor.value;
                        value.synced = value.synced ? 1 : 0;
                        await cursor.update(value);
                        cursor = await cursor.continue();
                    }
                }
            },
        });
        await this._claimLegacyEntries();
        return this;
    }

    // Einträge aus der Zeit vor der Nutzerbindung (oder aus dem alten Bundle,
    // bis das Gerät neu lädt) bekommt einmalig der Fahrer, der die App als
    // erster wieder öffnet — sonst gingen sie still verloren. Das Risiko auf
    // geteilten Geräten ist für diese Altbestände dasselbe wie vorher.
    async _claimLegacyEntries() {
        const owner = currentOwner();
        if (owner === null) return;
        const tx = this.db.transaction(STORE_NAME, 'readwrite');
        let cursor = await tx.store.openCursor();
        while (cursor) {
            if (!('userId' in cursor.value)) {
                await cursor.update({ ...cursor.value, userId: owner });
            }
            cursor = await cursor.continue();
        }
        await tx.done;
    }

    // Ein Foto liegt als ArrayBuffer im Eintrag: Safari verliert Blobs in IndexedDB mitunter.
    // Es braucht keinen eigenen Speicher und damit keine neue Datenbankversion.
    // shortcut: jedes Lesen der Warteschlange lädt die Fotos mit (je unter 1 MB); ab
    // vielen Dutzend wartenden Fotos gehören sie in einen eigenen Speicher.
    // `failed`: vom Server schon abgelehnt, nur aufheben, bis der Fahrer entscheidet.
    async addRequest({ url, method, data, headers, photo, failed }) {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        return this.db.add(STORE_NAME, {
            url,
            method,
            data,
            headers: headers || {},
            ...(photo && { photo }),
            userId: currentOwner(),
            timestamp: Date.now(),
            synced: failed ? SYNC_FAILED : SYNC_PENDING,
            ...(failed && { failedAt: Date.now(), failedReason: failed.reason, failedMessage: failed.message }),
        });
    }

    async getPending() {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        const all = (await this.db.getAllFromIndex(STORE_NAME, 'by_synced', SYNC_PENDING)).filter(ownedByCurrent);
        // Einfügereihenfolge (autoIncrement-ID), nicht Uhrzeit: eine nachgehende Geräteuhr darf nichts umsortieren.
        return all.sort((a, b) => a.id - b.id);
    }

    // Für die Anzeige: offene Einträge und solche, die erst nach dieser
    // Serverantwort angekommen sind. Die Antwort kann bis zu 24 h alt sein
    // (Service Worker), etwa wenn das Netz direkt nach dem Senden wegbricht.
    // Beide Zeiten stammen vom Server, die Geräteuhr spielt keine Rolle.
    async getUnanswered(answeredAt) {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        const all = await this.db.getAll(STORE_NAME);
        return all.filter((entry) => ownedByCurrent(entry)
            && (entry.synced === SYNC_PENDING || (entry.synced === SYNC_DONE && entry.sentAt >= answeredAt)));
    }

    async markSynced(id, sentAt) {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        const entry = await this.db.get(STORE_NAME, id);
        if (!entry) return;
        entry.synced = SYNC_DONE;
        entry.syncedAt = Date.now();
        entry.sentAt = sentAt;
        delete entry.photo;
        await this.db.put(STORE_NAME, entry);
    }

    async removeSynced() {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        const oneHourAgo = Date.now() - 60 * 60 * 1000;
        const synced = await this.db.getAllFromIndex(STORE_NAME, 'by_synced', SYNC_DONE);
        const tx = this.db.transaction(STORE_NAME, 'readwrite');
        for (const entry of synced) {
            if (entry.syncedAt && entry.syncedAt < oneHourAgo) {
                await tx.store.delete(entry.id);
            }
        }
        await tx.done;
    }

    async getCount() {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        return (await this.getPending()).length;
    }

    async markFailed(id, reason, message = null) {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        const entry = await this.db.get(STORE_NAME, id);
        if (!entry) return;
        entry.synced = SYNC_FAILED;
        entry.failedAt = Date.now();
        entry.failedReason = reason;
        entry.failedMessage = message;
        await this.db.put(STORE_NAME, entry);
    }

    async getFailed() {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        const all = (await this.db.getAllFromIndex(STORE_NAME, 'by_synced', SYNC_FAILED)).filter(ownedByCurrent);
        // Einfügereihenfolge (autoIncrement-ID), nicht Uhrzeit: eine nachgehende Geräteuhr darf nichts umsortieren.
        return all.sort((a, b) => a.id - b.id);
    }

    async failedCount() {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        return (await this.getFailed()).length;
    }

    /** Verwirft einen nicht übertragenen Eintrag endgültig; nur auf Wunsch des Fahrers. */
    async discardFailed(id) {
        if ((await this.getFailed()).some((entry) => entry.id === id)) await this.db.delete(STORE_NAME, id);
    }

    /** @returns {Promise<number>} how many entries went back into the queue */
    async retryFailed() {
        if (!this.db) throw new Error('SyncQueue not initialized — call init() first');
        const failed = await this.getFailed();
        const tx = this.db.transaction(STORE_NAME, 'readwrite');

        for (const entry of failed) {
            entry.synced = SYNC_PENDING;
            entry.retryCount = 0;
            delete entry.failedAt;
            delete entry.failedReason;
            delete entry.failedMessage;
            await tx.store.put(entry);
        }

        await tx.done;

        return failed.length;
    }
}
