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
