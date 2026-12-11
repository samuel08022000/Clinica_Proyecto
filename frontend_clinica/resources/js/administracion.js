// Native dialogs preserve focus, trap keyboard navigation and support Escape.
const adminMenu = document.querySelector('#admin-mobile-menu');
const menuButton = document.querySelector('[data-open-admin-menu]');
if (adminMenu && menuButton) {
    menuButton.addEventListener('click', () => {
        adminMenu.showModal();
        menuButton.setAttribute('aria-expanded', 'true');
    });
    adminMenu.addEventListener('close', () => menuButton.setAttribute('aria-expanded', 'false'));
    adminMenu.querySelectorAll('a').forEach((link) => link.addEventListener('click', () => adminMenu.close()));
    window.matchMedia('(min-width: 1101px)').addEventListener('change', (event) => {
        if (event.matches && adminMenu.open) adminMenu.close();
    });
}
document.querySelectorAll('[data-close-dialog]').forEach((button) => {
    button.addEventListener('click', () => button.closest('dialog')?.close());
});

const confirmation = document.querySelector('[data-admin-confirm]');
let pendingForm = null;
let pendingButton = null;
let approvedForm = null;
confirmation?.querySelector('[data-confirm-accept]')?.addEventListener('click', () => {
    const form = pendingForm;
    const button = pendingButton;
    approvedForm = form;
    confirmation.close();
    if (form?.isConnected) form.requestSubmit(button || undefined);
});
confirmation?.addEventListener('close', () => {
    pendingButton?.focus();
    pendingForm = null;
    pendingButton = null;
});

document.querySelectorAll('[data-admin-form]').forEach((form) => {
    if (form.matches('[data-qr-form]')) return;
    form.addEventListener('submit', (event) => {
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        if (!form.checkValidity()) return;
        if (form.dataset.confirm && approvedForm !== form && confirmation?.showModal) {
            event.preventDefault();
            pendingForm = form;
            pendingButton = event.submitter;
            confirmation.querySelector('[data-confirm-message]').textContent = form.dataset.confirm;
            confirmation.showModal();
            return;
        }
        approvedForm = null;
        form.dataset.submitting = 'true';
        form.setAttribute('aria-busy', 'true');
        form.querySelectorAll('button[type="submit"]').forEach((button) => { button.disabled = true; });
        const sending = form.querySelector('[data-admin-sending]');
        if (sending) sending.hidden = false;
    });
});
window.addEventListener('pageshow', () => {
    document.querySelectorAll('[data-admin-form]').forEach((form) => {
        delete form.dataset.submitting;
        form.removeAttribute('aria-busy');
        form.querySelectorAll('button[type="submit"]').forEach((button) => { button.disabled = false; });
        const sending = form.querySelector('[data-admin-sending]');
        if (sending) sending.hidden = true;
    });
});

// Open a closed confirmation section when it contains an error from the server.
document.querySelectorAll('.a-state [aria-invalid="true"]').forEach((field) => {
    field.closest('details').open = true;
});

document.querySelectorAll('[data-error-field]').forEach((link) => {
    link.addEventListener('click', (event) => {
        const name = link.dataset.errorField;
        const field = document.getElementById(name) || document.querySelector(`[name="${CSS.escape(name)}"]`);
        if (!field) return;
        event.preventDefault();
        const details = field.closest('details');
        if (details) details.open = true;
        if (field.tagName === 'FIELDSET') {
            field.querySelector('input')?.focus();
        } else {
            field.focus();
        }
    });
});

// Native navigation cancels older requests and reinitializes the existing manual form handlers.
document.querySelectorAll('[data-agenda-filters]').forEach((form) => {
    window.addEventListener('pageshow', (event) => {
        form.removeAttribute('aria-busy');
        form.querySelectorAll('[name="especialidad"], [name="fecha"]').forEach((field) => { field.disabled = false; });
        if (event.persisted) form.reset();
    });
    form.addEventListener('change', (event) => {
        if (event.target.name === 'medico') {
            form.querySelectorAll('[name="especialidad"], [name="fecha"]').forEach((field) => { field.disabled = true; });
        }
        form.requestSubmit();
    });
    form.addEventListener('submit', () => {
        form.setAttribute('aria-busy', 'true');
        const status = document.getElementById('agenda-filter-status');
        if (status) status.textContent = 'Consultando la agenda del profesional…';
    });
});

// Multi-day schedule selector: presets, live summary, and selection guard.
document.querySelectorAll('[data-day-picker]').forEach((picker) => {
    const checkboxes = [...picker.querySelectorAll('input[type="checkbox"][name="diasSemana[]"]')];
    const presets = [...picker.querySelectorAll('[data-day-preset]')];
    const summary = picker.querySelector('[data-day-summary]');
    const form = picker.closest('form');
    const submitButton = form?.querySelector('[data-day-submit]');

    const getSelected = () => checkboxes.filter((box) => box.checked);

    const syncUI = () => {
        const selected = getSelected();
        const selectedValues = selected.map((box) => box.value).join(',');

        checkboxes.forEach((box) => {
            box.closest('.a-day-chip')?.classList.toggle('is-selected', box.checked);
            if (selected.length > 0) {
                box.removeAttribute('aria-invalid');
            }
        });

        presets.forEach((btn) => {
            const target = btn.dataset.dayPreset ?? '';
            btn.classList.toggle('is-active', target !== '' && target === selectedValues);
        });

        if (summary) {
            if (selected.length === 0) {
                summary.textContent = 'Selecciona al menos un día para aplicar este horario.';
                summary.classList.remove('has-selection');
            } else {
                const names = selected.map((box) => box.dataset.dayName || box.value).join(', ');
                const label = selected.length === 1 ? 'día seleccionado' : 'días seleccionados';
                summary.textContent = `${selected.length} ${label}: ${names}.`;
                summary.classList.add('has-selection');
            }
        }

        if (submitButton) {
            submitButton.textContent = selected.length > 1
                ? `Guardar ${selected.length} horarios`
                : 'Guardar horario';
        }
    };

    presets.forEach((btn) => {
        btn.addEventListener('click', () => {
            const values = (btn.dataset.dayPreset || '').split(',').filter(Boolean);
            checkboxes.forEach((box) => {
                box.checked = values.includes(box.value);
            });
            syncUI();
        });
    });

    checkboxes.forEach((box) => box.addEventListener('change', syncUI));

    form?.addEventListener('submit', (event) => {
        if (getSelected().length === 0) {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (summary) {
                summary.textContent = 'Debes marcar al menos un día de atención antes de guardar.';
                summary.classList.remove('has-selection');
            }
            checkboxes.forEach((box) => box.setAttribute('aria-invalid', 'true'));
            checkboxes[0]?.focus();
        }
    }, true);

    syncUI();
});
