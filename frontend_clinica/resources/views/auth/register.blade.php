@extends('layouts.app')

@section('title', 'Registro de paciente | '.config('clinic.identity.name'))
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
                <a class="text-link" href="{{ route('login') }}">Ya tengo una cuenta</a>
            </div>
        </header>

        <div class="registration-layout">
            <aside class="registration-intro">
                <h1>Crea tu cuenta de paciente</h1>
                <p>Completa tus datos y confirma tu correo antes de iniciar sesión. La contraseña y el código nunca se guardan en el navegador.</p>
                <div class="registration-fact">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 7v5c0 5 3.4 8.2 8 9 4.6-.8 8-4 8-9V7l-8-4Z" /><path d="m9 12 2 2 4-5" /></svg>
                    <p>El correo se verifica con un OTP independiente del acceso con Google.</p>
                </div>
            </aside>

            <section class="registration-card" aria-labelledby="registration-form-title">
                <h2 id="registration-form-title" class="visually-hidden">Formulario de registro</h2>

                <div class="step-progress" aria-label="Progreso del registro" data-step-progress>
                    <div class="step-progress__track"><span data-progress-bar></span></div>
                    <ol>
                        <li aria-current="step" data-step-label>Identidad</li>
                        <li data-step-label>Contacto</li>
                        <li data-step-label>Escanear CI</li>
                        <li data-step-label>Verificación</li>
                    </ol>
                </div>

                @include('layouts.alerts')

                <a class="button button--google button--full" href="{{ $googleEnabled ? route('google.register') : '#' }}" @unless($googleEnabled) aria-disabled="true" tabindex="-1" @endunless>
                    Registrarse con Google
                </a>
                <p class="integration-note">
                    {{ $googleEnabled ? 'Google confirma tu identidad y correo; luego completarás únicamente los datos clínicos obligatorios.' : 'El registro tradicional continúa disponible. Google se habilita mediante configuración local.' }}
                </p>
                <div class="oauth-separator"><span>o completa el formulario</span></div>

                @php
                    $adultMax = $maxAdultBirthDate ?? now('America/La_Paz')->subYears(18)->toDateString();
                    $adultMin = $minBirthDate ?? now('America/La_Paz')->subYears(120)->toDateString();
                @endphp

                <form method="POST" action="{{ route('register.store') }}" data-multistep-form data-submit-form data-registration-validation novalidate>
                    @csrf
                    <input type="hidden" name="require_ci_verification" value="1">

                    <fieldset class="form-step" data-step-panel>
                        <legend>Identidad</legend>
                        <p class="form-step__intro">Datos necesarios para vincular la cuenta con el perfil de paciente.</p>

                        <div class="alert alert--error" role="alert" data-step-alert hidden>
                            <svg class="alert__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 8v5m0 3h.01" /></svg>
                            <div>
                                <strong>Revisa los datos ingresados</strong>
                                <p data-step-alert-message></p>
                            </div>
                        </div>

                        <div class="field">
                            <label for="ci">Documento de identidad (CI)</label>
                            <input
                                id="ci"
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
                                aria-describedby="ci-help @error('ci') ci-error @enderror"
                                @error('ci') aria-invalid="true" @enderror
                            >
                            <p id="ci-help" class="field__help">Solo números, de 7 a 8 dígitos (sin letras ni espacios).</p>
                            <p id="ci-error" class="field__error" data-field-error="ci" @unless($errors->has('ci')) hidden @endunless>@error('ci'){{ $message }}@enderror</p>
                        </div>

                        <div class="field">
                            <label for="nombre_completo">Nombre completo</label>
                            <input
                                id="nombre_completo"
                                name="nombre_completo"
                                type="text"
                                value="{{ old('nombre_completo') }}"
                                maxlength="150"
                                placeholder="Ej. Juan Carlos Pérez"
                                autocomplete="name"
                                required
                                data-validate-fullname
                                aria-describedby="nombre-help @error('nombre_completo') nombre-error @enderror"
                                @error('nombre_completo') aria-invalid="true" @enderror
                            >
                            <p id="nombre-help" class="field__help">Escribe tu nombre y al menos un apellido (solo letras).</p>
                            <p id="nombre-error" class="field__error" data-field-error="nombre_completo" @unless($errors->has('nombre_completo')) hidden @endunless>@error('nombre_completo'){{ $message }}@enderror</p>
                        </div>

                        <div class="field">
                            <label for="fecha_nacimiento">Fecha de nacimiento</label>
                            <input
                                id="fecha_nacimiento"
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
                                aria-describedby="fecha-help @error('fecha_nacimiento') fecha-error @enderror"
                                @error('fecha_nacimiento') aria-invalid="true" @enderror
                            >
                            <p id="fecha-help" class="field__help">Debes ser mayor de 18 años para crear una cuenta.</p>
                            <p id="fecha-error" class="field__error" data-field-error="fecha_nacimiento" @unless($errors->has('fecha_nacimiento')) hidden @endunless>@error('fecha_nacimiento'){{ $message }}@enderror</p>
                        </div>

                        <div class="step-actions step-actions--end">
                            <button class="button button--primary" type="button" data-step-next>Continuar</button>
                        </div>
                    </fieldset>

                    <fieldset class="form-step" data-step-panel hidden>
                        <legend>Contacto y seguridad</legend>
                        <p class="form-step__intro">Usaremos estos datos para el acceso y, cuando se configure, para las notificaciones.</p>

                        <div class="alert alert--error" role="alert" data-step-alert hidden>
                            <svg class="alert__icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 8v5m0 3h.01" /></svg>
                            <div>
                                <strong>Revisa los datos de contacto y seguridad</strong>
                                <p data-step-alert-message></p>
                            </div>
                        </div>

                        <div class="field-grid">
                            <div class="field">
                                <label for="telefono">Teléfono</label>
                                <input
                                    id="telefono"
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
                                    aria-describedby="telefono-help @error('telefono') telefono-error @enderror"
                                    @error('telefono') aria-invalid="true" @enderror
                                >
                                <p id="telefono-help" class="field__help">Solo números, 8 dígitos (sin letras).</p>
                                <p id="telefono-error" class="field__error" data-field-error="telefono" @unless($errors->has('telefono')) hidden @endunless>@error('telefono'){{ $message }}@enderror</p>
                            </div>
                            <div class="field">
                                <label for="ciudad_residencia">Ciudad de residencia</label>
                                <input
                                    id="ciudad_residencia"
                                    name="ciudad_residencia"
                                    type="text"
                                    list="bolivia-cities"
                                    value="{{ old('ciudad_residencia') }}"
                                    minlength="3"
                                    maxlength="100"
                                    placeholder="Ej. La Paz"
                                    autocomplete="address-level2"
                                    required
                                    data-validate-city
                                    aria-describedby="ciudad-help @error('ciudad_residencia') ciudad-error @enderror"
                                    @error('ciudad_residencia') aria-invalid="true" @enderror
                                >
                                <datalist id="bolivia-cities">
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
                                <p id="ciudad-help" class="field__help">Escribe el nombre real de tu ciudad (solo letras).</p>
                                <p id="ciudad-error" class="field__error" data-field-error="ciudad_residencia" @unless($errors->has('ciudad_residencia')) hidden @endunless>@error('ciudad_residencia'){{ $message }}@enderror</p>
                            </div>
                        </div>
                        <div class="field">
                            <label for="register_email">Correo electrónico</label>
                            <input
                                id="register_email"
                                name="email"
                                type="email"
                                value="{{ old('email') }}"
                                maxlength="254"
                                placeholder="Ej. nombre@correo.com"
                                autocomplete="email"
                                inputmode="email"
                                required
                                data-validate-email
                                aria-describedby="@error('email') register-email-error @enderror"
                                @error('email') aria-invalid="true" @enderror
                            >
                            <p id="register-email-error" class="field__error" data-field-error="email" @unless($errors->has('email')) hidden @endunless>@error('email'){{ $message }}@enderror</p>
                        </div>
                        <div class="field-grid">
                            <div class="field">
                                <label for="register_password">Contraseña</label>
                                <div class="password-field">
                                    <input
                                        id="register_password"
                                        name="password"
                                        type="password"
                                        autocomplete="new-password"
                                        minlength="10"
                                        maxlength="72"
                                        required
                                        data-validate-password
                                        aria-describedby="password-rules @error('password') password-error @enderror"
                                        @error('password') aria-invalid="true" @enderror
                                    >
                                    <button type="button" class="password-toggle" aria-controls="register_password" aria-pressed="false" data-password-toggle><span>Mostrar</span></button>
                                </div>
                                <p id="password-error" class="field__error" data-field-error="password" @unless($errors->has('password')) hidden @endunless>@error('password'){{ $message }}@enderror</p>
                            </div>
                            <div class="field">
                                <label for="password_confirmation">Confirmar contraseña</label>
                                <div class="password-field">
                                    <input
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        type="password"
                                        autocomplete="new-password"
                                        minlength="10"
                                        maxlength="72"
                                        required
                                        data-validate-password-confirm
                                    >
                                    <button type="button" class="password-toggle" aria-controls="password_confirmation" aria-pressed="false" data-password-toggle><span>Mostrar</span></button>
                                </div>
                                <p id="password-confirm-error" class="field__error" data-field-error="password_confirmation" hidden></p>
                            </div>
                        </div>
                        <p id="password-rules" class="field__help">Mínimo 10 caracteres, con mayúsculas, minúsculas y números. Se permite pegar desde un gestor de contraseñas.</p>

                        <div class="step-actions">
                            <button class="button button--secondary" type="button" data-step-back>Volver</button>
                            <button class="button button--primary" type="button" data-step-next>Continuar a escanear CI</button>
                        </div>
                    </fieldset>

                    <fieldset class="form-step" data-step-panel hidden @if($errors->has('ci_verification')) data-server-step-error @endif>
                        <legend>Escanear Carnet de Identidad (CI)</legend>
                        <p class="form-step__intro">Escanea el anverso (frente), el reverso (dorso) y tómate una selfie en vivo para verificar tu identidad antes de crear la cuenta.</p>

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
                            :initial-name="old('nombre_completo', '')"
                            target-ci-selector="#ci"
                            target-name-selector="#nombre_completo"
                            target-birth-selector="#fecha_nacimiento"
                        />

                        <div class="step-actions">
                            <button class="button button--secondary" type="button" data-step-back>Volver</button>
                            <button class="button button--primary" type="button" data-step-next>Revisar verificación</button>
                        </div>
                    </fieldset>

                    <fieldset class="form-step" data-step-panel hidden>
                        <legend>Verificación por correo</legend>
                        <p class="form-step__intro">Al confirmar, el sistema creará el usuario y el perfil paciente en una sola transacción y emitirá un código de seis dígitos.</p>

                        <div class="otp-status" role="status">
                            <div><span>Vigencia</span><strong>5 minutos desde el envío</strong></div>
                            <div><span>Intentos</span><strong>3 por código</strong></div>
                        </div>

                        <div class="verification-states">
                            <p><strong>Correo:</strong> deberás validarlo antes de iniciar sesión.</p>
                            <p><strong>Privacidad:</strong> el código se almacena únicamente como hash y se invalida al usarlo o reenviarlo.</p>
                        </div>

                        <div class="step-actions">
                            <button class="button button--secondary" type="button" data-step-back>Volver</button>
                            <button class="button button--primary" type="submit" data-submit-button data-loading-label="Creando cuenta…">
                                <span data-button-label>Crear cuenta y emitir código</span>
                            </button>
                        </div>
                    </fieldset>
                </form>
            </section>
        </div>
    </main>
@endsection
