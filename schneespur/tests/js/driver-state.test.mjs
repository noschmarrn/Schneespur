import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    deriveState, formFields, isRepeat, learnClock, mayReload, newClientRef, pageIsStale, queuedPhotos, reminderDue, submitRoute,
} from '../../resources/js/services/driver-state.js';

const T0 = Date.parse('2026-12-20T06:00:00Z');
const MIN = 60_000;
const at = (min) => new Date(T0 + min * MIN).toISOString();
const entry = (path, min, data = {}) => ({ url: `https://x.test${path}`, method: 'POST', data, timestamp: T0 + min * MIN });

const start = (ref, min, extra = {}) =>
    entry('/driver/job/start', min, { customer_object_id: '7', type: 'raumen', vehicle_id: '', client_ref: ref, ...extra });
const server = (over = {}) => ({
    shift: { id: 1, started_at: at(0), last_break_ended_at: null }, break: null, job: null, break_reminder_minutes: 0, ...over,
});
const serverJob = (ref = 'a') => ({ id: 5, client_ref: ref, object_id: 7, customer_name: 'Aldi', started_at: at(10) });

test('empty queue shows the server state', () => {
    assert.equal(deriveState(null, []).state, 'idle');
    assert.equal(deriveState({ shift: null, break: null, job: null }, []).state, 'idle');
    assert.equal(deriveState(server(), []).state, 'shift_active');
    assert.equal(deriveState(server({ break: { id: 3, started_at: at(5) } }), []).state, 'on_break');
    const view = deriveState(server({ job: serverJob() }), []);
    assert.equal(view.state, 'job_active');
    assert.equal(view.job.id, 5);
});

test('shift, job and break taken offline end in on_break at the pressed time', () => {
    const view = deriveState(null, [
        entry('/driver/shift/start', 0),
        start('a', 10),
        entry('/driver/job/end', 40, { client_ref: 'a' }),
        entry('/driver/break/start', 45),
    ]);
    assert.equal(view.state, 'on_break');
    assert.equal(view.break.started_at, at(45));
    assert.equal(view.shift.started_at, at(0));
    assert.equal(view.job, null);
});

test('an offline job carries the form data', () => {
    const view = deriveState(server(), [start('a', 10, { vehicle_id: '3' })]);
    assert.equal(view.state, 'job_active');
    assert.deepEqual(view.job, { id: null, client_ref: 'a', object_id: 7, type: 'raumen', vehicle_id: 3, started_at: at(10) });
});

test('a job started during a break ends the break', () => {
    const view = deriveState(server({ break: { id: 3, started_at: at(5) } }), [start('a', 20)]);
    assert.equal(view.state, 'job_active');
    assert.equal(view.break, null);
    assert.equal(view.shift.last_break_ended_at, at(20));
});

test('resuming work ends the break and does not touch the server answer', () => {
    const answer = server({ break: { id: 3, started_at: at(5) } });
    const view = deriveState(answer, [entry('/driver/break/end', 25)]);
    assert.equal(view.state, 'shift_active');
    assert.equal(view.shift.last_break_ended_at, at(25));
    assert.equal(answer.shift.last_break_ended_at, null);
    assert.equal(answer.break.id, 3);
});

test('ending the shift leads to idle, also from a break', () => {
    assert.equal(deriveState(server(), [entry('/driver/shift/end', 60)]).state, 'idle');
    const view = deriveState(server({ break: { id: 3, started_at: at(5) } }), [entry('/driver/shift/end', 60)]);
    assert.deepEqual([view.state, view.shift, view.break], ['idle', null, null]);
});

test('a server that is already ahead of the queue does not double anything', () => {
    const ahead = server({ job: serverJob('a') });
    assert.equal(deriveState(ahead, [start('a', 10)]).job.id, 5);
    assert.equal(deriveState(ahead, [entry('/driver/shift/start', 0), start('a', 10)]).job.id, 5);
    assert.equal(deriveState(ahead, [start('a', 10), entry('/driver/job/end', 40, { client_ref: 'a' })]).state, 'shift_active');
    // Einsatz A ist beim Server schon beendet, B läuft: das alte Ende trifft B nicht.
    const view = deriveState(server({ job: serverJob('b') }), [entry('/driver/job/end', 9, { client_ref: 'a' }), start('b', 10)]);
    assert.equal(view.job.id, 5);
});

test('a replayed shift change keeps the job the server knows', () => {
    const view = deriveState(server({ job: serverJob('a') }), [
        start('a', 10), entry('/driver/job/end', 20, { job_id: '5' }), start('a', 10),
    ]);
    assert.equal(view.job.id, 5);
});

test('the end names its job by id or reference, without either it ends the running one', () => {
    const running = server({ job: serverJob('a') });
    assert.equal(deriveState(running, [entry('/driver/job/end', 40, { job_id: '5', client_ref: '' })]).state, 'shift_active');
    assert.equal(deriveState(running, [entry('/driver/job/end', 40, { job_id: '4' })]).state, 'job_active');
    assert.equal(deriveState(running, [entry('/driver/job/end', 40, { client_ref: 'z' })]).state, 'job_active');
    assert.equal(deriveState(running, [entry('/driver/job/end', 40)]).state, 'shift_active');
});

test('entries the server will refuse change nothing', () => {
    assert.equal(deriveState(null, [start('a', 10)]).state, 'idle');
    assert.equal(deriveState(null, [entry('/driver/break/start', 10)]).state, 'idle');
    const running = server({ job: serverJob('a') });
    assert.equal(deriveState(running, [entry('/driver/break/start', 20)]).state, 'job_active');
    assert.equal(deriveState(running, [entry('/driver/shift/end', 20)]).state, 'job_active');
});

test('entries of other urls are ignored', () => {
    const view = deriveState(server(), [
        entry('/driver/lager/consumption/5', 10), entry('/driver/job/manual', 11), { url: 'not a url', timestamp: T0 }, { timestamp: T0 },
    ]);
    assert.equal(view.state, 'shift_active');
});

test('isRepeat: second tap yes, next step no', () => {
    const idle = deriveState(null, []);
    const active = deriveState(server(), []);
    const onBreak = deriveState(server({ break: { id: 3, started_at: at(5) } }), []);
    const job = deriveState(server({ job: serverJob() }), []);

    assert.equal(isRepeat(onBreak, '/driver/break/start'), true);
    assert.equal(isRepeat(onBreak, '/driver/break/end'), false);
    assert.equal(isRepeat(active, '/driver/break/end'), true);
    assert.equal(isRepeat(active, '/driver/break/start'), false);
    assert.equal(isRepeat(active, '/driver/shift/start'), true);
    assert.equal(isRepeat(idle, '/driver/shift/start'), false);
    assert.equal(isRepeat(idle, '/driver/shift/end'), true);
    assert.equal(isRepeat(onBreak, '/driver/shift/end'), false);
    assert.equal(isRepeat(job, '/driver/job/start'), true);
    assert.equal(isRepeat(onBreak, '/driver/job/start'), false);
    assert.equal(isRepeat(active, '/driver/job/end'), true);
    assert.equal(isRepeat(job, 'https://x.test/driver/job/end'), false);
    assert.equal(isRepeat(idle, '/driver/other'), false);
});

test('reminderDue counts from shift start or the last break end', () => {
    const now = (min) => T0 + min * MIN;
    const working = deriveState(server(), []);
    assert.equal(reminderDue(working, 345, now(345)), true);
    assert.equal(reminderDue(working, 345, now(344)), false);
    assert.equal(reminderDue(working, 0, now(600)), false);
    assert.equal(reminderDue(working, undefined, now(600)), false);
    assert.equal(reminderDue(deriveState(server({ job: serverJob() }), []), 345, now(400)), true);

    const rested = deriveState(server({ shift: { id: 1, started_at: at(0), last_break_ended_at: at(390) } }), []);
    assert.equal(reminderDue(rested, 345, now(400)), false);
    assert.equal(reminderDue(deriveState(server({ break: { id: 3, started_at: at(5) } }), []), 345, now(400)), false);
    assert.equal(reminderDue(deriveState(null, []), 345, now(400)), false);
});

test('newClientRef works without randomUUID (plain http)', () => {
    const only = { getRandomValues: (a) => globalThis.crypto.getRandomValues(a) };
    const a = newClientRef(only);
    assert.match(a, /^[0-9a-f]{32}$/);
    assert.notEqual(a, newClientRef(only));
    assert.ok(newClientRef().length <= 64);
});

const HOUR = 60 * MIN;
// Seite um T0 gerendert und geladen; die Geräteuhr geht zwei Stunden falsch.
const DEVICE = T0 - 2 * HOUR;
const age = (over) => pageIsStale({
    answeredAt: T0 + MIN, previousAt: 0, renderedAt: T0, loadedAt: DEVICE, now: DEVICE + MIN, sessionMs: 2 * HOUR, ...over,
});

test('a page that was open all along is not stale, not even after a sleep', () => {
    assert.equal(age(), false);
    assert.equal(age({ answeredAt: T0 + HOUR, previousAt: T0 + MIN, now: DEVICE + HOUR }), false);
});

test('a page from the cache is stale', () => {
    // Vor 50 Minuten gerendert, gerade erst geladen.
    assert.equal(age({ answeredAt: T0 + 50 * MIN, now: DEVICE + 1000 }), true);
});

test('after a gap longer than the session the token is gone', () => {
    assert.equal(age({ answeredAt: T0 + 3 * HOUR, previousAt: T0 + MIN, now: DEVICE + 3 * HOUR }), true);
    // Regelmäßig abgefragt bleibt die Sitzung am Leben.
    assert.equal(age({ answeredAt: T0 + 3 * HOUR, previousAt: T0 + 3 * HOUR - MIN, now: DEVICE + 3 * HOUR }), false);
});

test('an unusable date makes nothing stale', () => {
    assert.equal(age({ answeredAt: NaN }), false);
});

test('submitRoute: pending entries first, a stale page needs a fresh token', () => {
    assert.equal(submitRoute({ online: true, stale: false, pending: 0 }), 'native');
    assert.equal(submitRoute({ online: true, stale: true, pending: 0 }), 'refresh');
    assert.equal(submitRoute({ online: true, stale: false, pending: 1 }), 'queue');
    assert.equal(submitRoute({ online: false, stale: true, pending: 0 }), 'queue');
});

test('mayReload: only a stale page nobody is working on', () => {
    const free = { online: true, stale: true, pending: 0, busy: false, touched: false, lastReloadAt: 0, now: T0 };
    assert.equal(mayReload(free), true);
    for (const blocked of [{ online: false }, { stale: false }, { pending: 1 }, { busy: true }, { touched: true }]) {
        assert.equal(mayReload({ ...free, ...blocked }), false, JSON.stringify(blocked));
    }
});

test('learnClock takes the offset only from a live answer', () => {
    const none = { answeredAt: 0, offset: 0 };
    const live = learnClock(none, T0, DEVICE, true);
    assert.deepEqual(live, { answeredAt: T0, offset: 2 * HOUR });
    // Dieselbe Antwort eine Stunde später: sie kam aus dem Speicher.
    assert.equal(learnClock(live, T0, DEVICE + HOUR, true), live);
    assert.equal(learnClock(live, T0 + MIN, DEVICE + HOUR, false), live);
    assert.equal(learnClock(live, NaN, DEVICE, true), live);
});

test('queue entries are shown in server time', () => {
    const view = deriveState(server(), [entry('/driver/break/start', 10)], 3 * MIN);
    assert.equal(view.break.started_at, at(13));
});

test('formFields keeps repeated fields and otherwise the last value, like PHP', () => {
    assert.deepEqual(formFields([['a', '1'], ['tags[]', 'x'], ['tags[]', 'y'], ['one[]', 'z'], ['box', '0'], ['box', '1'], ['l[0][t][]', 'q'], ['l[0][n]', '5']]), {
        a: '1', tags: ['x', 'y'], one: ['z'], box: '1', 'l[0][t]': ['q'], 'l[0][n]': '5',
    });
});

test('mayReload: no second automatic reload within five minutes', () => {
    const free = { online: true, stale: true, pending: 0, busy: false, touched: false };
    assert.equal(mayReload({ ...free, lastReloadAt: T0, now: T0 + 4 * MIN }), false);
    assert.equal(mayReload({ ...free, lastReloadAt: T0, now: T0 + 5 * MIN }), true);
    // Geräteuhr zurückgestellt: nicht auf Stunden sperren.
    assert.equal(mayReload({ ...free, lastReloadAt: T0, now: T0 - HOUR }), true);
    // Speicher gesperrt: ohne Gedächtnis lieber gar nicht.
    assert.equal(mayReload({ ...free, lastReloadAt: null, now: T0 }), false);
});

test('formFields: x and x[] in one form, the later one wins like in PHP', () => {
    assert.deepEqual(formFields([['x', '1'], ['x[]', '2'], ['x[]', '3']]), { x: ['2', '3'] });
    assert.deepEqual(formFields([['x[]', '2'], ['x', '1']]), { x: '1' });
});

// Antworten ohne server_time (vor 1.4.0 gespeichert) sagen nichts über Alter und Uhr.
test('a missing server time neither makes stale nor moves the clock', () => {
    const known = { answeredAt: T0, offset: 5 };
    assert.equal(age({ answeredAt: undefined }), false);
    assert.equal(learnClock(known, undefined, DEVICE, true), known);
});

test('queued photos belong to their job and disappear once the server lists them', () => {
    const photo = (ref, data) => ({ url: '/driver/job/photo', data: { photo_ref: ref, ...data } });
    const entries = [
        start('a', 1), photo('p1', { client_ref: 'a' }), photo('p2', { job_id: 5 }), photo('p3', { client_ref: 'b' }), photo('p4', { job_id: 6 }),
    ];
    const refs = (job) => queuedPhotos(entries, job).map((e) => e.data.photo_ref);

    assert.deepEqual(refs({ id: null, client_ref: 'a' }), ['p1']);
    assert.deepEqual(refs({ id: 5, client_ref: 'a', photos: [] }), ['p1', 'p2']);
    assert.deepEqual(refs({ id: 5, client_ref: 'a', photos: [{ client_ref: 'p1' }, { client_ref: null }] }), ['p2']);
    assert.deepEqual(refs(null), []);
});

test('photos change nothing about the shown state', () => {
    const photo = { url: '/driver/job/photo', data: { photo_ref: 'p', client_ref: 'a' }, timestamp: T0 + 2 * MIN };
    const base = server();
    assert.deepEqual(deriveState(base, [start('a', 1), photo]), deriveState(base, [start('a', 1)]));
});
