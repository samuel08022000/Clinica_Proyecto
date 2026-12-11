@extends('layouts.app')

@section('title', 'Completar registro con Google | '.config('clinic.identity.name'))
@section('body_class', 'auth-page auth-page--registration')

@section('content')
    <main id="contenido-principal" class="registration-shell">
        <header class="registration-header">
            <a class="brand" href="{{ route('home') }}" aria-label="Volver al inicio">
                <img class="brand__mark" src="{{ asset('images/sedemed-escudo.png') }}" alt="" width="34" height="34">
                <span>{{ config('clinic.identity.short_name') }}</span>
            </a>
            <div class="registration-header__actions">
                <x-theme-toggle />
                <a class="text-link" href="{{ route('register') }}">Volver al registro</a>
            </div>
        </header>

        <div class="registration-layout">
            <aside class="registration-intro">
                <h1 id="google-registration-title">Completa tu perfil de paciente</h1>
                <p>Google confirmó tu identidad. Completa tus datos clínicos y valida tu Carnet de Identidad (anverso, reverso y selfie) para activar tu perfil asistencial.</p>

                <div class="verification-states" role="status">
                    <p><strong>Nombre:</strong> {{ $googleName }}</p>
                    <p><strong>Correo:</strong> {{ $googleEmail }}</p>
                </div>

                <div class="registration-fact">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 7v5c0 5 3.4 8.2 8 9 4.6-.8 8-4 8-9V7l-8-4Z" /><path d="m9 12 2 2 4-5" /></svg>
                    <p>Tu CI y selfie se verifican de forma segura al instante y nunca se guardan en el servidor.</p>
                </div>
            </aside>

            <section class="registration-card" aria-labelledby="google-registration-title">
                <h2 class="visually-hidden">Formulario de finalización de registro con Google</h2>

                <div class="step-progress step-progress--two" aria-label="Progreso del registro con Google" data-step-progress>
                    <div class="step-progress__track"><span data-progress-bar></span></div>
                    <ol>
                        <li aria-current="step" data-step-label>Datos del perfil</li>
                        <li data-step-label>Escanear CI</li>
                    </ol>
                </div>

                @include('layouts.alerts')

                @php
                    $adultMax = $maxAdultBirthDate ?? now('America/La_Paz')->subYears(18)->toDateString();
                    $adultMin = $minBirthDate ?? now('America/La_Paz')->subYears(120)->toDateString();
                @endphp

                <form method="POST" action="{{ route('google.registration.store') }}" data-multistep-form data-submit-form data-registration-validation novalidate>
                    @csrf
                    <input type="hidden" name="require_ci_verification" value="1">

                    <fieldset class="form-step" data-step-panel>
                        <legend>Datos clínicos obligatorios</legend>
                        <p class="form-step__intro">Google confirmó tu cuenta, pero necesitamos estos datos para crear tu expediente de paciente.</p>

                        <div class="alert alert--error" role="alert" data-step-alert hidden>
                            <svg class="alert__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 8v5m0 3h.01" /></svg>
                            <div>
                                <strong>Revisa los datos ingresados</strong>
                                <p data-step-alert-message></p>
                            </div>
                        </div>

                        <div class="field">
                            <label for="google_ci">Documento de identidad (CI)</label>
                            <input
                                id="google_ci"
                                name="ci"
                                type="text"
                                value="{{ old('ci') }}"
                                maxlength="8"
                                minlength="7"
                                inputmode="numeric"
                                pattern="[0-9]{7,8}"
                                placeholder="Ej. 12345678"
                                autocomplete="off"
                                required
                                data-validate-ci
                                aria-describedby="google-ci-help @error('ci') google-ci-error @enderror"
                                @error('ci') aria-invalid="true" @enderror
                            >
                            <p id="google-ci-help" class="field__help">Solo números, de 7 a 8 dígitos (sin letras ni espacios).</p>
                            <p id="google-ci-error" class="field__error" data-field-error="ci" @unless($errors->has('ci')) hidden @endunless>@error('ci'){{ $message }}@enderror</p>
                        </div>

                        <div class="field">
                            <label for="google_birth_date">Fecha de nacimiento</label>
                            <input
                                id="google_birth_date"
                                name="fecha_nacimiento"
                                type="date"
                                value="{{ old('fecha_nacimiento') }}"
                                min="{{ $adultMin }}"
                                max="{{ $adultMax }}"
                                autocomplete="bday"
                                required
                                data-validate-adult-birth
                                data-max-date="{{ $adultMax }}"
                                data-min-date="{{ $adultMin }}"
                                aria-describedby="google-fecha-help @error('fecha_nacimiento') google-fecha-error @enderror"
                                @error('fecha_nacimiento') aria-invalid="true" @enderror
                            >
                            <p id="google-fecha-help" class="field__help">Debes ser mayor de 18 años para crear una cuenta.</p>
                            <p id="google-fecha-error" class="field__error" data-field-error="fecha_nacimiento" @unless($errors->has('fecha_nacimiento')) hidden @endunless>@error('fecha_nacimiento'){{ $message }}@enderror</p>
                        </div>

                        <div class="field-grid">
                            <div class="field">
                                <label for="google_phone">Teléfono de contacto</label>
                                <input
                                    id="google_phone"
                                    name="telefono"
                                    type="tel"
                                    value="{{ old('telefono') }}"
                                    minlength="8"
                                    maxlength="8"
                                    inputmode="numeric"
                                    pattern="[0-9]{8}"
                                    placeholder="Ej. 78778387"
                                    autocomplete="tel"
                                    required
                                    data-validate-phone
                                    aria-describedby="google-phone-help @error('telefono') google-phone-error @enderror"
                                    @error('telefono') aria-invalid="true" @enderror
                                >
                                <p id="google-phone-help" class="field__help">Solo números, 8 dígitos (sin letras).</p>
                                <p id="google-phone-error" class="field__error" data-field-error="telefono" @unless($errors->has('telefono')) hidden @endunless>@error('telefono'){{ $message }}@enderror</p>
                            </div>

                            <div class="field">
                                <label for="google_city">Ciudad de residencia</label>
                                <input
                                    id="google_city"
                                    name="ciudad_residencia"
                                    type="text"
                                    list="google-bolivia-cities"
                                    value="{{ old('ciudad_residencia') }}"
                                    minlength="3"
                                    maxlength="100"
                                    placeholder="Ej. La Paz"
                                    autocomplete="address-level2"
                                    required
                                    data-validate-city
                                    aria-describedby="google-city-help @error('ciudad_residencia') google-city-error @enderror"
                                    @error('ciudad_residencia') aria-invalid="true" @enderror
                                >
                                <datalist id="google-bolivia-cities">
                                    <option value="La Paz"></option>
                                    <option value="El Alto"></option>
                                    <option value="Cochabamba"></option>
                                    <option value="Santa Cruz de la Sierra"></option>
                                    <option value="Oruro"></option>
                                    <option value="Potosí"></option>
                                    <option value="Sucre"></option>
                                    <option value="Tarija"></option>
                                    <option value="Trinidad"></option>
                                    <option value="Cobija"></option>
                                </datalist>
                                <p id="google-city-help" class="field__help">Escribe el nombre real de tu ciudad (solo letras).</p>
                                <p id="google-city-error" class="field__error" data-field-error="ciudad_residencia" @unless($errors->has('ciudad_residencia')) hidden @endunless>@error('ciudad_residencia'){{ $message }}@enderror</p>
                            </div>
                        </div>

                        <p class="integration-note">Google no verifica tu teléfono. Solo se marcará el correo cuando la identidad OIDC lo confirme.</p>

                        <div class="step-actions step-actions--end">
                            <button class="button button--primary" type="button" data-step-next>Continuar a escanear CI</button>
                        </div>
                    </fieldset>

                    <fieldset class="form-step" data-step-panel hidden @if($errors->has('ci_verification')) data-server-step-error @endif>
                        <legend>Escanear Carnet de Identidad (CI)</legend>
                        <p class="form-step__intro">Escanea el anverso (frente), el reverso (dorso) y tómate una selfie en vivo para verificar tu identidad antes de crear tu perfil.</p>

                        @error('ci_verification')
                            <div class="alert alert--error" role="alert">
                                <svg class="alert__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 8v5m0 3h.01" /></svg>
                                <div>
                                    <strong>Verificación obligatoria</strong>
                                    <p>{{ $message }}</p>
                                </div>
                            </div>
                        @enderror

                        <x-ci-scanner
                            :initial-ci="old('ci', '')"
                            :initial-name="old('nombre_scan', $googleName ?? '')"
                            target-ci-selector="#google_ci"
                            target-name-selector=""
                            target-birth-selector="#google_birth_date"
                        />

                        <div class="step-actions">
                            <button class="button button--secondary" type="button" data-step-back>Volver</button>
                            <button class="button button--primary" type="submit" data-submit-button data-loading-label="Creando perfil…">
                                <span data-button-label>Crear perfil de paciente</span>
                            </button>
                        </div>
                    </fieldset>
                </form>
            </section>
        </div>
    </main>
@endsection
