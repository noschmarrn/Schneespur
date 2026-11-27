import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
    DRIVER_CACHE,
    isLogoutForm,
    clearDriverCache,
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
