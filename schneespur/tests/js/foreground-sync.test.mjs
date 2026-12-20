import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { ForegroundSync } from '../../resources/js/services/foreground-sync.js';
import { SyncQueue } from '../../resources/js/services/sync-queue.js';
import { installLogoutCacheClear } from '../../resources/js/services/logout-cache.js';

// foreground-sync.js reaches for window/document/navigator/fetch directly,
// not just IndexedDB. Plain Node has none of them (and no DOMParser), so we
// stub the minimum surface it touches. The CSRF refresh fetches /driver as
// HTML; the DOMParser stub pulls the meta token out with a regex.
function htmlWithToken(token) {
    return `<html><head><meta name="csrf-token" content="${token}"></head></html>`;
}

function fetchStub(response) {
    const calls = [];
    globalThis.fetch = async (url, init) => {
        calls.push({ url, init });
        return response;
    };
    return calls;
}

function htmlResponse(html, { ok = true, status = 200 } = {}) {
    return { ok, status, text: async () => html };
}

function installDomStubs() {
    // Node 21+ ships its own read-only `navigator` global (there is no
    // setter on globalThis for it), so the online flag is set on the
    // existing object rather than replacing it wholesale.
    globalThis.navigator.onLine = true;
    globalThis.DOMParser = class {
        parseFromString(html) {
            const meta = (name) => new RegExp(`<meta name="${name}" content="([^"]*)"`).exec(html);
            return {
                querySelector: (sel) => {
                    const m = meta(/meta\[name="([^"]+)"\]/.exec(sel)?.[1] ?? '');
                    return m ? { getAttribute: () => m[1] } : null;
                },
            };
        }
    };
    globalThis.document = {
        addEventListener() {},
        removeEventListener() {},
        querySelector: (sel) =>
            sel === 'meta[name="csrf-token"]'
                ? { getAttribute: () => 'stale-page-token', setAttribute() {} }
                : null,
    };
    globalThis.window = {
        addEventListener() {},
        removeEventListener() {},
        dispatchEvent() {},
        axios: null,
    };
    fetchStub(htmlResponse(htmlWithToken('test-csrf-token')));
}

function axiosStub(requestHandler) {
    const fn = (config) => requestHandler(config);
    return fn;
}

// Each test gets a fresh IndexedDB and fresh window/document/navigator
// stubs — otherwise one test's queued entries or dispatched-event spies
// leak into the next.
beforeEach(() => {
    globalThis.indexedDB = new IDBFactory();
    installDomStubs();
});

test('an entry that fails MAX_RETRIES times ends up in getFailed(), not deleted', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/x', method: 'POST', data: {} });

    globalThis.window.axios = axiosStub(() => Promise.reject(new Error('network down')));

    // MAX_RETRIES is 3 inside foreground-sync.js; three failed runs push the
    // entry over the edge on the third.
    await fs.flush();
    await fs.flush();
    await fs.flush();

    const failed = await fs.queue.getFailed();
    assert.equal(failed.length, 1);
    assert.equal(failed[0].failedReason, 'max_retries');
    assert.equal((await fs.queue.getPending()).length, 0);
});

test('sync:complete carries the stored failed count', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();

    // An entry already failed in an earlier run...
    const failedId = await fs.queue.addRequest({ url: '/old', method: 'POST', data: {} });
    await fs.queue.markFailed(failedId, 'max_retries');

    // ...and a fresh entry that will succeed in this run.
    await fs.queue.addRequest({ url: '/new', method: 'POST', data: {} });

    globalThis.window.axios = axiosStub(() => Promise.resolve({ status: 200 }));

    let captured = null;
    globalThis.window.dispatchEvent = (event) => {
        if (event.type === 'sync:complete') captured = event.detail;
    };

    await fs.flush();

    assert.ok(captured, 'sync:complete was not dispatched');
    assert.equal(captured.synced, 1);
    assert.equal(captured.failedStored, 1);
});

// This is the fix for the display bug: a page reload creates a brand-new
// ForegroundSync/SyncQueue instance with no flush() having run yet. The
// connectivity badge must still be able to show a previously stored failed
// entry, which means reading it must not depend on a sync ever happening.
test('a fresh page load reflects a stored failed entry without running a sync', async () => {
    const first = new ForegroundSync();
    await first.queue.init();
    await first.queue.addRequest({ url: '/x', method: 'POST', data: {} });

    globalThis.window.axios = axiosStub(() => Promise.reject(new Error('network down')));
    await first.flush();
    await first.flush();
    await first.flush();

    assert.equal(await first.queue.failedCount(), 1);

    // Second "page load": an independent instance opens the same
    // IndexedDB. No flush() runs on it — this is exactly what the
    // connectivity indicator does on init(): read the persisted count
    // straight from the queue.
    const second = new SyncQueue();
    await second.init();

    assert.equal(await second.failedCount(), 1);
});

// Offline erfaßte Aktionen müssen den Zeitpunkt des Antippens mitbringen —
// sonst stempelt der Server die Zeit, zu der das Handy wieder Netz hatte.
test('replayed requests carry the time they were queued as client_occurred_at', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: { notes: 'Glatt' } });
    const [entry] = await fs.queue.getPending();

    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config); return Promise.resolve({ status: 200 }); });
    await fs.flush();

    assert.equal(sent.length, 1);
    assert.equal(sent[0].data.client_occurred_at, entry.timestamp);
    assert.equal(sent[0].data.notes, 'Glatt');
});

test('an explicit client_occurred_at is not overwritten', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/x', method: 'POST', data: { client_occurred_at: 1764147600000 } });

    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config); return Promise.resolve({ status: 200 }); });
    await fs.flush();

    assert.equal(sent[0].data.client_occurred_at, 1764147600000);
});

// Vorfall 2026-11: Sitzung abgelaufen, die Warteschlange schickte das alte
// `_token` aus dem Formular mit — Laravel prüft es vor dem Header → 419.
test('replay drops the stale _token and sends the token freshly fetched from /driver', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({
        url: '/driver/job/end',
        method: 'POST',
        data: { _token: 'old-session-token', notes: 'Glatt' },
        headers: { 'X-CSRF-TOKEN': 'old-session-token' },
    });

    const calls = fetchStub(htmlResponse(htmlWithToken('fresh-token')));
    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config); return Promise.resolve({ status: 200 }); });
    await fs.flush();

    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/driver');
    assert.equal(calls[0].init.redirect, 'manual');
    assert.equal(sent.length, 1);
    assert.equal('_token' in sent[0].data, false);
    assert.equal(sent[0].data.notes, 'Glatt');
    assert.equal(sent[0].headers['X-CSRF-TOKEN'], 'fresh-token');
});

for (const [name, response] of [
    ['a redirect (e.g. to /login)', { ok: false, status: 0, text: async () => htmlWithToken('login-token') }],
    ['a non-OK response', htmlResponse(htmlWithToken('x'), { ok: false, status: 500 })],
    ['a page without csrf meta', htmlResponse('<html></html>')],
]) {
    test(`csrf refresh fails on ${name}: nothing is sent, entry stays pending`, async () => {
        const fs = new ForegroundSync();
        await fs.queue.init();
        await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: {} });

        fetchStub(response);
        const sent = [];
        globalThis.window.axios = axiosStub((config) => { sent.push(config); return Promise.resolve({ status: 200 }); });
        let error = null;
        globalThis.window.dispatchEvent = (event) => {
            if (event.type === 'sync:error') error = event.detail;
        };
        await fs.flush();

        assert.equal(sent.length, 0);
        assert.equal(error?.reason, 'csrf_refresh_failed');
        assert.equal((await fs.queue.getPending()).length, 1);
    });
}

// Audit 2026-11: auf einem geteilten Gerät darf ein Eintrag von Fahrer A nie
// unter der Sitzung von Fahrer B nachgesendet werden.
function asDriver(id) {
    const base = globalThis.document.querySelector;
    globalThis.document.querySelector = (sel) =>
        sel === 'meta[name="driver-id"]' ? { getAttribute: () => String(id) } : base(sel);
}

test('entries of another driver are not replayed, own entries are', async () => {
    asDriver(1);
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: { notes: 'A' } });

    globalThis.document.querySelector = (sel) =>
        sel === 'meta[name="csrf-token"]' ? { getAttribute: () => 'x', setAttribute() {} } : null;
    asDriver(2);
    await fs.queue.addRequest({ url: '/driver/shift/end', method: 'POST', data: { notes: 'B' } });
    fetchStub(htmlResponse('<html><head><meta name="csrf-token" content="t"><meta name="driver-id" content="2"></head></html>'));

    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config); return Promise.resolve({ status: 200 }); });
    await fs.flush();

    assert.deepEqual(sent.map((c) => c.url), ['/driver/shift/end']);
    assert.equal(await fs.queue.failedCount(), 0);
});

test('legacy entries without an owner go to the first driver who opens the app after the update', async () => {
    const legacy = new SyncQueue();
    await legacy.init();
    await legacy.db.add('pending_requests', { url: '/driver/job/end', method: 'POST', data: {}, headers: {}, timestamp: Date.now(), synced: 0 });

    asDriver(7);
    fetchStub(htmlResponse('<html><head><meta name="csrf-token" content="t"><meta name="driver-id" content="7"></head></html>'));
    const fs = new ForegroundSync();
    await fs.queue.init();

    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config); return Promise.resolve({ status: 200 }); });
    await fs.flush();

    assert.deepEqual(sent.map((c) => c.url), ['/driver/job/end']);
});

test('a stale tab of driver A does not replay A entries under the server session of driver B', async () => {
    asDriver(1);
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: { notes: 'A' } });

    fetchStub(htmlResponse('<html><head><meta name="csrf-token" content="token-of-B"><meta name="driver-id" content="2"></head></html>'));
    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config); return Promise.resolve({ status: 200 }); });
    await fs.flush();

    assert.equal(sent.length, 0);
    assert.equal(await fs.queue.getCount(), 1);
});

// Ohne diesen Grund sähe der Fahrer den Rest der Schicht nur „wird übertragen“.
test('a redirected csrf refresh asks to sign in; the entry is sent by the first run after that', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: {} });
    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config.url); return Promise.resolve({ status: 200 }); });
    const events = [];
    globalThis.window.dispatchEvent = (event) => events.push([event.type, event.detail.reason]);

    fetchStub({ ok: false, status: 0, type: 'opaqueredirect', text: async () => '' });
    await fs.flush();
    assert.deepEqual(events.at(-1), ['sync:error', 'signed_out']);
    assert.equal(await fs.queue.getCount(), 1);

    fetchStub(htmlResponse(htmlWithToken('after-login')));
    await fs.flush();
    assert.deepEqual(events.at(-1), ['sync:complete', undefined]);
    assert.deepEqual(sent, ['/driver/job/end']);
    fs.destroy();
});

test('a network failure during the csrf refresh does not ask to sign in', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: {} });
    globalThis.fetch = async () => { throw new TypeError('Failed to fetch'); };
    let reason = null;
    globalThis.window.dispatchEvent = (event) => { if (event.type === 'sync:error') reason = event.detail.reason; };
    await fs.flush();
    fs.destroy();

    assert.equal(reason, 'csrf_refresh_failed');
});

// Sonst bliebe `syncing` stehen und das getippte Einsatzende ginge nie hinaus.
test('a hanging csrf refresh is given up after 15 seconds and the queue runs again later', async (t) => {
    const limit = new AbortController();
    const timeout = t.mock.method(AbortSignal, 'timeout', () => limit.signal);
    let signal;
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: {} });
    globalThis.fetch = (url, init) => new Promise((resolve, reject) => {
        signal = init.signal;
        limit.signal.addEventListener('abort', () => reject(limit.signal.reason));
        limit.abort();
    });
    await fs.flush();

    // Erst hier prüfen: Fehler innerhalb von fetch fängt flush() ab.
    assert.deepEqual(timeout.mock.calls.map((call) => call.arguments), [[15_000]]);
    assert.equal(signal, limit.signal);
    assert.equal(fs.syncing, false);
    assert.equal((await fs.queue.getPending()).length, 1);
    fs.destroy();
});

// Anmelden räumt die Seiten weg, nicht die Warteschlange. Die Anmeldeseite hat keine driver-id.
test('signing in again clears the page cache but keeps the queue of the same driver', async () => {
    asDriver(7);
    const before = new SyncQueue();
    await before.init();
    await before.addRequest({ url: '/driver/job/end', method: 'POST', data: {} });

    let submitListener;
    const deleted = [];
    let submitted = 0;
    installLogoutCacheClear(
        { addEventListener: (type, fn) => { submitListener = fn; } },
        { delete: async (name) => { deleted.push(name); return true; } },
    );
    await submitListener({
        target: { method: 'post', action: 'https://x.test/login', dataset: {}, submit: () => { submitted++; } },
        preventDefault() {},
    });
    assert.deepEqual([deleted, submitted], [['driver-pages-cache'], 1]);

    const after = new SyncQueue();
    await after.init();
    assert.deepEqual((await after.getPending()).map((e) => e.url), ['/driver/job/end']);
});

test('a csrf refresh that is redirected (session gone) clears the cached driver pages', async () => {
    const deleted = [];
    globalThis.caches = { delete: async (name) => { deleted.push(name); return true; } };
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: {} });

    fetchStub({ ok: false, status: 0, type: 'opaqueredirect', text: async () => '' });
    globalThis.window.axios = axiosStub(() => Promise.resolve({ status: 200 }));
    await fs.flush();

    assert.deepEqual(deleted, ['driver-pages-cache']);
    delete globalThis.caches;
});

// 1.4.0: ein vorübergehender Fehler hält die Warteschlange an, sonst liefen
// spätere Einträge (z. B. Einsatzende) vor dem früheren (Einsatzstart) ein.
function httpError(status) {
    return Object.assign(new Error('http ' + status), { response: { status } });
}

async function queueThree(fs) {
    await fs.queue.init();
    for (const url of ['/a', '/b', '/c']) {
        await fs.queue.addRequest({ url, method: 'POST', data: {} });
    }
}

for (const [name, failure] of [
    ['no response', () => new Error('network down')],
    ['419', () => httpError(419)],
    ['503', () => httpError(503)],
    ['another 4xx', () => httpError(404)],
]) {
    test(`temporary failure (${name}) stops the flush, later entries are not sent`, async () => {
        const fs = new ForegroundSync();
        await queueThree(fs);
        const sent = [];
        globalThis.window.axios = axiosStub((config) => { sent.push(config.url); return Promise.reject(failure()); });
        await fs.flush();

        assert.deepEqual(sent, ['/a']);
        const pending = await fs.queue.getPending();
        assert.deepEqual(pending.map((e) => e.url), ['/a', '/b', '/c']);
        assert.equal(pending[0].retryCount, 1);
        assert.equal(fs.syncing, false);
    });
}

test('third failed attempt marks the entry failed and continues with the next one', async () => {
    const fs = new ForegroundSync();
    await queueThree(fs);
    const sent = [];
    globalThis.window.axios = axiosStub((config) => {
        sent.push(config.url);
        return config.url === '/a' ? Promise.reject(httpError(503)) : Promise.resolve({ status: 200 });
    });
    await fs.flush();
    await fs.flush();
    assert.deepEqual(sent, ['/a', '/a']);
    await fs.flush();

    assert.deepEqual(sent, ['/a', '/a', '/a', '/b', '/c']);
    const failed = await fs.queue.getFailed();
    assert.deepEqual(failed.map((e) => [e.url, e.failedReason]), [['/a', 'max_retries']]);
    assert.equal(await fs.queue.getCount(), 0);
});

test('422 marks the entry rejected at once and continues with the next one', async () => {
    const fs = new ForegroundSync();
    await queueThree(fs);
    const sent = [];
    globalThis.window.axios = axiosStub((config) => {
        sent.push(config.url);
        return config.url === '/a' ? Promise.reject(httpError(422)) : Promise.resolve({ status: 200 });
    });
    const errors = [];
    globalThis.window.dispatchEvent = (event) => { if (event.type === 'sync:error') errors.push(event.detail); };
    await fs.flush();

    assert.deepEqual(sent, ['/a', '/b', '/c']);
    const failed = await fs.queue.getFailed();
    assert.deepEqual(failed.map((e) => [e.url, e.failedReason]), [['/a', 'rejected']]);
    assert.equal(errors[0].reason, 'rejected');
});

test('all entries succeed: sent in the order they were queued, original time kept on resend', async () => {
    const fs = new ForegroundSync();
    await queueThree(fs);
    const [first] = await fs.queue.getPending();
    const sent = [];
    let failOnce = true;
    globalThis.window.axios = axiosStub((config) => {
        sent.push(config);
        if (failOnce) { failOnce = false; return Promise.reject(new Error('timeout')); }
        return Promise.resolve({ status: 200 });
    });
    await fs.flush();
    await fs.flush();

    assert.deepEqual(sent.map((c) => c.url), ['/a', '/a', '/b', '/c']);
    assert.equal(sent[1].data.client_occurred_at, first.timestamp);
});

test('getPending returns insertion order even if the clock went backwards', async () => {
    const q = new SyncQueue();
    await q.init();
    const realNow = Date.now;
    Date.now = () => 2000;
    await q.addRequest({ url: '/first', method: 'POST', data: {} });
    Date.now = () => 1000;
    await q.addRequest({ url: '/second', method: 'POST', data: {} });
    Date.now = realNow;

    assert.deepEqual((await q.getPending()).map((e) => e.url), ['/first', '/second']);
});

test('syncing is released when IndexedDB throws', async () => {
    const fs = new ForegroundSync();
    await queueThree(fs);
    globalThis.window.axios = axiosStub(() => Promise.resolve({ status: 200 }));
    fs.queue.removeSynced = async () => { throw new Error('idb'); };
    await fs.flush();
    assert.equal(fs.syncing, false);
});

test('markSynced failing after a successful send neither counts an attempt nor marks failed', async () => {
    const fs = new ForegroundSync();
    await queueThree(fs);
    globalThis.window.axios = axiosStub(() => Promise.resolve({ status: 200 }));
    fs.queue.markSynced = async () => { throw new Error('idb'); };
    await fs.flush();
    fs.destroy();

    const pending = await fs.queue.getPending();
    assert.equal(pending.length, 3);
    assert.equal(pending[0].retryCount, undefined);
    assert.equal(await fs.queue.failedCount(), 0);
});

test('markFailed throwing ends the flush cleanly', async () => {
    const fs = new ForegroundSync();
    await queueThree(fs);
    globalThis.window.axios = axiosStub(() => Promise.reject(httpError(422)));
    fs.queue.markFailed = async () => { throw new Error('idb'); };
    await fs.flush();
    fs.destroy();
    assert.equal(fs.syncing, false);
});

test('a flush requested during a running flush runs once more afterwards', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/a', method: 'POST', data: {} });
    const sent = [];
    let first = true;
    globalThis.window.axios = axiosStub(async (config) => {
        sent.push(config.url);
        if (first) {
            first = false;
            await fs.queue.addRequest({ url: '/b', method: 'POST', data: {} });
            await fs.flush();
        }
        return { status: 200 };
    });
    await fs.flush();
    assert.deepEqual(sent, ['/a', '/b']);
});

test('no extra run after a stop at a temporary error', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/a', method: 'POST', data: {} });
    const sent = [];
    globalThis.window.axios = axiosStub(async (config) => {
        sent.push(config.url);
        await fs.flush();
        return Promise.reject(httpError(503));
    });
    await fs.flush();
    fs.destroy();
    assert.deepEqual(sent, ['/a']);
});

// fake-indexeddb braucht das echte setTimeout; deshalb nur die Aufrufe aus
// foreground-sync.js abfangen (mock.timers würde die Datenbank anhalten).
function captureTimers(t) {
    const timers = [];
    const realSet = globalThis.setTimeout;
    const realClear = globalThis.clearTimeout;
    const isOurs = (fn) => /this\.flush\(\)/.test(String(fn));
    globalThis.setTimeout = (fn, ms, ...rest) => {
        if (!isOurs(fn)) return realSet(fn, ms, ...rest);
        const timer = { fn, ms, cleared: false };
        timers.push(timer);
        return timer;
    };
    globalThis.clearTimeout = (h) => {
        if (h && typeof h === 'object' && 'cleared' in h) h.cleared = true;
        else realClear(h);
    };
    t.after(() => { globalThis.setTimeout = realSet; globalThis.clearTimeout = realClear; });
    return timers;
}

test('a stop schedules one timer: 1 min after the first failure, 5 min after the second, any flush clears it', async (t) => {
    const timers = captureTimers(t);
    const fs = new ForegroundSync();
    await queueThree(fs);
    const sent = [];
    globalThis.window.axios = axiosStub((config) => { sent.push(config.url); return Promise.reject(httpError(503)); });

    await fs.flush();
    assert.deepEqual(sent, ['/a']);
    assert.deepEqual(timers.map((x) => x.ms), [60_000]);

    await timers[0].fn(); // Timer löst aus
    assert.deepEqual(sent, ['/a', '/a']);
    assert.deepEqual(timers.map((x) => x.ms), [60_000, 300_000]);
    assert.equal(timers[1].cleared, false);

    await fs.flush(); // ein manueller Lauf löscht den wartenden Timer
    assert.equal(timers[1].cleared, true);
    assert.deepEqual(sent.slice(2), ['/a', '/b']); // dritter Fehlversuch: markFailed, weiter mit /b, das nun selbst anhält
    fs.destroy();
});

test('a failed csrf refresh schedules a retry after 5 minutes; destroy clears the timer', async (t) => {
    const timers = captureTimers(t);
    const fs = new ForegroundSync();
    await queueThree(fs);
    fetchStub(htmlResponse('', { ok: false, status: 500 }));
    await fs.flush();
    assert.deepEqual(timers.map((x) => x.ms), [300_000]);

    fs.destroy();
    assert.equal(timers[0].cleared, true);
});

test('a sent entry remembers the server time of its answer', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    const id = await fs.queue.addRequest({ url: '/x', method: 'POST', data: {} });
    globalThis.window.axios = axiosStub(() => Promise.resolve({ status: 200, headers: { date: 'Sun, 20 Dec 2026 06:00:00 GMT' } }));

    await fs.flush();

    assert.equal((await fs.queue.db.get('pending_requests', id)).sentAt, Date.parse('2026-12-20T06:00:00Z'));
});

const PHOTO = '/driver/job/photo';
const addPhoto = (queue, ref) => queue.addRequest({
    url: PHOTO,
    method: 'POST',
    data: { client_ref: 'job-1', photo_ref: ref, client_occurred_at: 123 },
    photo: { bytes: new TextEncoder().encode(ref).buffer, type: 'image/jpeg', name: 'a.jpg' },
});

test('a queued photo is sent as a file after the job start, with its reference and the time it was taken', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await fs.queue.addRequest({ url: '/driver/job/start', method: 'POST', data: {} });
    await addPhoto(fs.queue, 'p1');
    const sent = [];
    globalThis.window.axios = axiosStub(async (config) => { sent.push(config); return { status: 201, data: { id: 9 } }; });
    await fs.flush();
    await fs.flush();

    assert.deepEqual(sent.map((c) => c.url), ['/driver/job/start', PHOTO]);
    const form = sent[1].data;
    assert.deepEqual([form.get('client_ref'), form.get('photo_ref'), form.get('client_occurred_at')], ['job-1', 'p1', '123']);
    assert.equal(form.get('photo').type, 'image/jpeg');
    assert.equal(await form.get('photo').text(), 'p1');
});

test('a failing photo holds back further photos but not the end of the job', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await addPhoto(fs.queue, 'p1');
    await addPhoto(fs.queue, 'p2');
    await fs.queue.addRequest({ url: '/driver/job/end', method: 'POST', data: {} });
    const sent = [];
    globalThis.window.axios = axiosStub(async (config) => {
        sent.push(config.url);
        if (config.url === PHOTO) throw new Error('timeout');
        return { status: 200 };
    });
    await fs.flush();

    assert.deepEqual(sent, [PHOTO, '/driver/job/end']);
    assert.deepEqual((await fs.queue.getPending()).map((e) => [e.data.photo_ref, e.retryCount, !!e.photo]), [['p1', 1, true], ['p2', undefined, true]]);
});

test('a followed redirect does not count as a delivered photo', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await addPhoto(fs.queue, 'p1');
    globalThis.window.axios = axiosStub(async () => ({ status: 200, data: '<html>Anmeldung</html>' }));
    await fs.flush();

    assert.ok((await fs.queue.getPending())[0].photo);
});

for (const [status, data, reason, message] of [
    [422, { message: 'Zu spät' }, 'rejected', 'Zu spät'],
    [413, '<html>', 'too_large', null],
]) {
    test(`a photo refused with ${status} stays on the device with the reason`, async () => {
        const fs = new ForegroundSync();
        await fs.queue.init();
        await addPhoto(fs.queue, 'p1');
        globalThis.window.axios = axiosStub(() => Promise.reject(Object.assign(new Error(), { response: { status, data } })));
        await fs.flush();

        const [entry] = await fs.queue.getFailed();
        assert.equal(entry.failedReason, reason);
        assert.equal(entry.failedMessage ?? null, message);
        assert.ok(entry.photo);
    });
}

const END = '/driver/job/end';
const addEnd = (queue) => queue.addRequest({ url: END, method: 'POST', data: {} });
const hang = (config) => new Promise((_, reject) => config.signal.addEventListener('abort', () => reject(new Error('canceled'))));

test('an action queued while a photo fails is sent at once; the photo keeps its one retry timer', async (t) => {
    const timers = captureTimers(t);
    const fs = new ForegroundSync();
    await fs.queue.init();
    await addPhoto(fs.queue, 'p1');
    await addPhoto(fs.queue, 'p2');
    const sent = [];
    globalThis.window.axios = axiosStub(async (config) => {
        sent.push(config.url);
        if (config.url !== PHOTO) return { status: 200 };
        // Antippen, während die Anfrage läuft; sie scheitert, bevor der Abbruch greift.
        await addEnd(fs.queue);
        fs.flush();
        throw Object.assign(new Error('timeout of 120000ms exceeded'), { code: 'ECONNABORTED' });
    });
    await fs.flush();

    assert.deepEqual(sent, [PHOTO, END]);
    assert.deepEqual((await fs.queue.getPending()).map((e) => [e.data.photo_ref, e.retryCount]), [['p1', 1], ['p2', undefined]]);
    assert.deepEqual(timers.filter((x) => !x.cleared).map((x) => x.ms), [60_000]);
    fs.destroy();
});

test('an action queued while a photo hangs interrupts it, goes first, and costs the photo no attempt', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await addPhoto(fs.queue, 'p1');
    await addPhoto(fs.queue, 'p2');
    const sent = [];
    const retries = [];
    globalThis.window.axios = axiosStub(async (config) => {
        sent.push(config.url === PHOTO ? config.data.get('photo_ref') : config.url);
        if (sent.length === 1) {
            setTimeout(async () => { await addEnd(fs.queue); await fs.flush(); }, 0);
            return hang(config);
        }
        retries.push(...(await fs.queue.getPending()).map((e) => e.retryCount));
        return { status: 201, data: { id: 1 } };
    });
    await fs.flush();

    assert.deepEqual(sent, ['p1', END, 'p1', 'p2']);
    assert.ok(retries.every((n) => n === undefined));
    assert.equal(await fs.queue.getCount(), 0);
});

test('an ordinary flush request does not interrupt a photo', async () => {
    const fs = new ForegroundSync();
    await fs.queue.init();
    await addPhoto(fs.queue, 'p1');
    await addEnd(fs.queue);
    const sent = [];
    globalThis.window.axios = axiosStub(async (config) => {
        sent.push(config.url);
        await fs.flush(); // z. B. visibilitychange
        assert.notEqual(config.signal?.aborted, true);
        return { status: 201, data: { id: 1 } };
    });
    await fs.flush();

    // Fotos bleiben vor dem Ende, damit sie in den Nachweis kommen.
    assert.deepEqual(sent, [PHOTO, END]);
});

test('an action already waiting behind a hanging photo goes first after 30 seconds', async (t) => {
    const realSet = globalThis.setTimeout;
    t.after(() => { globalThis.setTimeout = realSet; });
    const budgets = [];
    globalThis.setTimeout = (fn, ms, ...rest) => {
        if (ms !== 30_000) return realSet(fn, ms, ...rest);
        budgets.push(fn);
        return 0;
    };
    const fs = new ForegroundSync();
    await fs.queue.init();
    await addPhoto(fs.queue, 'p1');
    await addEnd(fs.queue);
    const sent = [];
    globalThis.window.axios = axiosStub(async (config) => {
        sent.push(config.url);
        if (sent.length > 1) return { status: 201, data: { id: 1 } };
        realSet(() => budgets[0](), 0);
        return hang(config);
    });
    await fs.flush();

    assert.deepEqual(sent, [PHOTO, END, PHOTO]);
    assert.equal(budgets.length, 1);
});
