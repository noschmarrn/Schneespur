import { formatDate, formatTime, parts } from './format.js';

// Wie ShiftBreakPeriodRequest: in der doppelten Stunde gibt es zwei Lesarten,
// in der übersprungenen keine; ein unveränderter Wert behält seinen Zeitpunkt.
const wallClock = (ms) => {
    const { year, month, day, hour, minute } = parts(new Date(ms));

    return Date.parse(`${year}-${month}-${day}T${hour}:${minute}:00Z`);
};

function moments(value, stored) {
    const wall = value ? Date.parse(`${value}:00Z`) : NaN;
    if (Number.isNaN(wall)) return [];

    if (stored && wallClock(Date.parse(stored)) === wall) return [Math.floor(Date.parse(stored) / 60000) * 60000];

    return [wall - 864e5, wall + 864e5]
        .map((near) => wall - (wallClock(near) - near))
        .filter((ms) => wallClock(ms) === wall);
}

/** „12:00–12:30 (0:30)“, leer solange die Eingabe keinen Zeitraum ergibt. */
export function breakPreview(start, end, stored = []) {
    // Verlängern: die Lesart, die die bisherige Pause umfaßt, geht vor.
    const [oldStart, oldEnd] = stored.map((iso) => Math.floor(Date.parse(iso) / 60000) * 60000);
    const extendsOld = ([s, e]) => Number(s <= oldStart && e >= oldEnd);

    const [best] = moments(start, stored[0])
        .flatMap((s) => moments(end, stored[1]).map((e) => [s, e]))
        .filter(([s, e]) => e > s)
        .sort((a, b) => extendsOld(b) - extendsOld(a) || (a[1] - a[0]) - (b[1] - b[0]));
    if (!best) return '';

    const [from, to] = best.map((ms) => new Date(ms));
    const sameDay = formatDate(from) === formatDate(to);
    const text = (date) => (sameDay ? '' : `${formatDate(date)} `) + formatTime(date);
    const minutes = Math.round((to - from) / 60000);

    return `${text(from)}–${text(to)} (${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')})`;
}
