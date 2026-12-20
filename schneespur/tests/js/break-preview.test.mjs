import { test } from 'node:test';
import assert from 'node:assert/strict';
import { breakPreview } from '../../resources/js/break-preview.js';

const zone = (timeZone, timeFormat = '24h') => {
    globalThis.window = { schneespurFormat: { timeZone, timeFormat, dateFormat: 'dmy_dot' } };
};

test('range and duration in the zone of the operation, not of the device', () => {
    zone('America/Chicago', '12h');
    assert.equal(breakPreview('2026-12-21T12:00', '2026-12-21T12:30'), '12:00 PM–12:30 PM (0:30)');
    assert.equal(breakPreview('2026-12-21T00:00', '2026-12-21T12:00'), '12:00 AM–12:00 PM (12:00)');
});

test('over midnight both days are named', () => {
    zone('Europe/Berlin');
    assert.equal(breakPreview('2026-12-21T23:50', '2026-12-22T00:20'), '21.12.2026 23:50–22.12.2026 00:20 (0:30)');
});

test('clock change: real duration, shortest reading of the double hour', () => {
    zone('Europe/Berlin');
    assert.equal(breakPreview('2026-10-25T01:30', '2026-10-25T03:30'), '01:30–03:30 (3:00)');
    assert.equal(breakPreview('2026-10-25T02:15', '2026-10-25T02:45'), '02:15–02:45 (0:30)');
    assert.equal(breakPreview('2026-10-25T02:50', '2026-10-25T02:10'), '02:50–02:10 (0:20)');
});

test('unchanged field keeps its stored moment', () => {
    zone('Europe/Berlin');
    const stored = ['2026-10-25T00:50:00Z', '2026-10-25T01:10:00Z'];
    assert.equal(breakPreview('2026-10-25T02:50', '2026-10-25T02:55', stored, true), '02:50–02:55 (1:05)');
});

test('only extending prefers the reading that covers the old break', () => {
    zone('Europe/Berlin');
    const stored = ['2026-10-25T00:50:00Z', '2026-10-25T01:50:00Z'];
    assert.equal(breakPreview('2026-10-25T02:50', '2026-10-25T02:55', stored), '02:50–02:55 (0:05)');
});

test('duration is rounded to the nearest minute, seconds of stored moments count', () => {
    zone('Europe/Berlin');
    const stored = ['2026-12-21T11:00:40Z', '2026-12-21T11:30:00Z'];
    assert.equal(breakPreview('2026-12-21T12:00', '2026-12-21T12:30', stored), '12:00–12:30 (0:29)');
    assert.equal(breakPreview('2026-12-21T12:00', '2026-12-21T12:30', ['2026-12-21T11:00:30Z', stored[1]]), '12:00–12:30 (0:30)');
});

test('nothing for empty, reversed or skipped times', () => {
    zone('Europe/Berlin');
    assert.equal(breakPreview('', '2026-12-21T12:30'), '');
    assert.equal(breakPreview('2026-12-21T12:30', '2026-12-21T12:30'), '');
    assert.equal(breakPreview('2026-03-29T02:30', '2026-03-29T04:30'), '');
});
