const STORAGE_KEY = 'clinic-theme';
const root = document.documentElement;
const media = window.matchMedia('(prefers-color-scheme: dark)');

const getSavedTheme = () => {
    try {
        const value = window.localStorage.getItem(STORAGE_KEY);
        return value === 'dark' || value === 'light' ? value : null;
    } catch {
        return null;
    }
};

const saveTheme = (theme) => {
    try {
        window.localStorage.setItem(STORAGE_KEY, theme);
    } catch {
        // Ignore storage restrictions in private browsing.
    }
};

const getActiveTheme = () => {
    const current = root.dataset.theme;
    if (current === 'dark' || current === 'light') {
        return current;
    }
    return getSavedTheme() ?? (media.matches ? 'dark' : 'light');
};

const syncControls = (theme) => {
    const isDark = theme === 'dark';
    const metaScheme = document.querySelector('meta[name="color-scheme"]');
    const metaTheme = document.querySelector('meta[name="theme-color"]');

    if (metaScheme) {
        metaScheme.setAttribute('content', isDark ? 'dark light' : 'light dark');
    }
    if (metaTheme) {
        metaTheme.setAttribute('content', isDark ? '#0e131b' : '#1b2638');
    }

    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        button.setAttribute('aria-pressed', String(isDark));
        button.setAttribute('aria-label', isDark ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro');
        button.setAttribute('title', isDark ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro');

        const label = button.querySelector('[data-theme-label]');
        if (label) {
            label.textContent = isDark ? 'Claro' : 'Oscuro';
        }
    });
};

const applyTheme = (theme, persist = false) => {
    root.dataset.theme = theme;
    if (persist) {
        saveTheme(theme);
    }
    syncControls(theme);
};

applyTheme(getActiveTheme(), false);

document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-theme-toggle]');
    if (!toggle) {
        return;
    }
    const next = getActiveTheme() === 'dark' ? 'light' : 'dark';
    applyTheme(next, true);
});

media.addEventListener?.('change', (event) => {
    if (!getSavedTheme()) {
        applyTheme(event.matches ? 'dark' : 'light', false);
    }
});
