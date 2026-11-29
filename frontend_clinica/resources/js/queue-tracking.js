// One shared source for clinical-live.js; never creates a polling timer.
export function setupQueueTracking() {
    if (window.__queueTrackingSource) return window.__queueTrackingSource;
    const roots = () => [...document.querySelectorAll('[data-queue-stream]')];
    if (!roots().length && !document.querySelector('[data-queue-page]')) return null;
    const now = () => performance.now();
    const states = new WeakMap();
    let expired = false;
    const notify = (root, message) => {
        const note = root.querySelector('[data-queue-notice]');
        if (note && note.textContent !== message) note.textContent = message;
        if (note) note.hidden = !message;
    };
    const stale = (root, message = 'La información puede estar desactualizada. Se conserva la última captura.') => {
        const state = states.get(root);
        if (state) state.stale = true;
        root.dataset.queueStale = 'true';
        const freshness = root.querySelector('[data-queue-freshness]');
        if (freshness) freshness.textContent = 'Información desactualizada';
        notify(root, message);
    };
    const expire = () => {
        if (expired) return;
        expired = true;
        window.__clinicalSessionExpired = true;
        roots().forEach((root) => {
            const content = root.querySelector('[data-queue-content]');
            if (content) content.hidden = true;
            const link = root.querySelector('[data-queue-login]');
            if (link) link.hidden = false;
            stale(root, 'Tu sesión o acceso a estos datos dejó de estar disponible. Inicia sesión nuevamente.');
        });
        document.querySelectorAll('[data-clinical-live-content], [data-queue-sensitive]').forEach((node) => { node.hidden = true; });
        const message = document.createElement('p');
        message.setAttribute('role', 'alert');
        message.className = 'queue-session-expired';
        const link = document.createElement('a');
        link.href = '/login';
        link.textContent = 'Tu sesión expiró. Inicia sesión nuevamente.';
        message.append(link);
        document.body.append(message);
        document.dispatchEvent(new Event('clinical-session-expired'));
    };
    const render = (root, html, meta, receivedAt) => {
        const content = root.querySelector('[data-queue-content]');
        if (!content) return;
        if (content.contains(document.activeElement)) {
            stale(root, 'Hay una actualización pendiente mientras revisas esta sección.');
            states.set(root, { ...(states.get(root) ?? {}), stale: true, pending: { html, meta, receivedAt } });
            return;
        }
        const previousState = root.querySelector('[data-queue-observed-state]')?.dataset.queueObservedState;
        const parsed = new DOMParser().parseFromString(html, 'text/html');
        parsed.querySelectorAll('script, iframe, object').forEach((node) => node.remove());
        content.replaceChildren(...parsed.body.childNodes);
        content.hidden = false;
        const capture = Date.parse(meta.captured_at);
        const server = Date.parse(meta.server_time ?? meta.captured_at);
        states.set(root, { receivedAt, capture, server, stale: false, expires: Date.parse(meta.session_expires_at), ttl: Number(meta.stale_after_seconds ?? 20) });
        root.dataset.queueStale = 'false';
        notify(root, '');
        root.querySelectorAll('[data-queue-counter]').forEach((node) => { node.dataset.queueBase = node.dataset.queueCounter; });
        const visibleState = root.querySelector('[data-queue-observed-state]')?.dataset.queueObservedState;
        if (previousState && visibleState && previousState !== visibleState) notify(root, 'Estado actualizado: ' + visibleState + '.');
        const code = root.dataset.queueAppointment;
        if (code && visibleState) {
            document.querySelectorAll('[data-appointment-state]').forEach((node) => {
                if (node.dataset.appointmentState === code) node.textContent = visibleState;
            });
            document.querySelectorAll('[data-queue-confirmed-only]').forEach((node) => {
                if (node.dataset.queueConfirmedOnly === code) node.hidden = visibleState !== 'Confirmada';
            });
        }
    };
    const updateFilters = (root, data) => {
        const form = root.querySelector('[data-queue-filters]');
        if (!form || form.dataset.clinicalDirty) return;
        const url = new URL(root.dataset.queueEndpoint, window.location.href);
        for (const [selector, entries, param] of [
            ['[data-queue-doctor]', (data.doctors ?? []).map((d) => [d.doctor,d.name]), 'medico'],
            ['[data-queue-specialty]', Object.entries(data.specialties ?? {}), 'especialidad']
        ]) {
            const select = form.querySelector(selector);
            if (!select) continue;
            for (const [value, label] of entries) {
                if ([...select.options].some((o) => o.value === value)) continue;
                const option = document.createElement('option'); option.value=value;option.textContent=label;select.append(option);
            }
            const selected=url.searchParams.get(param);
            if (selected !== null) select.value=selected;
        }
    };
    const tick = () => {
        if (expired || document.hidden) return;
        const at = now();
        roots().forEach((root) => {
            const state = states.get(root);
            if (!state || !Number.isFinite(state.receivedAt)) return;
            const serverNow = state.server + Math.max(0, at - state.receivedAt);
            if (Number.isFinite(state.expires) && serverNow >= state.expires) { expire(); return; }
            const age = Math.max(0, (serverNow - state.capture) / 1000);
            if (age > state.ttl) { stale(root); return; }
            if (state.stale) return;
            const freshness = root.querySelector('[data-queue-freshness]');
            if (freshness) freshness.textContent = 'Actualizado hace ' + Math.floor(age) + ' s';
            root.querySelectorAll('[data-queue-counter]').forEach((node) => {
                const base = Number(node.dataset.queueBase);
                if (!Number.isFinite(base)) return;
                const seconds = Math.floor(Math.max(0, base + age));
                node.textContent = Math.floor(seconds / 60) + ' min ' + String(seconds % 60).padStart(2, '0') + ' s';
            });
        });
    };
    const refresh = async () => {
        if (expired || document.hidden) return;
        const groups = new Map();
        for (const root of roots()) {
            const endpoint = root.dataset.queueEndpoint;
            if (!endpoint) continue;
            if (!groups.has(endpoint)) groups.set(endpoint, []);
            groups.get(endpoint).push(root);
        }
        for (const [endpoint, group] of groups) {
            if (expired || document.hidden) return;
            const url = new URL(endpoint, window.location.href);
            if (url.origin !== new URL(window.location.href).origin) continue;
            const codes = [...new Set(group.map((r) => r.dataset.queueAppointment).filter(Boolean))];
            codes.forEach((code) => url.searchParams.append('citas[]', code));
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 12000);
            try {
                const response = await fetch(url.toString(), { credentials: 'same-origin', cache: 'no-store', redirect: 'manual',
                    headers: { Accept: 'application/json' }, signal: controller.signal });
                if (response.type === 'opaqueredirect' || response.redirected || [301,302,401,403,404,419].includes(response.status)) { expire(); return; }
                if (!response.ok) { group.forEach((root) => stale(root)); continue; }
                const payload = await response.json();
                const receivedAt = now();
                if (document.hidden || expired) continue;
                if (!payload.meta || !payload.fragments || !Number.isFinite(Date.parse(payload.meta.captured_at))) {
                    group.forEach((root) => stale(root)); continue;
                }
                for (const root of group) {
                    if (!root.dataset.queueAppointment) updateFilters(root, payload.data ?? {});
                    const html = payload.fragments[root.dataset.queueKey];
                    if (typeof html === 'string') render(root, html, payload.meta, receivedAt);
                    else stale(root, 'La captura no contiene información suficiente de esta cita.');
                }
                tick();
            } catch { group.forEach((root) => stale(root)); }
            finally { window.clearTimeout(timeout); }
        }
    };
    document.addEventListener('submit', (event) => {
        const form=event.target.closest?.('[data-queue-filters]');
        if (!form) return;
        event.preventDefault();
        const root=form.closest('[data-queue-stream]');
        const url=new URL(root.dataset.queueEndpoint, window.location.href);
        for (const name of ['medico','especialidad']) {const value=form.elements.namedItem(name)?.value; if(value)url.searchParams.set(name,value);else url.searchParams.delete(name);}
        root.dataset.queueEndpoint=url.toString();delete form.dataset.clinicalDirty;
        document.dispatchEvent(new Event('clinical-refresh-request'));
    });
    document.addEventListener('focusout', () => {
        Promise.resolve().then(() => roots().forEach((root) => {
            const state = states.get(root);
            if (state?.pending && !root.querySelector('[data-queue-content]')?.contains(document.activeElement)) {
                const { html, meta, receivedAt } = state.pending;
                render(root, html, meta, receivedAt);
                tick();
            }
        }));
    });
    // Visual clock only; all requests belong to the eight-second coordinator.
    window.setInterval(tick, 1000);
    window.addEventListener('offline', () => roots().forEach((root) => stale(root)));
    window.__queueTrackingSource = refresh;
    return refresh;
}
