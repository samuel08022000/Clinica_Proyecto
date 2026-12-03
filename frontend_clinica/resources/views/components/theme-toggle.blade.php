@props(['compact' => false])
<button
    type="button"
    {{ $attributes->class(['theme-toggle', 'theme-toggle--compact' => $compact]) }}
    data-theme-toggle
    aria-pressed="false"
    aria-label="Cambiar a modo oscuro"
    title="Cambiar a modo oscuro"
>
    <svg class="theme-toggle__icon theme-toggle__icon--moon" viewBox="0 0 24 24" aria-hidden="true">
        <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z" />
    </svg>
    <svg class="theme-toggle__icon theme-toggle__icon--sun" viewBox="0 0 24 24" aria-hidden="true">
        <circle cx="12" cy="12" r="4" />
        <path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
    </svg>
    @unless($compact)
        <span class="theme-toggle__label" data-theme-label>Oscuro</span>
    @endunless
</button>
