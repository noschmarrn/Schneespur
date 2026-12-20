import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
    DRIVER_CACHE,
    isLogoutForm,
    clearDriverCache,
    clearCacheOnDriverChange,
    storeDriverPages,
} from '../../resources/js/services/logout-cache.js';

// Der Name entsteht in der Workbox-Konfiguration; ein Tippfehler auf einer
// der beiden Seiten ließe den Cache still stehen.
test('cache name matches vite config', () => {
    const vite = readFileSync(fileURLToPath(new URL('../../vite.config.js', import.meta.url)), 'utf8');
    assert.ok(vite.includes(`cacheName: '${DRIVER_CACHE}'`), `vite.config.js kennt '${DRIVER_CACHE}' nicht`);
});

test('is logout form', () => {
    assert.equal(isLogoutForm({ method: 'post', action: 'https://x.test/logout' }), true);
    assert.equal(isLogoutForm({ method: 'POST', action: 'https://x.test/portal/logout' }), true);
    assert.equal(isLogoutForm({ method: 'post', action: 'https://x.test/driver/job/end' }), false);
    assert.equal(isLogoutForm({ method: 'get', action: 'https://x.test/logout' }), false);
    assert.equal(isLogoutForm({ method: 'post', action: 'not a url' }), false);
});

// Audit 2026-11: auch beim Anmelden räumen — sonst sieht der nächste Fahrer
// nach einer abgelaufenen Sitzung offline die Seiten des vorigen.
test('login forms clear the cache too', () => {
    assert.equal(isLogoutForm({ method: 'post', action: 'https://x.test/login' }), true);
    assert.equal(isLogoutForm({ method: 'post', action: 'https://x.test/portal/login' }), true);
    assert.equal(isLogoutForm({ method: 'post', action: 'https://x.test/schema-update/login' }), true);
    assert.equal(isLogoutForm({ method: 'get', action: 'https://x.test/login' }), false);
});

test('clear deletes driver cache', async () => {
    const calls = [];
    await clearDriverCache({ delete: async (name) => { calls.push(name); return true; } });
    assert.deepEqual(calls, ['driver-pages-cache']);
});

test('clear swallows errors', async () => {
    await assert.doesNotReject(clearDriverCache({ delete: async () => { throw new Error('quota'); } }));
});

test('clear without cache api', async () => {
    await assert.doesNotReject(clearDriverCache(undefined));
});

// Natives form.submit() löst kein submit-Ereignis aus — ein Abmelde-Link mit
// onclick="…submit()" ginge am Listener vorbei, der Cache bliebe liegen.
test('no logout link bypasses the submit event', () => {
    for (const file of ['layouts/admin.blade.php', 'layouts/navigation.blade.php', 'layouts/driver.blade.php', 'layouts/portal.blade.php']) {
        const src = readFileSync(fileURLToPath(new URL(`../../resources/views/${file}`, import.meta.url)), 'utf8');
        assert.ok(!src.includes("closest('form').submit()"), `${file} ruft form.submit() statt requestSubmit()`);
    }
});

/** Minimaler Dokument-/Formular-Ersatz für installLogoutCacheClear. */
function fakeDoc() {
    let listener;
    return {
        doc: { addEventListener: (type, fn) => { if (type === 'submit') listener = fn; } },
        fire: (form) => {
            const event = { target: form, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
            const done = listener(event);
            return { event, done };
        },
    };
}

test('a double tap submits the logout only once', async () => {
    const { installLogoutCacheClear } = await import('../../resources/js/services/logout-cache.js');
    const { doc, fire } = fakeDoc();
    const pending = [];
    const cachesApi = { delete: () => new Promise((r) => { pending.push(r); }) };
    installLogoutCacheClear(doc, cachesApi);

    let submits = 0;
    const form = { method: 'post', action: 'https://x.test/logout', dataset: {}, submit: () => { submits++; } };

    const first = fire(form);
    const second = fire(form);
    assert.equal(second.event.defaultPrevented, true, 'Das zweite Antippen muß verworfen werden');

    pending.forEach((r) => r(true));
    await first.done;
    await second.done;
    assert.equal(submits, 1);
});

const pageOf = (id) => ({ querySelector: () => (id === null ? null : { getAttribute: () => id }) });
function fakeStorage(initial = {}) {
    const data = { ...initial };
    return { data, getItem: (k) => data[k] ?? null, setItem: (k, v) => { data[k] = v; } };
}
function countingCaches() {
    const calls = [];
    return { calls, delete: async (name) => { calls.push(name); return true; } };
}

test('a change of driver clears the page cache, the same driver keeps it', async () => {
    const storage = fakeStorage({ 'schneespur-last-driver': '1' });
    const cachesApi = countingCaches();

    await clearCacheOnDriverChange(pageOf('1'), storage, cachesApi);
    assert.deepEqual(cachesApi.calls, []);

    await clearCacheOnDriverChange(pageOf('2'), storage, cachesApi);
    assert.deepEqual(cachesApi.calls, ['driver-pages-cache']);
    assert.equal(storage.data['schneespur-last-driver'], '2');

    await clearCacheOnDriverChange(pageOf('2'), storage, cachesApi);
    assert.equal(cachesApi.calls.length, 1);
});

test('pages of an unknown owner are cleared, a page without driver touches nothing', async () => {
    const cachesApi = countingCaches();
    await clearCacheOnDriverChange(pageOf(null), fakeStorage(), cachesApi);
    assert.deepEqual(cachesApi.calls, []);
    await clearCacheOnDriverChange(pageOf('2'), fakeStorage(), cachesApi);
    assert.equal(cachesApi.calls.length, 1);
});

test('a blocked storage neither throws nor keeps foreign pages', async () => {
    const cachesApi = countingCaches();
    const blocked = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); } };
    await assert.doesNotReject(clearCacheOnDriverChange(pageOf('2'), blocked, cachesApi));
    assert.equal(cachesApi.calls.length, 1);
});

// Erster Besuch und Fahrerwechsel: die Seite selbst lief nicht durch den
// Service Worker bzw. wurde gerade verworfen — ohne Nachladen ginge sie offline nicht auf.
test('missing driver pages are stored, but never a redirect', async () => {
    const store = new Map([['/driver/job/active', 'old']]);
    const cachesApi = { open: async () => ({ match: async (u) => store.get(u), put: async (u, r) => { store.set(u, r); } }) };

    await storeDriverPages(cachesApi, async () => ({ status: 0, type: 'opaqueredirect' }));
    assert.equal(store.has('/driver'), false);

    const ok = { status: 200 };
    await storeDriverPages(cachesApi, async () => ok);
    assert.equal(store.get('/driver'), ok);
    assert.equal(store.get('/driver/job/active'), 'old');

    await assert.doesNotReject(storeDriverPages(cachesApi, async () => { throw new Error('offline'); }));
    await assert.doesNotReject(storeDriverPages(undefined));
});

// Nach einem Update verweist die alte Seite auf ein gelöschtes Bündel und ginge offline nicht auf.
test('a cached driver page without the current assets is replaced, a current one is kept', async () => {
    const page = (hash) => ({ status: 200, text: async () => `<script src="https://x.test/build/assets/app-${hash}.js"></script>` });
    const doc = { querySelectorAll: () => [{ src: 'https://x.test/build/assets/app-new.js' }] };
    const old = page('old');
    const store = new Map([['/driver', old], ['/driver/job/active', { status: 200 }]]);
    const cachesApi = { open: async () => ({ match: async (u) => store.get(u), put: async (u, r) => { store.set(u, r); } }) };
    const fetched = [];
    const answer = (response) => async (url) => { fetched.push(url); return response; };

    await storeDriverPages(cachesApi, answer({ status: 0, type: 'opaqueredirect' }), doc);
    assert.equal(store.get('/driver'), old);

    const fresh = page('new');
    await storeDriverPages(cachesApi, answer(fresh), doc);
    assert.equal(store.get('/driver'), fresh);

    await storeDriverPages(cachesApi, answer(page('newer')), doc);
    assert.equal(store.get('/driver'), fresh);
    assert.deepEqual(fetched, ['/driver', '/driver']);
});

for (const [name, counts, answer, submits, asked] of [
    ['nothing waits: no question', [0, 0], false, 1, 0],
    ['declined: stays signed in, nothing cleared', [1, 2], false, 0, 1],
    ['confirmed: signs out', [1, 2], true, 1, 1],
]) {
    test(`logout with waiting entries — ${name}`, async () => {
        const { installLogoutCacheClear } = await import('../../resources/js/services/logout-cache.js');
        const { doc, fire } = fakeDoc();
        const cachesApi = countingCaches();
        installLogoutCacheClear(doc, cachesApi);
        const questions = [];
        globalThis.window = {
            foregroundSync: { queue: { getCount: async () => counts[0], failedCount: async () => counts[1] } },
            confirm: (text) => { questions.push(text); return answer; },
        };
        let sent = 0;
        const form = { method: 'post', action: 'https://x.test/logout', dataset: { pendingConfirm: 'noch :count' }, submit: () => { sent++; } };
        try {
            await fire(form).done;
        } finally {
            delete globalThis.window;
        }

        assert.equal(sent, submits);
        assert.equal(cachesApi.calls.length, submits);
        assert.deepEqual(questions, asked ? ['noch 3'] : []);
        // Nach „Abbrechen“ muß ein zweiter Versuch möglich sein.
        assert.equal('logoutPending' in form.dataset, submits === 1);
    });
}
