import { test } from 'node:test';
import assert from 'node:assert/strict';
import { deriveState, isRepeat, newClientRef, reminderDue } from '../../resources/js/services/driver-state.js';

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
