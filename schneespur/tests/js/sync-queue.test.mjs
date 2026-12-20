import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';
import { openDB } from 'idb';
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { SyncQueue } from '../../resources/js/services/sync-queue.js';

// Each test gets a fresh IndexedDB — fake-indexeddb otherwise persists the
// store process-wide, leaking one test's entries into the next.
beforeEach(() => {
    globalThis.indexedDB = new IDBFactory();
});

test('getPending returns queued request without throwing', async () => {
    const q = await new SyncQueue().init();
    await q.addRequest({ url: '/x', method: 'POST', data: { a: 1 } });

    const pending = await q.getPending();

    assert.equal(pending.length, 1);
    assert.equal(pending[0].url, '/x');
});

test('markSynced removes entry from pending and count', async () => {
    const q = await new SyncQueue().init();
    const id = await q.addRequest({ url: '/y', method: 'POST', data: {} });

    await q.markSynced(id);

    assert.equal((await q.getPending()).length, 0);
    assert.equal(await q.getCount(), 0);
});

test('markFailed takes an entry out of pending without deleting it', async () => {
    const q = await new SyncQueue().init();
    const id = await q.addRequest({ url: '/x', method: 'POST', data: { a: 1 } });

    await q.markFailed(id, 'max_retries');

    assert.equal((await q.getPending()).length, 0);
    assert.equal(await q.getCount(), 0);

    const failed = await q.getFailed();
    assert.equal(failed.length, 1);
    assert.equal(failed[0].url, '/x');
    assert.equal(failed[0].failedReason, 'max_retries');
});

test('failedCount counts only failed entries', async () => {
    const q = await new SyncQueue().init();
    const failedId = await q.addRequest({ url: '/a', method: 'POST', data: {} });
    await q.addRequest({ url: '/b', method: 'POST', data: {} });

    await q.markFailed(failedId, 'max_retries');

    assert.equal(await q.failedCount(), 1);
    assert.equal(await q.getCount(), 1);
});

test('retryFailed puts entries back in the queue with a clean retry count', async () => {
    const q = await new SyncQueue().init();
    const id = await q.addRequest({ url: '/x', method: 'POST', data: {} });

    const entry = await q.db.get('pending_requests', id);
    entry.retryCount = 3;
    await q.db.put('pending_requests', entry);

    await q.markFailed(id, 'max_retries');
    const moved = await q.retryFailed();

    assert.equal(moved, 1);
    assert.equal(await q.failedCount(), 0);

    const pending = await q.getPending();
    assert.equal(pending.length, 1);
    assert.equal(pending[0].retryCount, 0);
});

// A failed entry must not be swept by the hourly cleanup — that would be the
// deletion this whole change is removing, just an hour later.
test('removeSynced leaves failed entries alone', async () => {
    const q = await new SyncQueue().init();
    const id = await q.addRequest({ url: '/x', method: 'POST', data: {} });

    // markFailed() never sets syncedAt, so without this the one-hour guard
    // in removeSynced() would skip the entry regardless of whether it reads
    // the SYNC_DONE or SYNC_FAILED index — the test would pass for the wrong
    // reason. Backdating syncedAt past the guard forces the pass to come
    // from the index filter (by_synced === SYNC_FAILED), which is the thing
    // this test actually exists to check.
    const entry = await q.db.get('pending_requests', id);
    entry.syncedAt = Date.now() - 2 * 60 * 60 * 1000;
    await q.db.put('pending_requests', entry);

    await q.markFailed(id, 'max_retries');
    await q.removeSynced();

    assert.equal(await q.failedCount(), 1);
});

test('v1→v2 upgrade migrates legacy boolean synced values to numbers', async () => {
    // Seed a v1 database with legacy boolean `synced` values.
    const v1 = await openDB('schneespur_sync', 1, {
        upgrade(db) {
            const store = db.createObjectStore('pending_requests', { keyPath: 'id', autoIncrement: true });
            store.createIndex('by_synced', 'synced');
            store.createIndex('by_timestamp', 'timestamp');
        },
    });
    await v1.add('pending_requests', { url: '/pending', method: 'POST', data: {}, timestamp: 1, synced: false });
    await v1.add('pending_requests', { url: '/done', method: 'POST', data: {}, timestamp: 2, synced: true });
    v1.close();

    // Opening through SyncQueue triggers the v1→v2 migration.
    const q = await new SyncQueue().init();
    const pending = await q.getPending();

    assert.equal(pending.length, 1);
    assert.equal(pending[0].url, '/pending');
    assert.equal(await q.getCount(), 1);
});

// Die zwischengespeicherte Serverantwort kann älter sein als schon gesendete
// Einträge (Netz bricht direkt nach dem Senden weg). Für die Anzeige zählen
// sie deshalb mit, bis eine jüngere Antwort da ist.
test('getUnanswered returns pending entries plus those sent after the server answer', async () => {
    const q = new SyncQueue();
    await q.init();
    const early = await q.addRequest({ url: '/a', method: 'POST', data: {} });
    const late = await q.addRequest({ url: '/b', method: 'POST', data: {} });
    const failed = await q.addRequest({ url: '/c', method: 'POST', data: {} });
    const unknown = await q.addRequest({ url: '/d', method: 'POST', data: {} });
    const open = await q.addRequest({ url: '/e', method: 'POST', data: {} });
    await q.markSynced(early, 1000);
    await q.markSynced(late, 2000);
    await q.markFailed(failed, 'rejected');
    await q.markSynced(unknown);

    assert.deepEqual((await q.getUnanswered(2000)).map((e) => e.id), [late, open]);
    assert.deepEqual((await q.getUnanswered(3000)).map((e) => e.id), [open]);
    assert.deepEqual((await q.getUnanswered(NaN)).map((e) => e.id), [open]);
});

const photo = (text = 'bild') => ({ bytes: new TextEncoder().encode(text).buffer, type: 'image/jpeg', name: 'a.jpg' });

test('a photo survives reopening the queue and leaves the device once it is sent', async () => {
    const q = await new SyncQueue().init();
    const id = await q.addRequest({ url: '/driver/job/photo', method: 'POST', data: { photo_ref: 'p1' }, photo: photo() });

    const [reopened] = await (await new SyncQueue().init()).getPending();
    assert.equal(new TextDecoder().decode(reopened.photo.bytes), 'bild');

    await q.markSynced(id, 1000);
    const [sent] = await q.getUnanswered(1000);
    assert.equal(sent.data.photo_ref, 'p1');
    assert.equal('photo' in sent, false);
});

test('a photo that cannot be stored throws instead of vanishing', async () => {
    const q = await new SyncQueue().init();
    q.db = { add: async () => { throw new DOMException('full', 'QuotaExceededError'); } };
    await assert.rejects(q.addRequest({ url: '/p', method: 'POST', data: {}, photo: photo() }), { name: 'QuotaExceededError' });
});

test('discardFailed removes only failed entries of the signed-in driver', async () => {
    const as = (id) => { globalThis.document = { querySelector: () => ({ getAttribute: () => id }) }; };
    try {
        as('1');
        const q = await new SyncQueue().init();
        const open = await q.addRequest({ url: '/open', method: 'POST', data: {} });
        const failed = await q.addRequest({ url: '/failed', method: 'POST', data: {}, photo: photo() });
        await q.markFailed(failed, 'rejected', 'Zu spät');
        assert.equal((await q.getFailed())[0].failedMessage, 'Zu spät');

        await q.discardFailed(open);
        as('2');
        await q.discardFailed(failed);
        as('1');
        assert.deepEqual((await q.db.getAll('pending_requests')).map((e) => e.id), [open, failed]);

        await q.discardFailed(failed);
        assert.deepEqual((await q.db.getAll('pending_requests')).map((e) => e.id), [open]);
    } finally {
        delete globalThis.document;
    }
});

test('a photo refused on direct upload is stored as failed and never becomes pending', async () => {
    const q = await new SyncQueue().init();
    await q.addRequest({ url: '/p', method: 'POST', data: {}, photo: photo(), failed: { reason: 'rejected', message: 'Grenze' } });

    assert.equal(await q.getCount(), 0);
    const [entry] = await q.getFailed();
    assert.deepEqual([entry.failedReason, entry.failedMessage, !!entry.photo], ['rejected', 'Grenze', true]);

    await q.retryFailed();
    assert.equal(await q.getCount(), 1);
});
