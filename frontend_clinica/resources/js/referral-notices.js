export function setupReferralNotices(header) {
    if (!header) return;

    const bell = header.querySelector('details');
    const toggle = bell.querySelector('summary');
    const counter = header.querySelector('[data-referral-count]');
    const toast = header.querySelector('[data-referral-toast]');
    const signInLinks = document.querySelectorAll('[data-referral-sign-in]');
    const bodies = [...document.querySelectorAll('[data-referral-body]')];
    const statuses = [...document.querySelectorAll('[data-referral-status]')];
    const baseline = JSON.parse(header.dataset.referralBaseline ?? 'null');
    let knownIds = baseline === null ? null : new Set(baseline);
    let unauthorized = false;
    let toastTimer;

    const setStatus = (message) => {
        for (const status of statuses) {
            if (status.textContent !== message) status.textContent = message;
            status.hidden = !message;
        }
    };

    const render = (total, html) => {
        counter.textContent = total ?? '';
        counter.hidden = total === null;
        counter.toggleAttribute('data-has-pending', total > 0);
        toggle.setAttribute('aria-label', total === null ? 'Avisos de derivación' : `Avisos de derivación, ${total} pendientes`);

        for (const body of bodies) {
            if (body.innerHTML.trim() === html.trim()) continue;

            const focused = body.contains(document.activeElement) ? document.activeElement : null;
            const href = focused?.getAttribute('href');
            body.innerHTML = html;
            if (focused) {
                const replacement = [...body.querySelectorAll('a')].find((link) => link.getAttribute('href') === href);
                (replacement ?? document.getElementById(body.dataset.referralFocus))?.focus({ preventScroll: true });
            }
        }
    };

    const announce = (count) => {
        window.clearTimeout(toastTimer);
        toast.textContent = count === 1 ? 'Llegó una nueva derivación.' : `Llegaron ${count} nuevas derivaciones.`;
        toastTimer = window.setTimeout(() => { toast.textContent = ''; }, 6000);
    };

    document.addEventListener('click', (event) => {
        if (bell.open && !bell.contains(event.target)) bell.open = false;
    });
    bell.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !bell.open) return;
        bell.open = false;
        toggle.focus();
    });

    return async () => {
        if (unauthorized) return;
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 12000);

        try {
            const response = await fetch(header.dataset.referralNotices, {
                credentials: 'same-origin', cache: 'no-store', redirect: 'manual',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, signal: controller.signal,
            });
            const expired = response.type === 'opaqueredirect' || response.status === 401;
            if (expired || response.status === 403) {
                unauthorized = true;
                window.clearTimeout(toastTimer);
                toast.textContent = '';
                knownIds = null;
                delete header.dataset.referralBaseline;
                render(null, '');
                setStatus(expired ? 'Tu sesión terminó. Inicia sesión para consultar los avisos.' : 'Tu cuenta no tiene acceso a los avisos de derivación.');
                signInLinks.forEach((link) => { link.hidden = !expired; });
                return;
            }
            if (!response.ok) throw new Error('Avisos no disponibles');

            const { pendingIds, html } = await response.json();
            if (!Array.isArray(pendingIds) || typeof html !== 'string') throw new Error('Respuesta de avisos inválida');
            if (document.hidden) return;

            const newCount = knownIds === null ? 0 : pendingIds.filter((id) => !knownIds.has(id)).length;
            knownIds = new Set(pendingIds);
            render(knownIds.size, html);
            setStatus('');
            if (newCount > 0) announce(newCount);
        } catch {
            setStatus(knownIds === null
                ? 'No se pudieron cargar los avisos. Se volverá a intentar.'
                : 'No se pudieron actualizar los avisos. Se muestran los últimos datos consultados.');
        } finally {
            window.clearTimeout(timeout);
        }
    };
}
