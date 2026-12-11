@props([
    'processUrl' => route('ci-scanner.process'),
    'confirmUrl' => route('ci-scanner.confirm'),
    'verifyUrl' => route('ci-scanner.verify'),
    'resetUrl' => route('ci-scanner.reset'),
    'targetCiSelector' => '#ci',
    'targetNameSelector' => '#nombre_completo',
    'targetBirthSelector' => '#fecha_nacimiento',
    'standalone' => false,
    'initialCi' => '',
    'initialName' => '',
])

<section
    class="ci-scanner"
    data-ci-scanner
    data-process-url="{{ $processUrl }}"
    data-confirm-url="{{ $confirmUrl }}"
    data-verify-url="{{ $verifyUrl }}"
    data-reset-url="{{ $resetUrl }}"
    data-csrf="{{ csrf_token() }}"
    data-target-ci="{{ $targetCiSelector }}"
    data-target-name="{{ $targetNameSelector }}"
    data-target-birth="{{ $targetBirthSelector }}"
    data-ci-verified="false"
    aria-label="Escáner y verificación biométrica de Carnet de Identidad"
>
    <div class="ci-sides ci-sides--three" role="tablist" aria-label="Pasos de captura del Carnet de Identidad y Selfie">
        <button
            type="button"
            class="ci-side-tab is-active"
            role="tab"
            aria-selected="true"
            data-ci-side-tab="anverso"
        >
            <span class="ci-side-tab__step">1</span>
            <span class="ci-side-tab__text">
                <strong>Anverso (frente)</strong>
                <small data-ci-side-state="anverso">Listo para capturar</small>
            </span>
        </button>

        <button
            type="button"
            class="ci-side-tab"
            role="tab"
            aria-selected="false"
            data-ci-side-tab="reverso"
        >
            <span class="ci-side-tab__step">2</span>
            <span class="ci-side-tab__text">
                <strong>Reverso (dorso)</strong>
                <small data-ci-side-state="reverso">Pendiente</small>
            </span>
        </button>

        <button
            type="button"
            class="ci-side-tab"
            role="tab"
            aria-selected="false"
            data-ci-side-tab="selfie"
        >
            <span class="ci-side-tab__step">3</span>
            <span class="ci-side-tab__text">
                <strong>Selfie en vivo</strong>
                <small data-ci-side-state="selfie">Pendiente</small>
            </span>
        </button>
    </div>

    <div class="ci-camera" data-ci-camera data-state="idle">
        <video
            class="ci-camera__video"
            data-ci-video
            playsinline
            muted
            autoplay
            aria-label="Vista en directo de la cámara para capturar el Carnet de Identidad o tu selfie"
        ></video>

        <div class="ci-camera__placeholder" data-ci-placeholder>
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M4 7h4l2-3h4l2 3h4v13H4z" />
                <circle cx="12" cy="13" r="4" />
            </svg>
            <strong>Escanea tu CI y tómate una selfie</strong>
            <span>Activa la cámara para capturar el anverso, el reverso y una selfie en vivo para validar tu identidad.</span>
        </div>

        <div class="ci-camera__overlay" aria-hidden="true">
            <div class="ci-camera__guide" data-ci-guide>
                <span class="ci-camera__guide-label" data-ci-guide-label>Alinea el ANVERSO (frente) del CI</span>
            </div>
        </div>

        <span class="ci-camera__badge" data-ci-badge>Cámara detenida</span>

        <div class="ci-camera__loading" data-ci-loading hidden role="status" aria-live="polite">
            <span class="ci-spinner" aria-hidden="true"></span>
            <span data-ci-loading-text>Analizando imagen…</span>
        </div>

        <canvas data-ci-canvas hidden aria-hidden="true"></canvas>
    </div>

    <div class="ci-camera__controls">
        <button type="button" class="button button--secondary" data-ci-start>Activar cámara</button>
        <button type="button" class="button button--primary" data-ci-capture disabled>Capturar CI (Anverso)</button>
        <button type="button" class="button button--secondary" data-ci-stop disabled>Detener</button>
        <button type="button" class="button button--secondary ci-reset-btn" data-ci-reset>Reiniciar escaneo</button>
    </div>

    <div class="ci-previews ci-previews--three" data-ci-previews>
        <div class="ci-preview-card" data-ci-preview-card="anverso">
            <div class="ci-preview-card__thumb" data-ci-thumb="anverso">
                <span>Sin captura</span>
            </div>
            <div class="ci-preview-card__meta">
                <strong>Anverso</strong>
                <button type="button" class="text-button ci-retake-btn" data-ci-retake="anverso" hidden>Repetir anverso</button>
            </div>
        </div>

        <div class="ci-preview-card" data-ci-preview-card="reverso">
            <div class="ci-preview-card__thumb" data-ci-thumb="reverso">
                <span>Sin captura</span>
            </div>
            <div class="ci-preview-card__meta">
                <strong>Reverso</strong>
                <button type="button" class="text-button ci-retake-btn" data-ci-retake="reverso" hidden>Repetir reverso</button>
            </div>
        </div>

        <div class="ci-preview-card" data-ci-preview-card="selfie">
            <div class="ci-preview-card__thumb ci-preview-card__thumb--selfie" data-ci-thumb="selfie">
                <span>Sin selfie</span>
            </div>
            <div class="ci-preview-card__meta">
                <strong>Selfie</strong>
                <button type="button" class="text-button ci-retake-btn" data-ci-retake="selfie" hidden>Repetir selfie</button>
            </div>
        </div>
    </div>

    <p class="ci-scanner__status" data-ci-status role="status" aria-live="polite">
        Las imágenes se analizan únicamente durante la verificación y nunca se guardan en el servidor.
    </p>

    <div class="alert alert--error ci-alert-box" data-ci-alert hidden role="alert">
        <svg class="alert__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 8v5m0 3h.01" /></svg>
        <div class="ci-alert-box__body">
            <strong>Revisa la verificación del CI</strong>
            <p data-ci-alert-text></p>
            <div class="ci-alert-box__actions">
                <button type="button" class="button button--secondary ci-reset-inline-btn" data-ci-reset-inline>
                    Reiniciar escaneo y volver a tomar fotos
                </button>
            </div>
        </div>
    </div>

    <div class="alert alert--success" data-ci-success hidden role="status">
        <svg class="alert__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="m9 12 2 2 4-4" /></svg>
        <div>
            <strong>Identidad verificada correctamente</strong>
            <p data-ci-success-text></p>
        </div>
    </div>

    <div class="ci-checks" data-ci-checks hidden aria-live="polite">
        <div class="ci-checks__header">
            <h3>Resultado de verificación documental y facial</h3>
            <span class="ci-checks__score" data-ci-score></span>
        </div>
        <ul class="ci-checks__list" data-ci-checks-list></ul>
    </div>

    @if($standalone)
        <form class="ci-verify-box" method="POST" action="{{ $verifyUrl }}" data-ci-verify-form novalidate>
            @csrf
    @else
        <div class="ci-verify-box" data-ci-verify-form>
    @endif
        <div class="ci-verify-box__head">
            <h3>Verifica los datos antes de confirmar</h3>
            <p>Compara el número de CI y nombre leídos con tu registro, y ejecuta la verificación completa (anverso + reverso + selfie).</p>
        </div>

        <div class="field-grid">
            <div class="field">
                <label for="ci_scan_input">Número de CI</label>
                <input
                    id="ci_scan_input"
                    name="{{ $standalone ? 'ci' : 'ci_scan' }}"
                    type="text"
                    value="{{ $initialCi }}"
                    maxlength="11"
                    inputmode="text"
                    placeholder="Ej. 12345678 o 12345678-1A"
                    autocomplete="off"
                    data-ci-input
                    data-skip-step-validation
                >
                <p class="field__help">7 a 8 dígitos numéricos; complemento opcional (ej. -1A).</p>
                <p class="field__error" data-ci-field-error="ci" hidden></p>
            </div>

            <div class="field">
                <label for="ci_scan_nombre">Nombre completo</label>
                <input
                    id="ci_scan_nombre"
                    name="{{ $standalone ? 'nombre' : 'nombre_scan' }}"
                    type="text"
                    value="{{ $initialName }}"
                    maxlength="150"
                    placeholder="Ej. Juan Carlos Pérez"
                    autocomplete="off"
                    data-ci-name-input
                    data-skip-step-validation
                >
                <p class="field__help">Debe coincidir con el titular del carnet.</p>
                <p class="field__error" data-ci-field-error="nombre" hidden></p>
            </div>
        </div>

        <div class="ci-verify-box__actions">
            <button
                type="{{ $standalone ? 'submit' : 'button' }}"
                class="button button--primary"
                data-ci-confirm
            >
                Verificar autenticidad (CI + Selfie)
            </button>
        </div>
    @if($standalone)
        </form>
    @else
        </div>
    @endif
</section>
