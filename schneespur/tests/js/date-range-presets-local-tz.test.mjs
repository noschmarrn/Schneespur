// Eigene Datei, weil die Zone vor der ersten Date-Benutzung des Prozesses
// feststehen muß (node --test startet je Datei einen Prozeß). Die
// Schwesterdatei pinnt UTC — und konnte deshalb nie sehen, daß fmt() über
// toISOString() in Berlin kurz nach Mitternacht das Datum von gestern lieferte.
process.env.TZ = 'Europe/Berlin';

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const blade = readFileSync(
    fileURLToPath(new URL('../../resources/views/components/date-range-presets.blade.php', import.meta.url)),
    'utf8'
);
const script = blade.match(/<script>([\s\S]*?)<\/script>/);
assert.ok(script, 'Die Komponente hat keinen <script>-Block mehr');
(0, eval)(script[1]);

function at(iso, fn) {
    const Real = globalThis.Date;
    class Fixed extends Real {
        constructor(...args) {
            super(...(args.length === 0 ? [iso] : args));
        }
        static now() {
            return new Real(iso).getTime();
        }
    }
    globalThis.Date = Fixed;
    try {
        return fn();
    } finally {
        globalThis.Date = Real;
    }
}

function press(button, iso, ...extra) {
    const written = {};
    globalThis.document = {
        getElementById: (id) => ({
            set value(v) {
                written[id] = v;
            },
            closest: () => null,
        }),
    };
    const component = globalThis.datePresets('from', 'to', false, 1, ...extra);
    at(iso, () => component[button]());
    return written;
}

test('Heute ist kurz nach Mitternacht das lokale Datum', () => {
    // 23:30 UTC = 00:30 in Berlin am Folgetag.
    assert.deepEqual(press('today', '2026-11-26T23:30:00Z'), { from: '2026-11-27', to: '2026-11-27' });
});

test('Letzter Monat beginnt am Ersten, nicht am Vortag', () => {
    assert.deepEqual(press('lastMonth', '2026-12-10T10:00:00Z'), { from: '2026-11-01', to: '2026-11-30' });
});

test('Die Saison kommt aus den Argumenten', () => {
    assert.deepEqual(
        press('currentSeason', '2026-12-10T10:00:00Z', '2026-11-01', '2027-03-31'),
        { from: '2026-11-01', to: '2026-12-10' }
    );
});

test('Nach der Saison endet der Zeitraum am Saisonende', () => {
    assert.deepEqual(
        press('currentSeason', '2026-05-01T10:00:00Z', '2025-11-01', '2026-03-31'),
        { from: '2025-11-01', to: '2026-03-31' }
    );
});
