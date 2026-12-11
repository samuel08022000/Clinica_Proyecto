/**
 * Interactividad del Calendario de Secretaría:
 * - Selección instantánea de día en vista mensual (sin recargar página).
 * - Modal accesible (<dialog>) de verificación de paciente y turno.
 * - Confirmación presencial en ventanilla vía POST + CSRF con actualización visual inmediata.
 * - Reconciliación automática de indicadores KPI y difusión vía BroadcastChannel.
 */

const COLOR_CLASSES = [
    'confirmed',
    'waiting',
    'inprogress',
    'done',
    'warning',
    'cancelled',
    'emergency',
];

const escapeCss = (value) => (window.CSS?.escape ? window.CSS.escape(value) : String(value).replace(/["\\]/g, '\\$&'));

const createSvgIcon = (name) => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', 'a-icon');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    if (name === 'check') {
        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('d', 'm5 12.5 4.5 4.5L19 7.5');
        svg.appendChild(path);
    } else if (name === 'clock') {
        const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
        circle.setAttribute('cx', '12');
        circle.setAttribute('cy', '12');
        circle.setAttribute('r', '9');
        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('d', 'M12 6v6l4 2');
        svg.append(circle, path);
    }
    return svg;
};

const createStatusBadge = (state) => {
    const span = document.createElement('span');
    span.className = 'a-badge a-badge--wrap r-status';
    if (['En Espera', 'En Atención', 'Atendida'].includes(state)) {
        span.classList.add('a-badge--positive');
    } else if (['No Asistió', 'Afectada/Pendiente Reprogramación'].includes(state)) {
        span.classList.add('a-badge--warning');
    } else if (state === 'Cancelada') {
        span.classList.add('a-badge--danger', 'r-status--cancelled');
    }
    span.textContent = state;
    return span;
};

const extractShortTime = (isoOrTime) => {
    if (!isoOrTime) return '';
    const match = String(isoOrTime).match(/(\d{2}:\d{2})/);
    return match ? match[1] : '';
};

const setupSecretaryCalendar = () => {
    const root = document.querySelector('[data-secretary-calendar]');
    if (!root || root.dataset.calReady === 'true') {
        return;
    }
    root.dataset.calReady = 'true';

    const payloadScript = root.querySelector('[data-cal-payload]');
    if (!payloadScript) {
        return;
    }

    let state;
    try {
        state = JSON.parse(payloadScript.textContent || '{}');
    } catch {
        return;
    }

    const csrfToken = root.dataset.csrf || '';
    const toast = root.querySelector('[data-cal-toast]');
    const dayPanel = root.querySelector('[data-cal-day-panel]');
    const dayEyebrow = root.querySelector('[data-cal-day-eyebrow]');
    const dayTitle = root.querySelector('[data-cal-day-title]');
    const dayTotal = root.querySelector('[data-cal-day-total]');
    const dayBody = root.querySelector('[data-cal-day-body]');

    const modal = root.querySelector('[data-cal-modal]');
    const modalPatient = modal?.querySelector('[data-cal-modal-patient]');
    const modalCode = modal?.querySelector('[data-cal-modal-code]');
    const modalStatus = modal?.querySelector('[data-cal-modal-status]');
    const modalDate = modal?.querySelector('[data-cal-modal-date]');
    const modalTime = modal?.querySelector('[data-cal-modal-time]');
    const modalDoctor = modal?.querySelector('[data-cal-modal-doctor]');
    const modalSpecialty = modal?.querySelector('[data-cal-modal-specialty]');
    const modalPatientCode = modal?.querySelector('[data-cal-modal-patient-code]');
    const modalChannel = modal?.querySelector('[data-cal-modal-channel]');
    const modalConfirmBox = modal?.querySelector('[data-cal-modal-confirm-box]');
    const modalForm = modal?.querySelector('[data-cal-modal-form]');
    const modalSubmit = modal?.querySelector('[data-cal-modal-submit]');
    const modalFeedback = modal?.querySelector('[data-cal-modal-feedback]');
    const modalDetail = modal?.querySelector('[data-cal-modal-detail]');
    const modalReschedule = modal?.querySelector('[data-cal-modal-reschedule]');

    let activeModalCode = null;
    let toastTimer = null;

    const showToast = (message, tone = 'success') => {
        if (!toast) return;
        toast.textContent = message;
        toast.dataset.tone = tone;
        toast.hidden = false;
        if (toastTimer) window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(() => {
            toast.hidden = true;
        }, 5500);
    };

    const recalculateKpis = () => {
        const list = Object.values(state.appointments || {});
        const counts = {
            total: list.length,
            porConfirmar: 0,
            enEspera: 0,
            enAtencion: 0,
            emergencias: 0,
        };
        for (const apt of list) {
            if (apt.estadoOperativo === 'Confirmada') counts.porConfirmar += 1;
            else if (apt.estadoOperativo === 'En Espera') counts.enEspera += 1;
            else if (apt.estadoOperativo === 'En Atención') counts.enAtencion += 1;
            if (apt.esEmergencia && !['Cancelada', 'Reprogramada'].includes(apt.estadoOperativo)) {
                counts.emergencias += 1;
            }
        }
        for (const [key, value] of Object.entries(counts)) {
            const el = root.querySelector(`[data-cal-kpi="${key}"]`);
            if (el) el.textContent = String(value);
        }
    };

    const buildDayCard = (apt) => {
        const article = document.createElement('article');
        article.className = `r-cal-card r-cal-card--${apt.colorKey}`;
        article.dataset.calCard = apt.codCit;

        const head = document.createElement('div');
        head.className = 'r-cal-card__head';

        const time = document.createElement('span');
        time.className = 'r-cal-card__time';
        time.append(createSvgIcon('clock'), document.createTextNode(apt.horaCorta));

        const statusWrap = document.createElement('span');
        statusWrap.dataset.calCardStatus = '';
        statusWrap.appendChild(createStatusBadge(apt.estadoOperativo));

        head.append(time, statusWrap);

        const patient = document.createElement('div');
        patient.className = 'r-cal-card__patient';
        patient.appendChild(document.createTextNode(apt.nombrePaciente));
        const sub = document.createElement('small');
        sub.textContent = `${apt.codPac} · ${apt.codCit}`;
        patient.appendChild(sub);

        const meta = document.createElement('div');
        meta.className = 'r-cal-card__meta';
        meta.textContent = `${apt.nombreMedico} · ${apt.nombreEspecialidad}`;
        if (apt.esEmergencia) {
            const strong = document.createElement('strong');
            strong.textContent = ' · Emergencia';
            meta.appendChild(strong);
        }

        article.append(head, patient, meta);

        if (apt.checkinRegistrado) {
            const note = document.createElement('p');
            note.className = 'r-cal-card__confirmed-note';
            note.dataset.calCardNote = '';
            note.append(
                createSvgIcon('check'),
                document.createTextNode(`Turno confirmado${apt.horaLlegadaCorta ? ` a las ${apt.horaLlegadaCorta}` : ''}`),
            );
            article.appendChild(note);
        }

        const actions = document.createElement('div');
        actions.className = 'r-cal-card__actions';

        if (apt.puedeConfirmarTurno) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = apt.confirmUrl;
            form.dataset.calConfirmForm = '';
            form.dataset.codCit = apt.codCit;

            const csrf = document.createElement('input');
            csrf.type = 'hidden';
            csrf.name = '_token';
            csrf.value = csrfToken;

            const btn = document.createElement('button');
            btn.type = 'submit';
            btn.className = 'r-cal-confirm-btn';
            const label = document.createElement('span');
            label.textContent = 'Confirmar turno';
            btn.append(createSvgIcon('check'), label);

            form.append(csrf, btn);
            actions.appendChild(form);
        }

        const openBtn = document.createElement('button');
        openBtn.type = 'button';
        openBtn.className = 'r-cal-link-btn';
        openBtn.dataset.calOpen = apt.codCit;
        openBtn.textContent = 'Verificar';

        const detailLink = document.createElement('a');
        detailLink.className = 'r-cal-link-btn';
        detailLink.href = apt.detailUrl;
        detailLink.textContent = 'Detalle';

        actions.append(openBtn, detailLink);
        article.appendChild(actions);

        return article;
    };

    const renderSelectedDay = (dateStr, label) => {
        if (!dayPanel || !dayBody) return;
        state.selectedDate = dateStr;
        root.dataset.selectedDate = dateStr;

        root.querySelectorAll('.r-cal-cell--selected').forEach((cell) => {
            cell.classList.remove('r-cal-cell--selected');
        });
        const targetCell = root.querySelector(`[data-cal-cell="${escapeCss(dateStr)}"]`);
        if (targetCell) {
            targetCell.classList.add('r-cal-cell--selected');
        }

        const codes = state.byDate?.[dateStr] ?? [];
        const items = codes.map((code) => state.appointments?.[code]).filter(Boolean);

        if (dayEyebrow) {
            dayEyebrow.textContent = dateStr === state.todayDate
                ? 'Hoy · Turnos del día'
                : 'Agenda del día seleccionado';
        }
        if (dayTitle && label) {
            dayTitle.textContent = label;
        }
        if (dayTotal) {
            dayTotal.textContent = `${items.length} ${items.length === 1 ? 'cita' : 'citas'}`;
        }

        dayBody.replaceChildren();
        if (items.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'r-cal-empty-day';
            const title = document.createElement('strong');
            title.textContent = 'No hay citas programadas este día';
            const copy = document.createElement('p');
            copy.className = 'a-small';
            copy.textContent = 'Selecciona otra fecha en el calendario o registra una nueva reserva.';
            empty.append(title, copy);
            if (state.reserveUrl) {
                const actionsWrap = document.createElement('div');
                actionsWrap.className = 'r-cal-empty-day__actions';
                const reserveLink = document.createElement('a');
                reserveLink.className = 'a-button a-button--secondary';
                reserveLink.href = state.reserveUrl;
                reserveLink.textContent = 'Nueva reserva';
                actionsWrap.appendChild(reserveLink);
                empty.appendChild(actionsWrap);
            }
            dayBody.appendChild(empty);
        } else {
            for (const apt of items) {
                dayBody.appendChild(buildDayCard(apt));
            }
        }

        try {
            const url = new URL(window.location.href);
            url.searchParams.set('modo', 'calendario');
            url.searchParams.set('dia', dateStr);
            window.history.replaceState({}, '', url.toString());
        } catch {
            // Keep current URL if history manipulation is blocked.
        }
    };

    const updateAppointmentVisuals = (codCit, responseData) => {
        const apt = state.appointments?.[codCit];
        if (!apt) return;

        apt.estado = 'En Espera';
        apt.estadoOperativo = 'En Espera';
        apt.colorKey = apt.esEmergencia ? 'emergency' : 'waiting';
        apt.checkinRegistrado = true;
        apt.puedeConfirmarTurno = false;
        apt.horaLlegadaCorta = extractShortTime(responseData.horaLlegadaCheckin) || apt.horaLlegadaCorta;

        // Actualizar pastillas en la grilla mensual o semanal
        root.querySelectorAll(`[data-cal-event-code="${escapeCss(codCit)}"]`).forEach((pill) => {
            for (const key of COLOR_CLASSES) {
                pill.classList.remove(`r-cal-event--${key}`);
            }
            pill.classList.add(`r-cal-event--${apt.colorKey}`);
            pill.setAttribute('aria-label', `${apt.horaCorta}, ${apt.nombrePaciente}, ${apt.nombreMedico}, ${apt.estadoOperativo}`);

            if (!pill.querySelector('.r-cal-event__mark')) {
                const mark = document.createElement('span');
                mark.className = 'r-cal-event__mark';
                mark.title = 'Turno confirmado';
                mark.appendChild(createSvgIcon('check'));
                const topRow = pill.querySelector('.r-cal-event__top');
                (topRow || pill).appendChild(mark);
            }
        });

        // Actualizar tarjetas en vista diaria o panel lateral
        root.querySelectorAll(`[data-cal-card="${escapeCss(codCit)}"]`).forEach((card) => {
            card.replaceWith(buildDayCard(apt));
        });

        recalculateKpis();

        if ('BroadcastChannel' in window) {
            try {
                const channel = new window.BroadcastChannel('clinical-updates');
                channel.postMessage({ type: 'turn-confirmed', codCit });
                channel.close();
            } catch {
                // Ignore if BroadcastChannel is unavailable.
            }
        }
    };

    const populateModal = (codCit) => {
        const apt = state.appointments?.[codCit];
        if (!apt || !modal) return;
        activeModalCode = codCit;

        if (modalPatient) modalPatient.textContent = apt.nombrePaciente;
        if (modalCode) modalCode.textContent = `${apt.codCit}${apt.esEmergencia ? ' · Emergencia médica' : ''}`;
        if (modalStatus) {
            modalStatus.replaceChildren(createStatusBadge(apt.estadoOperativo));
            if (apt.checkinRegistrado) {
                const note = document.createElement('span');
                note.className = 'r-cal-card__confirmed-note';
                note.style.marginInlineStart = '0.6rem';
                note.append(
                    createSvgIcon('check'),
                    document.createTextNode(`Llegada confirmada${apt.horaLlegadaCorta ? ` (${apt.horaLlegadaCorta})` : ''}`),
                );
                modalStatus.appendChild(note);
            }
        }
        if (modalDate) modalDate.textContent = apt.fecha + (apt.esHoy ? ' (Hoy)' : '');
        if (modalTime) modalTime.textContent = apt.horaCorta;
        if (modalDoctor) modalDoctor.textContent = apt.nombreMedico;
        if (modalSpecialty) modalSpecialty.textContent = apt.nombreEspecialidad;
        if (modalPatientCode) modalPatientCode.textContent = apt.codPac;
        if (modalChannel) modalChannel.textContent = apt.canalReserva || '—';

        if (modalConfirmBox && modalForm) {
            modalConfirmBox.hidden = !apt.puedeConfirmarTurno;
            modalForm.action = apt.confirmUrl;
            modalForm.dataset.codCit = apt.codCit;
        }
        if (modalSubmit) {
            modalSubmit.disabled = false;
            const span = modalSubmit.querySelector('span');
            if (span) span.textContent = 'Confirmar que le toca (Registrar llegada)';
        }
        if (modalFeedback) {
            modalFeedback.hidden = true;
            modalFeedback.textContent = '';
            modalFeedback.className = 'r-cal-modal__feedback';
        }
        if (modalDetail) modalDetail.href = apt.detailUrl;
        if (modalReschedule) {
            if (apt.rescheduleUrl) {
                modalReschedule.href = apt.rescheduleUrl;
                modalReschedule.hidden = false;
            } else {
                modalReschedule.hidden = true;
            }
        }

        if (typeof modal.showModal === 'function') {
            if (!modal.open) modal.showModal();
        } else {
            modal.setAttribute('open', 'open');
        }
    };

    const submitTurnConfirmation = async (codCit, formElement) => {
        const apt = state.appointments?.[codCit];
        if (!apt) return;

        const button = formElement.querySelector('button[type="submit"]');
        const label = button?.querySelector('span');
        const originalText = label?.textContent || 'Confirmar turno';
        if (button) button.disabled = true;
        if (label) label.textContent = 'Confirmando…';

        try {
            const response = await fetch(apt.confirmUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({}),
            });

            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                const errorMessage = data.message || 'No se pudo confirmar el turno. Actualiza el calendario e intenta nuevamente.';
                if (modal?.open && activeModalCode === codCit && modalFeedback) {
                    modalFeedback.hidden = false;
                    modalFeedback.className = 'r-cal-modal__feedback r-cal-modal__feedback--error';
                    modalFeedback.textContent = errorMessage;
                }
                showToast(errorMessage, 'error');
                if (button) button.disabled = false;
                if (label) label.textContent = originalText;
                return;
            }

            const successMessage = data.message || 'Turno confirmado. El paciente pasó a En Espera.';
            updateAppointmentVisuals(codCit, data);
            showToast(`${apt.nombrePaciente}: ${successMessage}`, 'success');

            if (modal?.open && activeModalCode === codCit) {
                populateModal(codCit);
                if (modalFeedback) {
                    modalFeedback.hidden = false;
                    modalFeedback.className = 'r-cal-modal__feedback r-cal-modal__feedback--ok';
                    modalFeedback.textContent = successMessage;
                }
            }
        } catch {
            const networkError = 'Sin conexión con el servidor. Verifica la red antes de volver a confirmar.';
            showToast(networkError, 'error');
            if (modal?.open && modalFeedback) {
                modalFeedback.hidden = false;
                modalFeedback.className = 'r-cal-modal__feedback r-cal-modal__feedback--error';
                modalFeedback.textContent = networkError;
            }
            if (button) button.disabled = false;
            if (label) label.textContent = originalText;
        }
    };

    root.addEventListener('click', (event) => {
        const openTrigger = event.target.closest('[data-cal-open]');
        if (openTrigger) {
            event.preventDefault();
            populateModal(openTrigger.dataset.calOpen);
            return;
        }

        const closeTrigger = event.target.closest('[data-cal-modal-close]');
        if (closeTrigger && modal) {
            event.preventDefault();
            if (typeof modal.close === 'function') modal.close();
            else modal.removeAttribute('open');
            return;
        }

        const dayTrigger = event.target.closest('[data-cal-select-day]');
        if (dayTrigger && dayPanel) {
            event.preventDefault();
            renderSelectedDay(dayTrigger.dataset.calSelectDay, dayTrigger.dataset.calDayLabel);
        }
    });

    root.addEventListener('submit', (event) => {
        const form = event.target.closest('[data-cal-confirm-form], [data-cal-modal-form]');
        if (!form) return;
        const codCit = form.dataset.codCit;
        if (!codCit) return;
        event.preventDefault();
        void submitTurnConfirmation(codCit, form);
    });

    if (modal) {
        modal.addEventListener('click', (event) => {
            if (event.target === modal && typeof modal.close === 'function') {
                modal.close();
            }
        });
    }
};

setupSecretaryCalendar();
document.addEventListener('clinical-content-updated', setupSecretaryCalendar);
