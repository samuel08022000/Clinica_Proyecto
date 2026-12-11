import './theme';
import './administracion';
import './dashboard';
import './secretaria';
import './secretaria-calendario';
import './qr-checkin';
import './ci-scanner';
import './qr-resend';
import './clinical-live';
import './medico';

const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

const errorSummary = document.querySelector('[data-error-summary]');
if (errorSummary) {
    errorSummary.focus();
}

const menuToggle = document.querySelector('[data-menu-toggle]');
const menu = document.querySelector('[data-menu]');

const closeMenu = () => {
    if (!menuToggle || !menu) {
        return;
    }

    menuToggle.setAttribute('aria-expanded', 'false');
    menu.classList.remove('is-open');
};

if (menuToggle && menu) {
    menuToggle.addEventListener('click', () => {
        const isOpen = menuToggle.getAttribute('aria-expanded') === 'true';
        menuToggle.setAttribute('aria-expanded', String(!isOpen));
        menu.classList.toggle('is-open', !isOpen);
    });

    menu.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeMenu));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeMenu();
            menuToggle.focus();
        }
    });
}

const revealItems = document.querySelectorAll('.reveal');
if (revealItems.length > 0) {
    if (reducedMotion.matches || !('IntersectionObserver' in window)) {
        revealItems.forEach((item) => item.classList.add('is-visible'));
    } else {
        const revealObserver = new IntersectionObserver((entries, observer) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    observer.unobserve(entry.target);
                }
            });
        }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });

        const revealVisibleItems = () => {
            revealItems.forEach((item) => {
                const bounds = item.getBoundingClientRect();

                if (bounds.top <= window.innerHeight && bounds.bottom >= 0) {
                    item.classList.add('is-visible');
                    revealObserver.unobserve(item);
                    return;
                }

                revealObserver.observe(item);
            });
        };

        revealVisibleItems();
        window.addEventListener('load', revealVisibleItems, { once: true });
        window.addEventListener('hashchange', revealVisibleItems);
    }
}

const stageImage = document.querySelector('[data-stage-image]');
const heroTitle = document.querySelector('#portal-title');

if (!reducedMotion.matches && (stageImage || heroTitle)) {
    let animationFrame = null;

    const updateScrollMotion = () => {
        const progress = Math.min(window.scrollY / Math.max(window.innerHeight, 1), 1);

        if (stageImage) {
            stageImage.style.transform = `scale(${1.01 + progress * 0.045})`;
        }

        if (heroTitle) {
            heroTitle.style.transform = `scale(${1 - progress * 0.035})`;
            heroTitle.style.transformOrigin = 'left center';
        }

        animationFrame = null;
    };

    window.addEventListener('scroll', () => {
        if (animationFrame === null) {
            animationFrame = window.requestAnimationFrame(updateScrollMotion);
        }
    }, { passive: true });
}

document.querySelectorAll('[data-password-toggle]').forEach((toggle) => {
    toggle.addEventListener('click', () => {
        const inputId = toggle.getAttribute('aria-controls');
        const input = inputId ? document.getElementById(inputId) : null;
        const label = toggle.querySelector('span');

        if (!input) {
            return;
        }

        const shouldShow = input.type === 'password';
        input.type = shouldShow ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(shouldShow));

        if (label) {
            label.textContent = shouldShow ? 'Ocultar' : 'Mostrar';
        }

        input.focus();
    });
});

const setFieldError = (field, message) => {
    const container = field.closest('.field');
    const errorEl = container?.querySelector(`[data-field-error="${field.name}"]`) || container?.querySelector('.field__error');

    field.setCustomValidity(message || '');

    if (message) {
        field.setAttribute('aria-invalid', 'true');
        if (errorEl) {
            errorEl.textContent = message;
            errorEl.hidden = false;
        }
    } else {
        field.removeAttribute('aria-invalid');
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.hidden = true;
        }
    }
};

const validateRegistrationField = (field) => {
    const raw = field.value ?? '';
    const value = raw.trim();

    if (field.hasAttribute('data-validate-ci')) {
        if (!value) {
            return 'Ingresa tu documento de identidad (CI).';
        }
        if (!/^[0-9]{7,8}$/.test(value)) {
            return 'El CI debe tener entre 7 y 8 dígitos numéricos, sin letras ni espacios.';
        }
        return '';
    }

    if (field.hasAttribute('data-validate-fullname')) {
        if (!value) {
            return 'Ingresa tu nombre completo.';
        }
        const normalized = value.replace(/\s+/gu, ' ');
        const words = normalized.split(' ').filter(Boolean);
        if (words.length < 2) {
            return 'Ingresa tu nombre y al menos un apellido.';
        }
        if (/(\p{L})\1{2,}/iu.test(normalized)) {
            return 'El nombre completo no puede contener letras repetidas de forma inválida (como "aaa").';
        }
        for (const word of words) {
            const lettersOnly = word.replace(/[^\p{L}]/gu, '');
            if (lettersOnly.length < 2) {
                return 'Cada nombre o apellido debe tener al menos 2 letras reales.';
            }
            const uniqueChars = new Set([...lettersOnly.toLowerCase()]);
            if (uniqueChars.size < 2 || !/[aeiouáéíóúü]/iu.test(lettersOnly)) {
                return 'Ingresa un nombre completo real, sin secuencias de letras sin sentido.';
            }
        }
        return '';
    }

    if (field.hasAttribute('data-validate-adult-birth')) {
        if (!value) {
            return 'Ingresa tu fecha de nacimiento.';
        }
        const maxDate = field.dataset.maxDate || field.getAttribute('max') || '';
        const minDate = field.dataset.minDate || field.getAttribute('min') || '';
        if (maxDate && value > maxDate) {
            return 'Debes ser mayor de 18 años para registrarte.';
        }
        if (minDate && value < minDate) {
            return 'Ingresa una fecha de nacimiento válida.';
        }
        return '';
    }

    if (field.hasAttribute('data-validate-phone')) {
        if (!value) {
            return 'Ingresa tu número de teléfono.';
        }
        if (!/^[0-9]{8}$/.test(value)) {
            return 'El teléfono debe tener exactamente 8 dígitos numéricos, sin letras ni espacios.';
        }
        if (/^(\d)\1{7}$/.test(value)) {
            return 'Ingresa un número de teléfono real (no todos los dígitos iguales).';
        }
        return '';
    }

    if (field.hasAttribute('data-validate-city')) {
        if (!value) {
            return 'Ingresa tu ciudad de residencia.';
        }
        const normalized = value.replace(/\s+/gu, ' ');
        if (normalized.length < 3) {
            return 'Ingresa el nombre completo de tu ciudad de residencia.';
        }
        if (/(\p{L})\1{2,}/iu.test(normalized)) {
            return 'Ingresa una ciudad de residencia válida, sin letras repetidas (como "aaaa").';
        }
        const words = normalized.split(' ').filter(Boolean);
        for (const word of words) {
            const lettersOnly = word.replace(/[^\p{L}]/gu, '');
            if (lettersOnly.length < 2) {
                return 'Ingresa un nombre de ciudad válido.';
            }
            const uniqueChars = new Set([...lettersOnly.toLowerCase()]);
            if (uniqueChars.size < 2 || !/[aeiouáéíóúü]/iu.test(lettersOnly)) {
                return 'Ingresa una ciudad de residencia real, sin secuencias de letras sin sentido.';
            }
        }
        return '';
    }

    if (field.hasAttribute('data-validate-email')) {
        if (!value) {
            return 'Ingresa tu correo electrónico.';
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value)) {
            return 'Ingresa un correo electrónico válido (ej. nombre@correo.com).';
        }
        return '';
    }

    if (field.hasAttribute('data-validate-password')) {
        const pwd = field.value ?? '';
        if (!pwd) {
            return 'Ingresa una contraseña.';
        }
        if (pwd.length < 10) {
            return 'La contraseña debe tener al menos 10 caracteres.';
        }
        if (pwd.length > 72) {
            return 'La contraseña no puede superar los 72 caracteres.';
        }
        if (!/[A-Z]/.test(pwd) || !/[a-z]/.test(pwd) || !/[0-9]/.test(pwd)) {
            return 'La contraseña debe incluir mayúsculas, minúsculas y números.';
        }
        return '';
    }

    if (field.hasAttribute('data-validate-password-confirm') || field.name === 'password_confirmation') {
        const pwdConfirm = field.value ?? '';
        const passwordInput = field.closest('form')?.querySelector('input[name="password"]');
        if (!pwdConfirm) {
            return 'Confirma tu contraseña.';
        }
        if (passwordInput && pwdConfirm !== passwordInput.value) {
            return 'Las contraseñas no coinciden.';
        }
        return '';
    }

    field.setCustomValidity('');
    if (!field.checkValidity()) {
        return field.validationMessage || 'Revisa este campo.';
    }

    return '';
};

const showStepAlert = (scope, messages) => {
    const alertBox = scope.querySelector('[data-step-alert]');
    const alertMsg = alertBox?.querySelector('[data-step-alert-message]');
    if (!alertBox || !alertMsg) {
        return;
    }

    if (messages.length === 0) {
        alertMsg.textContent = '';
        alertBox.hidden = true;
        return;
    }

    alertMsg.textContent = messages.length === 1
        ? messages[0]
        : `Corrige ${messages.length} campos antes de continuar: ${messages.join(' ')}`;
    alertBox.hidden = false;
};

const validateScopeFields = (scope) => {
    const fields = [...scope.querySelectorAll('input:not([disabled]):not([type="hidden"]):not([data-skip-step-validation])')];
    const errors = [];
    let firstInvalid = null;

    fields.forEach((field) => {
        const message = validateRegistrationField(field);
        setFieldError(field, message);
        if (message) {
            errors.push(message);
            if (!firstInvalid) {
                firstInvalid = field;
            }
        }
    });

    showStepAlert(scope, errors);

    return firstInvalid;
};

document.querySelectorAll('[data-registration-validation]').forEach((form) => {
    const ciInput = form.querySelector('[data-validate-ci]');
    if (ciInput) {
        ciInput.addEventListener('keydown', (event) => {
            if (event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }
            const allowedKeys = ['Backspace', 'Delete', 'Tab', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'Enter'];
            if (allowedKeys.includes(event.key)) {
                return;
            }
            if (!/^[0-9]$/.test(event.key)) {
                event.preventDefault();
                setFieldError(ciInput, 'El CI solo acepta números (sin letras ni símbolos).');
                return;
            }
            const hasSelection = (ciInput.selectionEnd ?? 0) > (ciInput.selectionStart ?? 0);
            if (ciInput.value.length >= 8 && !hasSelection) {
                event.preventDefault();
                setFieldError(ciInput, 'El CI solo puede tener máximo 8 dígitos.');
            }
        });

        ciInput.addEventListener('input', () => {
            const original = ciInput.value;
            const digitsOnly = original.replace(/\D/g, '');
            const hadInvalidChars = digitsOnly.length !== original.length;
            const exceededLength = digitsOnly.length > 8;
            const cleaned = digitsOnly.slice(0, 8);

            if (cleaned !== original) {
                ciInput.value = cleaned;
            }

            if (hadInvalidChars) {
                setFieldError(ciInput, 'El CI solo acepta números (sin letras ni símbolos).');
            } else if (exceededLength) {
                setFieldError(ciInput, 'El CI solo puede tener máximo 8 dígitos.');
            } else if (cleaned.length >= 7 && cleaned.length <= 8) {
                setFieldError(ciInput, '');
                showStepAlert(ciInput.closest('[data-step-panel]') || form, []);
            } else if (ciInput.getAttribute('aria-invalid') === 'true') {
                setFieldError(ciInput, validateRegistrationField(ciInput));
            }
        });

        ciInput.addEventListener('blur', () => {
            setFieldError(ciInput, validateRegistrationField(ciInput));
        });
    }

    const nameInput = form.querySelector('[data-validate-fullname]');
    if (nameInput) {
        nameInput.addEventListener('input', () => {
            const original = nameInput.value;
            const cleaned = original
                .replace(/[^\p{L}\s.'-]/gu, '')
                .replace(/^\s+/u, '')
                .replace(/\s{2,}/gu, ' ');

            if (cleaned !== original) {
                nameInput.value = cleaned;
                setFieldError(nameInput, 'El nombre completo solo puede contener letras y espacios.');
                return;
            }

            if (nameInput.getAttribute('aria-invalid') === 'true') {
                const msg = validateRegistrationField(nameInput);
                setFieldError(nameInput, msg);
                if (!msg) {
                    showStepAlert(nameInput.closest('[data-step-panel]') || form, []);
                }
            }
        });

        nameInput.addEventListener('blur', () => {
            setFieldError(nameInput, validateRegistrationField(nameInput));
        });
    }

    const birthInput = form.querySelector('[data-validate-adult-birth]');
    if (birthInput) {
        const checkBirth = () => {
            const msg = validateRegistrationField(birthInput);
            setFieldError(birthInput, msg);
            if (!msg) {
                showStepAlert(birthInput.closest('[data-step-panel]') || form, []);
            }
        };
        birthInput.addEventListener('change', checkBirth);
        birthInput.addEventListener('blur', checkBirth);
    }

    const phoneInput = form.querySelector('[data-validate-phone]');
    if (phoneInput) {
        phoneInput.addEventListener('keydown', (event) => {
            if (event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }
            const allowedKeys = ['Backspace', 'Delete', 'Tab', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'Enter'];
            if (allowedKeys.includes(event.key)) {
                return;
            }
            if (!/^[0-9]$/.test(event.key)) {
                event.preventDefault();
                setFieldError(phoneInput, 'El teléfono solo acepta números (sin letras ni símbolos).');
                return;
            }
            const hasSelection = (phoneInput.selectionEnd ?? 0) > (phoneInput.selectionStart ?? 0);
            if (phoneInput.value.length >= 8 && !hasSelection) {
                event.preventDefault();
                setFieldError(phoneInput, 'El teléfono solo puede tener máximo 8 dígitos.');
            }
        });

        phoneInput.addEventListener('input', () => {
            const original = phoneInput.value;
            const digitsOnly = original.replace(/\D/g, '');
            const hadInvalidChars = digitsOnly.length !== original.length;
            const exceededLength = digitsOnly.length > 8;
            const cleaned = digitsOnly.slice(0, 8);

            if (cleaned !== original) {
                phoneInput.value = cleaned;
            }

            if (hadInvalidChars) {
                setFieldError(phoneInput, 'El teléfono solo acepta números (sin letras ni símbolos).');
            } else if (exceededLength) {
                setFieldError(phoneInput, 'El teléfono solo puede tener máximo 8 dígitos.');
            } else {
                const msg = validateRegistrationField(phoneInput);
                if (!msg) {
                    setFieldError(phoneInput, '');
                    showStepAlert(phoneInput.closest('[data-step-panel]') || form, []);
                } else if (phoneInput.getAttribute('aria-invalid') === 'true' || cleaned.length === 8) {
                    setFieldError(phoneInput, msg);
                }
            }
        });

        phoneInput.addEventListener('blur', () => {
            setFieldError(phoneInput, validateRegistrationField(phoneInput));
        });
    }

    const cityInput = form.querySelector('[data-validate-city]');
    if (cityInput) {
        cityInput.addEventListener('input', () => {
            const original = cityInput.value;
            const cleaned = original
                .replace(/[^\p{L}\s.'-]/gu, '')
                .replace(/^\s+/u, '')
                .replace(/\s{2,}/gu, ' ');

            if (cleaned !== original) {
                cityInput.value = cleaned;
                setFieldError(cityInput, 'La ciudad de residencia solo puede contener letras y espacios.');
                return;
            }

            if (cityInput.getAttribute('aria-invalid') === 'true') {
                const msg = validateRegistrationField(cityInput);
                setFieldError(cityInput, msg);
                if (!msg) {
                    showStepAlert(cityInput.closest('[data-step-panel]') || form, []);
                }
            }
        });

        cityInput.addEventListener('blur', () => {
            setFieldError(cityInput, validateRegistrationField(cityInput));
        });
    }

    const emailInput = form.querySelector('[data-validate-email]');
    if (emailInput) {
        emailInput.addEventListener('input', () => {
            if (emailInput.getAttribute('aria-invalid') === 'true') {
                const msg = validateRegistrationField(emailInput);
                setFieldError(emailInput, msg);
                if (!msg) {
                    showStepAlert(emailInput.closest('[data-step-panel]') || form, []);
                }
            }
        });
        emailInput.addEventListener('blur', () => {
            setFieldError(emailInput, validateRegistrationField(emailInput));
        });
    }

    const passwordInput = form.querySelector('[data-validate-password]');
    const passwordConfirmInput = form.querySelector('[data-validate-password-confirm]');
    if (passwordInput) {
        const checkPasswords = () => {
            const msg = validateRegistrationField(passwordInput);
            setFieldError(passwordInput, msg);
            if (passwordConfirmInput && passwordConfirmInput.value !== '') {
                setFieldError(passwordConfirmInput, validateRegistrationField(passwordConfirmInput));
            }
            if (!msg && (!passwordConfirmInput || !validateRegistrationField(passwordConfirmInput))) {
                showStepAlert(passwordInput.closest('[data-step-panel]') || form, []);
            }
        };
        passwordInput.addEventListener('blur', checkPasswords);
        passwordInput.addEventListener('input', () => {
            if (passwordInput.getAttribute('aria-invalid') === 'true') {
                checkPasswords();
            }
        });
    }
    if (passwordConfirmInput) {
        const checkConfirm = () => {
            const msg = validateRegistrationField(passwordConfirmInput);
            setFieldError(passwordConfirmInput, msg);
            if (!msg) {
                showStepAlert(passwordConfirmInput.closest('[data-step-panel]') || form, []);
            }
        };
        passwordConfirmInput.addEventListener('blur', checkConfirm);
        passwordConfirmInput.addEventListener('input', () => {
            if (passwordConfirmInput.getAttribute('aria-invalid') === 'true') {
                checkConfirm();
            }
        });
    }

    if (!form.hasAttribute('data-multistep-form')) {
        form.addEventListener('submit', (event) => {
            const firstInvalid = validateScopeFields(form);
            if (firstInvalid) {
                event.preventDefault();
                event.stopImmediatePropagation();
                firstInvalid.focus();
            }
        }, true);
    }
});

document.querySelectorAll('[data-submit-form]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (form.hasAttribute('data-registration-validation')) {
            const firstInvalid = validateScopeFields(form);
            if (firstInvalid) {
                event.preventDefault();
                firstInvalid.focus();
                return;
            }
        }

        const ciScanner = form.querySelector('[data-ci-scanner]');
        if (ciScanner && ciScanner.dataset.ciVerified !== 'true') {
            event.preventDefault();
            const scannerPanel = ciScanner.closest('[data-step-panel]');
            if (scannerPanel && scannerPanel.hidden) {
                form.querySelector('[data-step-panel]:not([hidden]) [data-step-next]')?.click();
                return;
            }
            const alertBox = ciScanner.querySelector('[data-ci-alert]');
            const alertText = ciScanner.querySelector('[data-ci-alert-text]');
            if (alertBox && alertText) {
                alertText.textContent = 'Debes capturar el anverso, el reverso y tu selfie en vivo y aprobar la verificación de autenticidad antes de continuar. Si algo falló, pulsa «Reiniciar escaneo».';
                alertBox.hidden = false;
            }
            const resetOrConfirm = ciScanner.querySelector('[data-ci-reset-inline]') || ciScanner.querySelector('[data-ci-confirm]');
            resetOrConfirm?.focus();
            return;
        }

        const button = form.querySelector('[data-submit-button]');
        const label = form.querySelector('[data-button-label]');

        if (!button || button.disabled || !form.checkValidity()) {
            return;
        }

        button.disabled = true;
        button.classList.add('is-loading');
        button.setAttribute('aria-busy', 'true');

        if (label) {
            label.textContent = button.dataset.loadingLabel ?? 'Procesando…';
        }
    });
});

const multistepForm = document.querySelector('[data-multistep-form]');
if (multistepForm) {
    const panels = [...multistepForm.querySelectorAll('[data-step-panel]')];
    const labels = [...document.querySelectorAll('[data-step-label]')];
    const progressBar = document.querySelector('[data-progress-bar]');
    let activeStep = 0;

    const updateStep = (nextStep) => {
        activeStep = Math.max(0, Math.min(nextStep, panels.length - 1));

        panels.forEach((panel, index) => {
            panel.hidden = index !== activeStep;
        });

        labels.forEach((label, index) => {
            if (index === activeStep) {
                label.setAttribute('aria-current', 'step');
            } else {
                label.removeAttribute('aria-current');
            }
        });

        if (progressBar) {
            progressBar.style.width = `${((activeStep + 1) / panels.length) * 100}%`;
        }

        panels[activeStep]?.querySelector('legend')?.scrollIntoView({ behavior: reducedMotion.matches ? 'auto' : 'smooth', block: 'center' });
        panels[activeStep]?.querySelector('input:not([disabled])')?.focus({ preventScroll: true });
    };

    const serverErrorStep = panels.findIndex((panel) => panel.hasAttribute('data-server-step-error') || panel.querySelector('[aria-invalid="true"]'));
    if (serverErrorStep > 0) {
        updateStep(serverErrorStep);
    }

    multistepForm.querySelectorAll('[data-step-next]').forEach((button) => {
        button.addEventListener('click', () => {
            const currentPanel = panels[activeStep];
            const invalidField = validateScopeFields(currentPanel);

            if (invalidField) {
                invalidField.focus();
                return;
            }

            const ciScanner = currentPanel.querySelector('[data-ci-scanner]');
            if (ciScanner && ciScanner.dataset.ciVerified !== 'true') {
                const alertBox = ciScanner.querySelector('[data-ci-alert]');
                const alertText = ciScanner.querySelector('[data-ci-alert-text]');
                if (alertBox && alertText) {
                    alertText.textContent = 'Debes capturar el anverso, el reverso y tu selfie en vivo y aprobar la verificación de autenticidad antes de continuar. Si algo falló, pulsa «Reiniciar escaneo».';
                    alertBox.hidden = false;
                }
                const resetOrConfirm = ciScanner.querySelector('[data-ci-reset-inline]') || ciScanner.querySelector('[data-ci-confirm]');
                resetOrConfirm?.focus();
                return;
            }

            updateStep(activeStep + 1);
        });
    });

    multistepForm.querySelectorAll('[data-step-back]').forEach((button) => {
        button.addEventListener('click', () => updateStep(activeStep - 1));
    });
}

document.querySelectorAll('[data-otp-form]').forEach((form) => {
    const digits = [...form.querySelectorAll('[data-otp-digit]')];
    const combined = form.querySelector('[data-otp-combined]');
    const submitButton = form.querySelector('[data-submit-button]');

    if (digits.length !== 6 || !combined || !submitButton) {
        return;
    }

    const updateOtp = () => {
        const code = digits.map((input) => input.value).join('');
        const complete = /^[0-9]{6}$/.test(code);
        combined.value = complete ? code : '';
        submitButton.disabled = !complete || form.dataset.otpExpired === 'true';
    };

    const distribute = (value, startIndex = 0) => {
        const numeric = value.replace(/\D/g, '').slice(0, digits.length - startIndex);
        numeric.split('').forEach((number, offset) => {
            digits[startIndex + offset].value = number;
        });
        updateOtp();
        const nextIndex = Math.min(startIndex + numeric.length, digits.length - 1);
        digits[nextIndex]?.focus();
        digits[nextIndex]?.select();
    };

    digits.forEach((digit, index) => {
        digit.addEventListener('input', () => {
            const numeric = digit.value.replace(/\D/g, '');
            if (numeric.length > 1) {
                digit.value = '';
                distribute(numeric, index);
                return;
            }
            digit.value = numeric;
            updateOtp();
            if (numeric && index < digits.length - 1) {
                digits[index + 1].focus();
                digits[index + 1].select();
            }
        });

        digit.addEventListener('keydown', (event) => {
            if (event.key === 'Backspace' && !digit.value && index > 0) {
                event.preventDefault();
                digits[index - 1].value = '';
                digits[index - 1].focus();
                updateOtp();
            } else if (event.key === 'ArrowLeft' && index > 0) {
                event.preventDefault();
                digits[index - 1].focus();
                digits[index - 1].select();
            } else if (event.key === 'ArrowRight' && index < digits.length - 1) {
                event.preventDefault();
                digits[index + 1].focus();
                digits[index + 1].select();
            }
        });

        digit.addEventListener('paste', (event) => {
            event.preventDefault();
            distribute(event.clipboardData?.getData('text') ?? '', index);
        });
    });

    form.addEventListener('submit', updateOtp);
    updateOtp();
});

document.querySelectorAll('[data-otp-expiry]').forEach((status) => {
    const expiresAt = Date.parse(status.dataset.expiresAt ?? '');
    const form = status.closest('form');
    const submitButton = form?.querySelector('[data-submit-button]');

    if (Number.isNaN(expiresAt)) {
        return;
    }

    let timer = null;
    const updateExpiry = () => {
        const remaining = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
        if (remaining === 0) {
            status.textContent = 'El código venció. Solicita uno nuevo.';
            if (form) {
                form.dataset.otpExpired = 'true';
            }
            if (submitButton) {
                submitButton.disabled = true;
            }
            if (timer !== null) {
                window.clearInterval(timer);
            }
            return;
        }
        const minutes = Math.floor(remaining / 60);
        const seconds = String(remaining % 60).padStart(2, '0');
        status.textContent = `El código vence en ${minutes}:${seconds}.`;
    };

    updateExpiry();
    if (expiresAt > Date.now()) {
        timer = window.setInterval(updateExpiry, 1000);
    }
});

document.querySelectorAll('[data-resend-form]').forEach((form) => {
    const button = form.querySelector('[data-resend-button]');
    const status = form.querySelector('[data-resend-status]');
    const availableAt = Date.parse(form.dataset.resendAt ?? '');

    if (!button || !status || Number.isNaN(availableAt)) {
        return;
    }

    let timer = null;
    const updateResend = () => {
        const remaining = Math.max(0, Math.ceil((availableAt - Date.now()) / 1000));
        button.disabled = remaining > 0;
        status.textContent = remaining > 0
            ? `Podrás solicitar otro código en ${remaining} segundos.`
            : 'Ya puedes solicitar un nuevo código.';

        if (remaining === 0 && timer !== null) {
            window.clearInterval(timer);
        }
    };

    updateResend();
    if (availableAt > Date.now()) {
        timer = window.setInterval(updateResend, 1000);
    }
});
