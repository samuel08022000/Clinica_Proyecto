export function setupCupoNotices(header) {
    if (!header) return;

    const panel = header.querySelector('details');
    const toggle = header.querySelector('summary');
    const count = header.querySelector('[data-cupos-count]');
    const list = header.querySelector('[data-cupos-items]');
    const status = header.querySelector('[data-cupos-status]');
    const toast = header.querySelector('[data-cupos-toast]');
    const signIn = header.querySelector('[data-cupos-sign-in]');
    const label = header.dataset.cuposLabel;
    let known = null;
    let displayed = '';
    let stopped = false;
    let toastTimer;

    function message(text) {
        if (status.textContent !== text) status.textContent = text;
        status.hidden = !text;
    }

    function showRows(rows, total) {
        count.hidden = total === null;
        count.textContent = total ?? '';
        count.toggleAttribute('data-has-pending', total > 0);
        toggle.setAttribute('aria-label', total === null ? label : `${label}, ${total} avisos`);

        const visible = rows.slice(0, 5);
        const signature = JSON.stringify(visible);
        if (signature === displayed) return;
        displayed = signature;
        const focused = list.contains(document.activeElement) ? document.activeElement.getAttribute('href') : null;
        const links = [];
        list.replaceChildren(...visible.map((row) => {
            const item = document.createElement('li');
            const text = document.createElement('span');
            text.textContent = `${row.tipo} · ${row.estado}`;
            const link = document.createElement('a');
            link.href = `${header.dataset.cuposList}/${row.cod_sol}`;
            link.textContent = row.cod_sol;
            link.setAttribute('aria-label', `Ver solicitud ${row.cod_sol}`);
            links.push(link);
            item.append(text, link);
            return item;
        }));
        if (focused) (links.find((link) => link.getAttribute('href') === focused) ?? toggle).focus({ preventScroll: true });
    }

    document.addEventListener('click', (event) => {
        if (panel.open && !panel.contains(event.target)) panel.open = false;
    });
    panel.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && panel.open) {
            panel.open = false;
            toggle.focus();
        }
    });

    return async () => {
        if (stopped) return;
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 12000);
        try {
            const response = await fetch(header.dataset.cuposNotices, {
                credentials: 'same-origin', cache: 'no-store', redirect: 'manual', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const expired = response.type === 'opaqueredirect' || [401, 419].includes(response.status);
            if (expired || response.status === 403) {
                stopped = true;
                known = null;
                window.clearTimeout(toastTimer);
                toast.textContent = '';
                showRows([], null);
                message(expired ? 'Tu sesión terminó. Inicia sesión para consultar los avisos.' : 'Tu cuenta no tiene acceso a estos avisos.');
                signIn.hidden = !expired;
                return;
            }
            if (!response.ok) throw new Error('Avisos no disponibles');
            const { data, meta } = await response.json();
            if (!Array.isArray(data) || !Array.isArray(meta?.claves) || !Number.isInteger(meta.total)
                || data.some((row) => !/^SCP[0-9]+$/.test(row.cod_sol))) throw new Error('Avisos inválidos');
            if (document.hidden) return;

            const arrivals = known === null ? 0 : meta.claves.filter((key) => !known.has(key)).length;
            known = new Set(meta.claves);
            showRows(data, meta.total);
            message(meta.total === 0 ? 'Sin avisos de cupos.' : '');
            if (arrivals > 0) {
                window.clearTimeout(toastTimer);
                toast.textContent = arrivals === 1 ? `${label}: llegó un aviso nuevo.` : `${label}: llegaron ${arrivals} avisos nuevos.`;
                toastTimer = window.setTimeout(() => { toast.textContent = ''; }, 6000);
            }
        } catch {
            message(known === null ? 'No se pudieron cargar los avisos de cupos.' : 'Se muestran los últimos avisos de cupos consultados.');
        } finally {
            window.clearTimeout(timeout);
        }
    };
}
