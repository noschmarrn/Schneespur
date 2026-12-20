// Was die Fahreransicht zeigt: letzte Serverantwort (driver.job.active) plus
// die Einträge der Warteschlange, die der Server noch nicht kannte.
// Reines Modul ohne DOM — getestet in tests/js/driver-state.test.mjs.

function actionOf(url) {
    try {
        const { pathname } = new URL(url, 'http://localhost');
        return /^\/driver\/((?:shift|break|job)\/(?:start|end))$/.exec(pathname)?.[1] ?? null;
    } catch {
        return null;
    }
}

function viewOf(shift, pause, job) {
    const state = !shift ? 'idle' : job ? 'job_active' : pause ? 'on_break' : 'shift_active';
    return {
        state,
        shift: shift ?? null,
        break: state === 'on_break' ? pause : null,
        job: state === 'job_active' ? job : null,
    };
}

// Wie JobLifecycleService::endJob(): ID vor Kennung; ohne beides ist der laufende Einsatz gemeint.
function namesJob(data, job) {
    if (data.job_id) return String(data.job_id) === String(job.id);
    if (data.client_ref) return data.client_ref === job.client_ref;
    return true;
}

function apply(view, action, entry, server) {
    const at = new Date(entry.timestamp).toISOString();
    const data = entry.data ?? {};
    const { state, shift, job } = view;

    switch (action) {
        case 'shift/start':
            return viewOf({ id: null, started_at: at, last_break_ended_at: null });
        case 'shift/end':
            // Mit laufendem Einsatz lehnt der Server ab.
            return job ? view : viewOf();
        case 'break/start':
            return state === 'shift_active' ? viewOf(shift, { id: null, started_at: at }) : view;
        case 'break/end':
            return viewOf({ ...shift, last_break_ended_at: at });
        case 'job/start': {
            if (!shift) return view;
            const known = server?.job?.client_ref && server.job.client_ref === data.client_ref ? server.job : null;
            return viewOf(view.break ? { ...shift, last_break_ended_at: at } : shift, null, known ?? {
                id: null,
                client_ref: data.client_ref || null,
                object_id: Number(data.customer_object_id),
                type: data.type,
                vehicle_id: data.vehicle_id ? Number(data.vehicle_id) : null,
                started_at: at,
            });
        }
        case 'job/end':
            return namesJob(data, job) ? viewOf(shift) : view;
    }
}

/** Führt die Aktion nur in den Zustand, der schon angezeigt wird? */
export function isRepeat(current, path) {
    const { state } = current;
    switch (actionOf(path)) {
        case 'shift/start': return state !== 'idle';
        case 'shift/end': return state === 'idle';
        case 'break/start': return state === 'on_break';
        case 'break/end': return state !== 'on_break';
        case 'job/start': return state === 'job_active';
        case 'job/end': return state !== 'job_active';
        default: return false;
    }
}

/**
 * Der Server darf weiter sein als ein Eintrag (gesendet, Antwort verloren):
 * Wiederholungen ändern nichts.
 */
export function deriveState(server, entries) {
    let view = viewOf(server?.shift, server?.break, server?.job);
    for (const entry of entries) {
        const action = actionOf(entry.url);
        if (action && !isRepeat(view, entry.url)) view = apply(view, action, entry, server);
    }
    return view;
}

/** Seit wann ohne Pause gearbeitet wird; jede Pausenlänge zählt. */
export function workingSince(view) {
    return view.shift?.last_break_ended_at ?? view.shift?.started_at ?? null;
}

export function reminderDue(view, minutes, nowMs) {
    if (!(minutes > 0) || (view.state !== 'shift_active' && view.state !== 'job_active')) return false;
    return nowMs - Date.parse(workingSince(view)) >= minutes * 60_000;
}

// randomUUID() gibt es nur über https — ein Betrieb im eigenen Netz hat vielleicht keins.
export function newClientRef(cryptoApi = globalThis.crypto) {
    if (cryptoApi.randomUUID) return cryptoApi.randomUUID();
    return Array.from(cryptoApi.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}
