import { setupQueueTracking } from './queue-tracking';
import { setupReferralNotices } from './referral-notices';
import { setupCupoNotices } from './cupo-notices';

if (!window.__clinicalLiveInitialized) {
window.__clinicalLiveInitialized = true;
const refreshQueue = setupQueueTracking();
const liveContent = document.querySelector('[data-clinical-live-content]');
const refreshNotices = setupReferralNotices(document.querySelector('[data-referral-notices]'));
const refreshCupos = setupCupoNotices(document.querySelector('[data-cupos-notices]'));
const noticeSources = [refreshNotices, refreshCupos].filter(Boolean);
const confirmation = document.querySelector('form[data-cupo-deadline]');

const checkDeadline = () => {
    if (!confirmation || Date.now() < Date.parse(confirmation.dataset.cupoDeadline)) return false;
    confirmation.querySelector('[data-cupo-confirm-fields]').disabled = true;
    confirmation.querySelector('[data-cupo-expired]').hidden = false;
    return true;
};
confirmation?.addEventListener('submit', (event) => {
    if (checkDeadline()) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, { capture: true });
checkDeadline();

if (liveContent || noticeSources.length || confirmation || refreshQueue) {
    let busy = false;
    let refreshOnResume = false;
    const canRefresh = () => !document.hidden
        && liveContent
        && !liveContent.contains(document.activeElement)
        && !document.querySelector('form[data-clinical-dirty]');

    const refreshPanel = async () => {
        if (!canRefresh()) return;
        // Preserve complete forms and scanner nodes.
        if (liveContent.querySelector?.('form, video, [data-qr-scanner]')) return;
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 12000);
        try {
            const response = await fetch(window.location.href, {
                credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'text/html', 'X-Clinical-Refresh': '1' },
                signal: controller.signal,
            });
            if (!response.ok || response.redirected) return;
            const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-clinical-live-content]');
            if (next && canRefresh() && next.innerHTML !== liveContent.innerHTML) {
                const streams = [...(liveContent.querySelectorAll?.('[data-queue-stream]') ?? [])];
                if (streams.length) {
                    // Keep queue state, counters and the last capture while the surrounding appointment updates.
                    const replacements = [...next.querySelectorAll('[data-queue-stream]')];
                    for (const stream of streams) {
                        replacements.find((candidate) => candidate.dataset.queueKey === stream.dataset.queueKey
                            && candidate.dataset.queueEndpoint === stream.dataset.queueEndpoint)?.replaceWith(stream);
                    }
                    liveContent.replaceChildren(...next.childNodes);
                } else {
                    liveContent.innerHTML = next.innerHTML;
                }
                const status = document.querySelector('[data-clinical-live-status]');
                if (status) {
                    status.hidden = false;
                    status.textContent = liveContent.dataset.clinicalLiveMessage ?? 'El panel se actualizó con los últimos cambios de tus citas.';
                }
            }
        } catch { /* Mantener la última información si se pierde la conexión. */ }
        finally { window.clearTimeout(timeout); }
    };
    const runRefresh = async (includePanel, resume = false) => {
        if (document.hidden || window.__clinicalSessionExpired) return;
        if (busy) {
            if (resume) refreshOnResume = true;
            return;
        }
        busy = true;
        try {
            for (const source of noticeSources) {
                if (document.hidden) return;
                await source();
            }
            if (includePanel) await refreshPanel();
            if (refreshQueue && !window.__clinicalSessionExpired) await refreshQueue();
        } finally {
            busy = false;
            if (refreshOnResume) {
                refreshOnResume = false;
                if (!document.hidden) void runRefresh(true);
            }
        }
    };
    const refresh = () => {
        checkDeadline();
        return runRefresh(true);
    };
    if (liveContent) {
        const markDirty = (event) => {
            const form = event.target.closest('form');
            if (form) form.dataset.clinicalDirty = 'true';
        };
        document.addEventListener('input', markDirty);
        document.addEventListener('change', markDirty);
    }
    if (noticeSources.length || refreshQueue) {
        const refreshNoticesOnly = () => runRefresh(false);
        window.addEventListener('online', () => runRefresh(true, true));
        window.addEventListener('pageshow', (event) => { if (event.persisted) runRefresh(false, true); });
        refreshNoticesOnly();
    }
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            checkDeadline();
            return runRefresh(true, true);
        }
    });
    document.addEventListener('clinical-refresh-request', () => runRefresh(true, true));
    window.setInterval(refresh, 8000);
    if ('BroadcastChannel' in window) {
        const channel = new window.BroadcastChannel('clinical-updates');
        channel.addEventListener('message', refresh);
    }
}

}
