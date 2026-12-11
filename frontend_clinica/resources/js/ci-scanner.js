/**
 * Recorta exactamente la región del marco guía compensando object-fit: cover
 * y la comprime en JPEG (calidad 0.85) en memoria sin guardar en disco.
 */
function captureGuideFrameAsJpeg(video, guide, canvas, isSelfie = false) {
    const videoWidth = video.videoWidth || 1280;
    const videoHeight = video.videoHeight || 720;
    const videoRect = video.getBoundingClientRect();
    const guideRect = guide.getBoundingClientRect();

    let sx = 0;
    let sy = 0;
    let sw = videoWidth;
    let sh = videoHeight;

    if (videoRect.width > 0 && videoRect.height > 0 && guideRect.width > 0 && guideRect.height > 0) {
        const scale = Math.max(videoRect.width / videoWidth, videoRect.height / videoHeight);
        const renderedWidth = videoWidth * scale;
        const renderedHeight = videoHeight * scale;
        const offsetX = (renderedWidth - videoRect.width) / 2;
        const offsetY = (renderedHeight - videoRect.height) / 2;

        // Para selfie dejamos margen adicional alrededor del óvalo para que YuNet detecte rostro completo con comodidad.
        const padX = isSelfie ? guideRect.width * 0.25 : 0;
        const padY = isSelfie ? guideRect.height * 0.18 : 0;

        const relLeft = Math.max(0, guideRect.left - videoRect.left - padX);
        const relTop = Math.max(0, guideRect.top - videoRect.top - padY);
        const relWidth = Math.min(videoRect.width - relLeft, guideRect.width + padX * 2);
        const relHeight = Math.min(videoRect.height - relTop, guideRect.height + padY * 2);

        sx = Math.max(0, Math.round((relLeft + offsetX) / scale));
        sy = Math.max(0, Math.round((relTop + offsetY) / scale));
        sw = Math.max(1, Math.min(videoWidth - sx, Math.round(relWidth / scale)));
        sh = Math.max(1, Math.min(videoHeight - sy, Math.round(relHeight / scale)));
    }

    const maxOutputWidth = isSelfie ? 800 : 960;
    const ratio = sw > maxOutputWidth ? maxOutputWidth / sw : 1;
    canvas.width = Math.max(1, Math.round(sw * ratio));
    canvas.height = Math.max(1, Math.round(sh * ratio));

    const ctx = canvas.getContext('2d');
    ctx.drawImage(video, sx, sy, sw, sh, 0, 0, canvas.width, canvas.height);

    return canvas.toDataURL('image/jpeg', 0.85);
}

const waitMs = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));

function initCiScanner(root) {
    const cameraBox = root.querySelector('[data-ci-camera]');
    const video = root.querySelector('[data-ci-video]');
    const placeholder = root.querySelector('[data-ci-placeholder]');
    const guide = root.querySelector('[data-ci-guide]');
    const guideLabel = root.querySelector('[data-ci-guide-label]');
    const badge = root.querySelector('[data-ci-badge]');
    const loadingBox = root.querySelector('[data-ci-loading]');
    const loadingText = root.querySelector('[data-ci-loading-text]');
    const canvas = root.querySelector('[data-ci-canvas]');

    const sideTabs = [...root.querySelectorAll('[data-ci-side-tab]')];
    const retakeButtons = [...root.querySelectorAll('[data-ci-retake]')];

    const startBtn = root.querySelector('[data-ci-start]');
    const captureBtn = root.querySelector('[data-ci-capture]');
    const stopBtn = root.querySelector('[data-ci-stop]');
    const resetBtn = root.querySelector('[data-ci-reset]');
    const resetInlineBtn = root.querySelector('[data-ci-reset-inline]');
    const statusText = root.querySelector('[data-ci-status]');
    const alertBox = root.querySelector('[data-ci-alert]');
    const alertText = root.querySelector('[data-ci-alert-text]');
    const successBox = root.querySelector('[data-ci-success]');
    const successText = root.querySelector('[data-ci-success-text]');

    const checksBox = root.querySelector('[data-ci-checks]');
    const checksScore = root.querySelector('[data-ci-score]');
    const checksList = root.querySelector('[data-ci-checks-list]');

    const verifyForm = root.querySelector('[data-ci-verify-form]');
    const ciInput = root.querySelector('[data-ci-input]');
    const nameInput = root.querySelector('[data-ci-name-input]');
    const confirmBtn = root.querySelector('[data-ci-confirm]');
    const ciError = root.querySelector('[data-ci-field-error="ci"]');
    const nameError = root.querySelector('[data-ci-field-error="nombre"]');

    const processUrl = root.dataset.processUrl || '';
    const verifyUrl = root.dataset.verifyUrl || '';
    const resetUrl = root.dataset.resetUrl || '';
    const csrfToken = root.dataset.csrf || document.querySelector('input[name="_token"]')?.value || '';
    const targetCiSelector = root.dataset.targetCi || '';
    const targetNameSelector = root.dataset.targetName || '';
    const targetBirthSelector = root.dataset.targetBirth || '';

    let stream = null;
    let activeFacing = null;
    let busy = false;
    let syncingTargets = false;
    let currentSide = 'anverso';
    let sessionEpoch = 0;
    let activeAbortController = null;
    let activeTimeoutId = null;
    const captures = { anverso: '', reverso: '', selfie: '' };

    const isStreamLive = () => Boolean(
        stream && stream.getVideoTracks().some((track) => track.readyState === 'live')
    );

    const abortInFlight = () => {
        if (activeTimeoutId !== null) {
            window.clearTimeout(activeTimeoutId);
            activeTimeoutId = null;
        }
        if (activeAbortController) {
            try {
                activeAbortController.abort();
            } catch {
                // ignore abort errors
            }
            activeAbortController = null;
        }
    };

    const fetchWithTimeout = async (url, options, timeoutMs = 32000) => {
        abortInFlight();
        const controller = new AbortController();
        activeAbortController = controller;
        let timedOut = false;

        activeTimeoutId = window.setTimeout(() => {
            timedOut = true;
            controller.abort();
        }, timeoutMs);

        try {
            const response = await fetch(url, { ...options, signal: controller.signal });
            return response;
        } catch (error) {
            if (timedOut) {
                const timeoutError = new Error('El análisis tardó demasiado. Intenta con mejor luz o pulsa «Reiniciar escaneo».');
                timeoutError.name = 'ScannerTimeoutError';
                throw timeoutError;
            }
            throw error;
        } finally {
            if (activeTimeoutId !== null) {
                window.clearTimeout(activeTimeoutId);
                activeTimeoutId = null;
            }
            if (activeAbortController === controller) {
                activeAbortController = null;
            }
        }
    };

    const showAlert = (message) => {
        if (!alertBox || !alertText) return;
        if (!message) {
            alertText.textContent = '';
            alertBox.hidden = true;
            return;
        }
        alertText.textContent = message;
        alertBox.hidden = false;
    };

    const showSuccess = (message) => {
        if (!successBox || !successText) return;
        if (!message) {
            successText.textContent = '';
            successBox.hidden = true;
            return;
        }
        successText.textContent = message;
        successBox.hidden = false;
    };

    const invalidateVerification = () => {
        root.dataset.ciVerified = 'false';
    };

    const setFieldErrors = (errors = {}) => {
        const ciMsg = Array.isArray(errors.ci) ? errors.ci[0] : (errors.ci || '');
        const nameMsg = Array.isArray(errors.nombre) ? errors.nombre[0] : (errors.nombre || '');

        if (ciError && ciInput) {
            ciError.textContent = ciMsg;
            ciError.hidden = !ciMsg;
            ciInput.toggleAttribute('aria-invalid', Boolean(ciMsg));
        }
        if (nameError && nameInput) {
            nameError.textContent = nameMsg;
            nameError.hidden = !nameMsg;
            nameInput.toggleAttribute('aria-invalid', Boolean(nameMsg));
        }
    };

    const clearChecks = () => {
        if (checksBox) checksBox.hidden = true;
        if (checksScore) checksScore.textContent = '';
        if (checksList) checksList.innerHTML = '';
    };

    const renderChecks = (data) => {
        if (!checksBox || !checksList) return;
        const checks = data.checks || {};
        const simPct = Number(data.similitud_porcentaje ?? 0);
        const puntaje = Number(data.puntaje ?? 0);

        if (checksScore) {
            checksScore.textContent = `Puntaje: ${puntaje}/100 · Similitud facial: ${simPct}%`;
        }

        const items = [
            { pass: Boolean(checks.nitidez_ok), label: 'Nitidez e iluminación de las 3 capturas' },
            { pass: Boolean(checks.rostro_en_ci), label: 'Rostro detectado en el anverso del CI' },
            { pass: Boolean(checks.rostro_en_selfie), label: 'Rostro detectado en la selfie en vivo' },
            { pass: Boolean(checks.formato_boliviano) && Boolean(checks.vigencia_ok), label: 'Formato de Cédula de Identidad boliviana y vigencia' },
            { pass: Boolean(checks.coincidencia_ci) && Boolean(checks.coincidencia_nombre), label: 'Coincidencia de CI y nombre con tu registro' },
            { pass: Boolean(checks.coincidencia_facial), label: `Comparación biométrica Selfie vs. CI (${simPct}%)` },
            { info: true, pass: Boolean(checks.qr_reverso_leido), label: checks.qr_reverso_leido ? 'Código QR del reverso leído' : 'QR del reverso no detectado (opcional)' },
        ];

        checksList.innerHTML = '';
        items.forEach((item) => {
            const li = document.createElement('li');
            const variant = item.info
                ? (item.pass ? 'ci-check-item--pass' : 'ci-check-item--info')
                : (item.pass ? 'ci-check-item--pass' : 'ci-check-item--fail');
            li.className = `ci-check-item ${variant}`;

            const mark = document.createElement('span');
            mark.className = 'ci-check-item__mark';
            mark.setAttribute('aria-hidden', 'true');
            mark.textContent = item.info && !item.pass ? 'i' : (item.pass ? '✓' : '✕');

            const text = document.createElement('span');
            text.textContent = item.label;

            li.appendChild(mark);
            li.appendChild(text);
            checksList.appendChild(li);
        });

        checksBox.hidden = false;
    };

    const desiredFacingForSide = (side) => (side === 'selfie' ? 'user' : 'environment');

    const statusHintForSide = (side, cameraRunning = isStreamLive()) => {
        if (side === 'anverso') {
            return cameraRunning
                ? 'Paso 1 de 3: encuadra el ANVERSO (frente) del CI dentro del marco verde y pulsa «Capturar CI (Anverso)».'
                : 'Encuadra el ANVERSO (frente) del CI dentro del marco verde.';
        }
        if (side === 'reverso') {
            return cameraRunning
                ? 'Paso 2 de 3: gira tu CI, encuadra el REVERSO (dorso) y pulsa «Capturar CI (Reverso)».'
                : 'Encuadra el REVERSO (dorso) del CI dentro del marco verde.';
        }
        return cameraRunning
            ? 'Paso 3 de 3: mira de frente con buena luz y pulsa «Capturar Selfie».'
            : 'Centra tu rostro dentro del óvalo verde para tu selfie en vivo.';
    };

    const syncSideUI = () => {
        sideTabs.forEach((tab) => {
            const side = tab.dataset.ciSideTab;
            const isCurrent = side === currentSide;
            const isDone = Boolean(captures[side]);
            tab.classList.toggle('is-active', isCurrent);
            tab.classList.toggle('is-captured', isDone);
            tab.setAttribute('aria-selected', String(isCurrent));

            const stateLabel = tab.querySelector(`[data-ci-side-state="${side}"]`);
            if (stateLabel) {
                stateLabel.textContent = isDone ? 'Capturado ✓' : (isCurrent ? 'Listo para capturar' : 'Pendiente');
            }
        });

        if (guide) {
            guide.classList.toggle('ci-camera__guide--selfie', currentSide === 'selfie');
        }
        if (video) {
            video.classList.toggle('is-mirrored', currentSide === 'selfie');
        }

        if (guideLabel) {
            if (currentSide === 'anverso') {
                guideLabel.textContent = 'Alinea el ANVERSO (frente) del CI';
            } else if (currentSide === 'reverso') {
                guideLabel.textContent = 'Alinea el REVERSO (dorso) del CI';
            } else {
                guideLabel.textContent = 'Centra tu rostro dentro del óvalo';
            }
        }

        if (captureBtn) {
            if (currentSide === 'anverso') {
                captureBtn.textContent = 'Capturar CI (Anverso)';
            } else if (currentSide === 'reverso') {
                captureBtn.textContent = 'Capturar CI (Reverso)';
            } else {
                captureBtn.textContent = 'Capturar Selfie';
            }
        }
    };

    const setPreview = (side, dataUrl) => {
        const card = root.querySelector(`[data-ci-preview-card="${side}"]`);
        const thumb = root.querySelector(`[data-ci-thumb="${side}"]`);
        const retakeBtn = root.querySelector(`[data-ci-retake="${side}"]`);

        if (!card || !thumb) return;

        if (dataUrl) {
            card.classList.add('is-captured');
            thumb.innerHTML = '';
            const img = document.createElement('img');
            img.src = dataUrl;
            img.alt = side === 'selfie'
                ? 'Vista previa de tu selfie'
                : (side === 'anverso' ? 'Vista previa del anverso del CI' : 'Vista previa del reverso del CI');
            thumb.appendChild(img);
            if (retakeBtn) retakeBtn.hidden = false;
        } else {
            card.classList.remove('is-captured');
            thumb.innerHTML = `<span>${side === 'selfie' ? 'Sin selfie' : 'Sin captura'}</span>`;
            if (retakeBtn) retakeBtn.hidden = true;
        }
    };

    const setState = (state, badgeLabel, loadingMessage = '') => {
        cameraBox.dataset.state = state;
        if (badge) badge.textContent = badgeLabel;
        if (loadingBox) {
            loadingBox.hidden = state !== 'processing';
            if (loadingText && loadingMessage) {
                loadingText.textContent = loadingMessage;
            }
        }
        const active = state === 'active';
        busy = state === 'processing';
        if (startBtn) startBtn.disabled = active || busy;
        if (captureBtn) captureBtn.disabled = !active || busy;
        if (stopBtn) stopBtn.disabled = !active || busy;
        // Nunca deshabilitar los botones de reinicio para permitir recuperación inmediata.
        if (resetBtn) resetBtn.disabled = false;
        if (resetInlineBtn) resetInlineBtn.disabled = false;
    };

    const releaseStreamTracks = () => {
        const hadStream = Boolean(stream);
        if (stream) {
            stream.getTracks().forEach((track) => {
                try {
                    track.stop();
                } catch {
                    // ignore track stop error
                }
            });
            stream = null;
        }
        activeFacing = null;
        if (video) {
            video.srcObject = null;
        }
        if (placeholder) {
            placeholder.hidden = false;
        }
        return hadStream;
    };

    const stopCamera = () => {
        releaseStreamTracks();
        setState('idle', 'Cámara detenida');
    };

    const prefillFromTargets = () => {
        if (targetCiSelector && ciInput && (!ciInput.value.trim() || root.dataset.ciVerified !== 'true')) {
            const targetCi = document.querySelector(targetCiSelector);
            if (targetCi?.value) ciInput.value = targetCi.value.trim();
        }
        if (targetNameSelector && nameInput && !nameInput.value.trim()) {
            const targetName = document.querySelector(targetNameSelector);
            if (targetName?.value) nameInput.value = targetName.value.trim();
        }
    };

    const acquireCameraStream = async (targetFacing) => {
        try {
            return await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: targetFacing },
                    width: { ideal: 1280 },
                    height: { ideal: 720 },
                },
                audio: false,
            });
        } catch (firstError) {
            const retryable = ['NotReadableError', 'OverconstrainedError', 'AbortError'].includes(firstError?.name);
            if (!retryable) {
                throw firstError;
            }
            // Breve pausa para permitir que el driver de cámara libere el dispositivo antes del fallback genérico.
            await waitMs(250);
            return await navigator.mediaDevices.getUserMedia({
                video: true,
                audio: false,
            });
        }
    };

    const startCamera = async ({ preserveFeedback = false, epoch = sessionEpoch } = {}) => {
        if (!preserveFeedback) {
            showAlert('');
            showSuccess('');
        }
        prefillFromTargets();

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            showAlert('Tu navegador o conexión no permite acceder a la cámara (requiere HTTPS o localhost).');
            return;
        }

        const targetFacing = desiredFacingForSide(currentSide);

        // Si la cámara ya está viva en la orientación requerida, reutilizarla sin reiniciar el hardware.
        if (isStreamLive() && activeFacing === targetFacing) {
            if (video && video.srcObject !== stream) {
                video.srcObject = stream;
            }
            if (video && video.paused) {
                await video.play().catch(() => {});
            }
            if (placeholder) placeholder.hidden = true;
            setState('active', targetFacing === 'user' ? 'Cámara frontal activa' : 'Cámara trasera activa');
            if (statusText) {
                statusText.textContent = statusHintForSide(currentSide, true);
            }
            return;
        }

        const hadPreviousStream = releaseStreamTracks();

        setState(
            'processing',
            'Iniciando cámara…',
            targetFacing === 'user' ? 'Activando cámara frontal para selfie…' : 'Activando cámara trasera para CI…'
        );

        if (hadPreviousStream) {
            // Evita NotReadableError en Windows/móviles al cambiar de cámara trasera <-> frontal.
            await waitMs(180);
            if (epoch !== sessionEpoch) {
                return;
            }
        }

        try {
            const newStream = await acquireCameraStream(targetFacing);

            if (epoch !== sessionEpoch) {
                newStream.getTracks().forEach((track) => track.stop());
                return;
            }

            stream = newStream;
            activeFacing = targetFacing;
            video.srcObject = stream;
            await video.play().catch((playErr) => {
                if (playErr?.name !== 'AbortError') {
                    throw playErr;
                }
            });

            if (epoch !== sessionEpoch) {
                return;
            }

            if (placeholder) placeholder.hidden = true;
            setState('active', targetFacing === 'user' ? 'Cámara frontal activa' : 'Cámara trasera activa');
            if (statusText) {
                statusText.textContent = statusHintForSide(currentSide, true);
            }
        } catch (error) {
            if (epoch !== sessionEpoch) {
                return;
            }
            stopCamera();
            const isDenied = error?.name === 'NotAllowedError' || error?.name === 'PermissionDeniedError';
            const isBusyHardware = error?.name === 'NotReadableError';
            if (isDenied) {
                showAlert('Permiso de cámara denegado. Habilita la cámara en tu navegador y pulsa «Reiniciar escaneo».');
            } else if (isBusyHardware) {
                showAlert('La cámara estaba ocupada reiniciándose. Espera un segundo y pulsa «Activar cámara» o «Reiniciar escaneo».');
            } else {
                showAlert('No se encontró una cámara disponible en este dispositivo.');
            }
        }
    };

    const switchSide = async (nextSide, { force = false, preserveFeedback = false, ensureCamera = false } = {}) => {
        if (busy && !force) return;

        const previousFacing = desiredFacingForSide(currentSide);
        currentSide = nextSide;
        syncSideUI();

        const targetFacing = desiredFacingForSide(nextSide);
        const live = isStreamLive();

        if ((live && previousFacing !== targetFacing) || (!live && ensureCamera)) {
            await startCamera({ preserveFeedback, epoch: sessionEpoch });
            return;
        }

        if (live) {
            setState('active', activeFacing === 'user' ? 'Cámara frontal activa' : 'Cámara trasera activa');
        } else {
            setState('idle', 'Cámara detenida');
        }
        if (statusText) {
            statusText.textContent = statusHintForSide(nextSide, live);
        }
    };

    const captureAndProcess = async () => {
        if (busy || !isStreamLive()) return;

        if (!video || video.readyState < 2 || !video.videoWidth || !video.videoHeight) {
            showAlert('La cámara aún está enfocando. Espera un instante e intenta capturar nuevamente.');
            return;
        }

        const requestEpoch = sessionEpoch;
        const sideToCapture = currentSide;
        const isSelfie = sideToCapture === 'selfie';
        const sideLabel = isSelfie ? 'selfie' : (sideToCapture === 'anverso' ? 'anverso' : 'reverso');

        showAlert('');
        showSuccess('');
        setFieldErrors({});
        invalidateVerification();
        setState('processing', `Analizando ${sideLabel}…`, `Analizando ${sideLabel}…`);

        try {
            const jpegBase64 = captureGuideFrameAsJpeg(video, guide, canvas, isSelfie);

            const response = await fetchWithTimeout(processUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    lado: sideToCapture,
                    imagen: jpegBase64,
                }),
            });

            if (requestEpoch !== sessionEpoch) return;

            const data = await response.json().catch(() => ({}));
            if (requestEpoch !== sessionEpoch) return;

            if (response.status === 419) {
                throw new Error('Tu sesión de seguridad expiró. Recarga la página e intenta nuevamente.');
            }
            if (!response.ok || !data.ok) {
                throw new Error(data.message || `No fue posible analizar el ${sideLabel}.`);
            }

            const missingFace = (sideToCapture === 'anverso' || sideToCapture === 'selfie') && data.rostro_detectado === false;
            const blurry = data.nitidez_ok === false;

            if (blurry || missingFace) {
                captures[sideToCapture] = '';
                setPreview(sideToCapture, '');
                syncSideUI();
                const live = isStreamLive();
                setState(
                    live ? 'active' : 'idle',
                    live ? (activeFacing === 'user' ? 'Cámara frontal activa' : 'Cámara trasera activa') : 'Cámara detenida'
                );
                showAlert(data.message || `La captura de ${sideLabel} no es válida. Repítela con mejor luz o pulsa «Reiniciar escaneo».`);
                return;
            }

            captures[sideToCapture] = jpegBase64;
            setPreview(sideToCapture, jpegBase64);

            if (data.ci_con_complemento || data.ci) {
                if (!ciInput.value.trim() || sideToCapture === 'anverso') {
                    ciInput.value = data.ci_con_complemento || data.ci;
                }
            }
            if (data.nombre) {
                if (!nameInput.value.trim() || sideToCapture === 'anverso') {
                    nameInput.value = data.nombre;
                }
            }

            const nextPending = ['anverso', 'reverso', 'selfie'].find((s) => !captures[s]);
            if (nextPending) {
                // Liberar busy antes de avanzar de lado para que switchSide actualice pestaña, botón y cámara.
                busy = false;
                showSuccess(data.message || `${sideLabel.toUpperCase()} válido.`);
                await switchSide(nextPending, { force: true, preserveFeedback: true });
            } else {
                syncSideUI();
                stopCamera();
                showSuccess('Las 3 capturas (anverso, reverso y selfie) están listas. Pulsa «Verificar autenticidad (CI + Selfie)».');
                if (statusText) {
                    statusText.textContent = '3 de 3 capturas listas. Pulsa «Verificar autenticidad (CI + Selfie)» para validar.';
                }
                confirmBtn?.focus();
            }
        } catch (error) {
            if (requestEpoch !== sessionEpoch || error?.name === 'AbortError') {
                return;
            }
            const live = isStreamLive();
            setState(
                live ? 'active' : 'idle',
                live ? (activeFacing === 'user' ? 'Cámara frontal activa' : 'Cámara trasera activa') : 'Cámara detenida'
            );
            showAlert(error?.message || `Error al analizar el ${sideLabel}. Puedes repetir o pulsar «Reiniciar escaneo».`);
        }
    };

    const verifyIdentity = async (event) => {
        if (event) event.preventDefault();
        if (busy) return;

        showAlert('');
        showSuccess('');
        setFieldErrors({});
        clearChecks();
        invalidateVerification();

        const missingSides = ['anverso', 'reverso', 'selfie'].filter((s) => !captures[s]);
        if (missingSides.length > 0) {
            const nextSide = missingSides[0];
            showAlert(`Falta capturar: ${missingSides.join(', ')}. Realiza las 3 capturas o pulsa «Reiniciar escaneo».`);
            await switchSide(nextSide, { force: true, preserveFeedback: true, ensureCamera: true });
            return;
        }

        const ciVal = (ciInput?.value || '').trim().toUpperCase();
        const nameVal = (nameInput?.value || '').trim();
        const birthInput = targetBirthSelector ? document.querySelector(targetBirthSelector) : null;
        const birthVal = birthInput?.value ? birthInput.value.trim() : '';

        const localErrors = {};
        if (!/^[0-9]{7,8}(?:-[0-9][A-Z])?$/.test(ciVal)) {
            localErrors.ci = 'El CI boliviano debe tener entre 7 y 8 dígitos (complemento opcional, ej. 12345678 o 12345678-1A).';
        }
        if (nameVal.length < 3) {
            localErrors.nombre = 'Ingresa el nombre completo tal como figura en el carnet.';
        }
        if (Object.keys(localErrors).length > 0) {
            setFieldErrors(localErrors);
            showAlert('Corrige el número de CI o nombre antes de verificar autenticidad.');
            return;
        }

        const requestEpoch = sessionEpoch;
        if (confirmBtn) confirmBtn.disabled = true;
        setState('processing', 'Verificando identidad…', 'Verificando documento e identidad facial…');

        try {
            const response = await fetchWithTimeout(verifyUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    anverso: captures.anverso,
                    reverso: captures.reverso,
                    selfie: captures.selfie,
                    ci: ciVal,
                    nombre: nameVal,
                    fecha_nacimiento: birthVal,
                }),
            }, 38000);

            if (requestEpoch !== sessionEpoch) return;

            const data = await response.json().catch(() => ({}));
            if (requestEpoch !== sessionEpoch) return;

            if (!response.ok || !data.ok) {
                if (data.errors) {
                    setFieldErrors(data.errors);
                }
                throw new Error(data.message || 'No fue posible completar la verificación de identidad.');
            }

            renderChecks(data);
            stopCamera();

            if (data.aprobado === true) {
                root.dataset.ciVerified = 'true';
                if (ciInput) ciInput.value = data.ci || ciVal;
                if (nameInput) nameInput.value = data.nombre || nameVal;

                syncingTargets = true;
                try {
                    if (targetCiSelector) {
                        const targetCi = document.querySelector(targetCiSelector);
                        if (targetCi && data.ci_numerico) {
                            targetCi.value = data.ci_numerico;
                            targetCi.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                    }
                    if (targetNameSelector) {
                        const targetName = document.querySelector(targetNameSelector);
                        if (targetName && data.nombre) {
                            targetName.value = data.nombre;
                            targetName.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                    }
                } finally {
                    syncingTargets = false;
                }

                showSuccess(data.message || 'Verificación aprobada. Ya puedes continuar para finalizar tu registro.');
                if (statusText) {
                    statusText.textContent = 'Identidad aprobada. Ya puedes continuar para finalizar tu registro.';
                }
            } else {
                invalidateVerification();
                const reasons = Array.isArray(data.motivos_rechazo) && data.motivos_rechazo.length > 0
                    ? data.motivos_rechazo.join(' ')
                    : (data.message || 'La verificación no superó todas las pruebas.');
                showAlert(reasons);
                if (statusText) {
                    statusText.textContent = 'La verificación falló. Pulsa «Reiniciar escaneo» para volver a tomar las fotos.';
                }
            }
        } catch (error) {
            if (requestEpoch !== sessionEpoch || error?.name === 'AbortError') {
                return;
            }
            stopCamera();
            invalidateVerification();
            showAlert(error?.message || 'Error al comunicarse con el servicio de verificación. Puedes pulsar «Reiniciar escaneo».');
        } finally {
            if (requestEpoch === sessionEpoch) {
                if (confirmBtn) confirmBtn.disabled = false;
                if (cameraBox.dataset.state === 'processing') {
                    setState('idle', 'Cámara detenida');
                }
            }
        }
    };

    const resetAll = async (restartCamera = true) => {
        // El reinicio SIEMPRE interrumpe cualquier petición en curso y recupera el escáner limpio.
        sessionEpoch += 1;
        const myEpoch = sessionEpoch;
        abortInFlight();

        busy = false;
        if (confirmBtn) confirmBtn.disabled = false;

        captures.anverso = '';
        captures.reverso = '';
        captures.selfie = '';
        setPreview('anverso', '');
        setPreview('reverso', '');
        setPreview('selfie', '');
        invalidateVerification();
        clearChecks();
        showAlert('');
        showSuccess('');
        setFieldErrors({});
        currentSide = 'anverso';
        syncSideUI();

        if (resetUrl) {
            fetch(resetUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            }).catch(() => {});
        }

        if (!restartCamera) {
            stopCamera();
            if (statusText) {
                statusText.textContent = 'Escaneo reiniciado. Pulsa «Activar cámara» para volver a capturar.';
            }
            return;
        }

        if (statusText) {
            statusText.textContent = 'Escaneo reiniciado. Paso 1 de 3: encuadra el ANVERSO (frente) del CI dentro del marco verde.';
        }

        // Reutiliza la cámara trasera si ya estaba activa; de lo contrario reinicia de forma segura.
        await startCamera({ preserveFeedback: false, epoch: myEpoch });
    };

    sideTabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            const side = tab.dataset.ciSideTab;
            if (side === 'anverso' || side === 'reverso' || side === 'selfie') {
                switchSide(side);
            }
        });
    });

    retakeButtons.forEach((btn) => {
        btn.addEventListener('click', async () => {
            const side = btn.dataset.ciRetake;
            if (!['anverso', 'reverso', 'selfie'].includes(side)) return;

            // Cancelar cualquier análisis en curso al borrar/repetir una captura específica.
            sessionEpoch += 1;
            abortInFlight();
            busy = false;
            if (confirmBtn) confirmBtn.disabled = false;

            captures[side] = '';
            setPreview(side, '');
            invalidateVerification();
            clearChecks();
            showAlert('');
            showSuccess('');
            await switchSide(side, { force: true, ensureCamera: true });
        });
    });

    startBtn?.addEventListener('click', () => startCamera({ preserveFeedback: false, epoch: sessionEpoch }));
    captureBtn?.addEventListener('click', captureAndProcess);
    stopBtn?.addEventListener('click', () => {
        sessionEpoch += 1;
        abortInFlight();
        if (confirmBtn) confirmBtn.disabled = false;
        stopCamera();
    });
    resetBtn?.addEventListener('click', () => resetAll(true));
    resetInlineBtn?.addEventListener('click', () => resetAll(true));

    if (verifyForm?.tagName === 'FORM') {
        verifyForm.addEventListener('submit', verifyIdentity);
    } else {
        confirmBtn?.addEventListener('click', verifyIdentity);
    }

    ciInput?.addEventListener('input', invalidateVerification);
    nameInput?.addEventListener('input', invalidateVerification);

    [targetCiSelector, targetNameSelector, targetBirthSelector].forEach((sel) => {
        if (!sel) return;
        const target = document.querySelector(sel);
        if (!target) return;
        target.addEventListener('input', () => {
            if (!syncingTargets) invalidateVerification();
        });
        target.addEventListener('change', () => {
            if (!syncingTargets) invalidateVerification();
        });
    });

    const parentStep = root.closest('[data-step-panel]');
    if (parentStep) {
        const observer = new MutationObserver(() => {
            if (parentStep.hidden) {
                sessionEpoch += 1;
                abortInFlight();
                stopCamera();
            } else {
                prefillFromTargets();
            }
        });
        observer.observe(parentStep, { attributes: true, attributeFilter: ['hidden'] });
    }

    window.addEventListener('pagehide', () => {
        abortInFlight();
        stopCamera();
    });
    syncSideUI();
}

document.querySelectorAll('[data-ci-scanner]').forEach(initCiScanner);
