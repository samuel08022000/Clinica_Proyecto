import { setupQueueTracking } from './queue-tracking';
import { setupReferralNotices } from './referral-notices';

if (!window.__clinicalLiveInitialized) {
window.__clinicalLiveInitialized = true;
const refreshQueue = setupQueueTracking();
const liveContent = document.querySelector('[data-clinical-live-content]');
const refreshNotices = setupReferralNotices(document.querySelector('[data-referral-notices]'));
const noticeSources = [refreshNotices].filter(Boolean);

if (liveContent || noticeSources.length || refreshQueue) {
    let busy = false;
    let refreshOnResume = false;
    const canRefresh = () => !document.hidden
        && liveContent
        && !document.querySelector('dialog[open]')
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
                document.dispatchEvent(new CustomEvent('clinical-content-updated'));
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
    const refresh = () => runRefresh(true);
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
