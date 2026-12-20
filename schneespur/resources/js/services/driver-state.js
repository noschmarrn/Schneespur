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

function apply(view, action, entry, server, clockOffset) {
    const at = new Date(entry.timestamp + clockOffset).toISOString();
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

/**
 * Fotos der Warteschlange, die zu diesem Einsatz gehören und noch nicht in
 * der Serverantwort stehen. Ein offline gestarteter Einsatz hat nur die Kennung.
 */
export function queuedPhotos(entries, job) {
    if (!job) return [];
    const onServer = new Set((job.photos ?? []).map((photo) => photo.client_ref));
    return entries.filter(({ data }) => data?.photo_ref && !onServer.has(data.photo_ref)
        && (data.job_id ? data.job_id === job.id : data.client_ref === job.client_ref));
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
 * Wiederholungen ändern nichts. `clockOffset` rechnet die Gerätezeit der
 * Einträge in Serverzeit um.
 */
export function deriveState(server, entries, clockOffset = 0) {
    let view = viewOf(server?.shift, server?.break, server?.job);
    for (const entry of entries) {
        const action = actionOf(entry.url);
        if (action && !isRepeat(view, entry.url)) view = apply(view, action, entry, server, clockOffset);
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

/**
 * Kann das CSRF-Token der Seite veraltet sein? Entweder kam sie aus dem
 * Speicher (seit dem Rendern verging mehr Zeit als seit dem Laden) oder das
 * Gerät schlief länger, als eine Sitzung hält. `now`/`loadedAt` stammen von
 * Date.now(): performance.now() steht still, während das Handy schläft.
 */
export function pageIsStale({ answeredAt, previousAt, renderedAt, loadedAt, now, sessionMs }) {
    return (answeredAt - renderedAt) - (now - loadedAt) > 60_000
        || answeredAt - Math.max(previousAt, renderedAt) > sessionMs;
}

/** native = Formular absenden, refresh = vorher frisches Token holen, queue = Warteschlange. */
export function submitRoute({ online, stale, pending }) {
    // Offene Einträge gehen vor, sonst überholte diese Aktion sie.
    if (!online || pending > 0) return 'queue';
    return stale ? 'refresh' : 'native';
}

const RELOAD_PAUSE_MS = 5 * 60_000;

/**
 * Höchstens ein automatisches Neuladen in fünf Minuten: kommt doch wieder die
 * gespeicherte Seite, drehte sie sich sonst im Kreis. `lastReloadAt` ist null,
 * wenn der Browser sich nichts merken kann.
 */
export function mayReload({ online, stale, pending, busy, touched, lastReloadAt, now }) {
    if (lastReloadAt === null) return false;
    const since = now - lastReloadAt;
    return online && stale && pending === 0 && !busy && !touched && (since < 0 || since >= RELOAD_PAUSE_MS);
}

/**
 * Abstand der Geräteuhr zur Serveruhr. Nur eine neue Antwort sagt etwas
 * darüber; eine gespeicherte trägt die Uhrzeit von damals.
 */
export function learnClock(known, answeredAt, now, online) {
    return online && answeredAt > known.answeredAt ? { answeredAt, offset: answeredAt - now } : known;
}

/** Formularfelder wie PHP sie liest: name[] sammelt, sonst gilt der letzte Wert. */
export function formFields(entries) {
    const data = {};
    for (const [name, value] of entries) {
        if (name.endsWith('[]')) {
            const key = name.slice(0, -2);
            if (!Array.isArray(data[key])) data[key] = [];
            data[key].push(value);
        } else {
            data[name] = value;
        }
    }
    return data;
}
