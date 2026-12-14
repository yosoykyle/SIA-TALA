(() => {
    const mediaQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    const readStoredTheme = () => {
        const direct = localStorage.getItem('theme');
        if (direct === 'dark' || direct === 'light' || direct === 'system') {
            return direct;
        }
        const filamentMode = localStorage.getItem('filament:theme:mode');
        return filamentMode === 'dark' || filamentMode === 'light' || filamentMode === 'system' ? filamentMode : null;
    };
    const syncAppearance = () => {
        try {
            const stored = readStoredTheme();
            const prefersDark = Boolean(mediaQuery && mediaQuery.matches);
            const mode = stored === 'dark' || stored === 'light' ? stored : (prefersDark ? 'dark' : 'light');
            document.documentElement.dataset.talaAppearance = mode;
            document.documentElement.classList.toggle('dark', mode === 'dark');
        } catch (_) {}
    };

    mediaQuery?.addEventListener?.('change', syncAppearance);
    window.addEventListener('storage', (event) => {
        if (event.key === null || event.key === 'theme' || event.key === 'filament:theme:mode') {
            syncAppearance();
        }
    });
})();

document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.querySelector('[data-account-switch-dialog]');
    const openButton = document.querySelector('[data-open-account-switch]');

    if (!(dialog instanceof HTMLDialogElement) || !(openButton instanceof HTMLButtonElement)) {
        return;
    }

    openButton.addEventListener('click', () => {
        dialog.showModal();
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });
});

document.addEventListener('DOMContentLoaded', () => {
    if (!document.body.classList.contains('admission-recovery')) return;
    const MOTION_STORAGE_KEY = 'talaErrorMotionPaused';
    const preference = window.matchMedia('(prefers-reduced-motion: reduce)');
    const toggleButton = document.querySelector('[data-error-motion-toggle]');
    const toggleLabel = toggleButton instanceof HTMLButtonElement
        ? toggleButton.querySelector('[data-error-motion-label]')
        : null;

    const readStoredMotionPaused = () => {
        try {
            return localStorage.getItem(MOTION_STORAGE_KEY) === 'true';
        } catch (_) {
            return false;
        }
    };

    const writeStoredMotionPaused = (paused) => {
        try {
            localStorage.setItem(MOTION_STORAGE_KEY, paused ? 'true' : 'false');
        } catch (_) {}
    };

    const applyMotionPausedState = (paused) => {
        const isPaused = Boolean(paused);
        if (isPaused) {
            document.documentElement.dataset.motionPaused = 'true';
        } else {
            delete document.documentElement.dataset.motionPaused;
        }
        document.documentElement.classList.toggle('tala-motion-paused', isPaused);
    };

    let userPaused = readStoredMotionPaused();
    const deadline = 5000;
    let settled = preference.matches || performance.now() >= deadline;
    let onscreen = true;

    const syncMotionControl = () => {
        const reduced = Boolean(preference.matches);
        const paused = reduced || userPaused;

        applyMotionPausedState(paused);

        if (toggleButton instanceof HTMLButtonElement) {
            toggleButton.setAttribute('aria-pressed', paused ? 'true' : 'false');
            toggleButton.disabled = reduced;
            const labelText = reduced
                ? 'Background motion paused (reduced motion)'
                : (userPaused ? 'Resume background motion' : 'Pause background motion');
            toggleButton.setAttribute('aria-label', labelText);
            toggleButton.setAttribute('title', labelText);
            if (toggleLabel) {
                toggleLabel.textContent = labelText;
            } else {
                toggleButton.textContent = labelText;
            }
        }
    };

    const update = () => {
        settled = settled || preference.matches || performance.now() >= deadline;
        const paused = preference.matches || userPaused;
        document.body.dataset.motion = settled
            ? 'settled'
            : (paused || document.hidden || !onscreen ? 'paused' : 'running');
        syncMotionControl();
    };

    if (toggleButton instanceof HTMLButtonElement) {
        toggleButton.addEventListener('click', () => {
            if (preference.matches) {
                return;
            }
            userPaused = !userPaused;
            writeStoredMotionPaused(userPaused);
            update();
        });
    }

    window.addEventListener('storage', (event) => {
        if (event.key === null || event.key === MOTION_STORAGE_KEY) {
            userPaused = readStoredMotionPaused();
            update();
        }
    });

    document.body.style.setProperty('--recovery-duration', `${Math.max(0, deadline - performance.now())}ms`);
    setTimeout(update, Math.max(0, deadline - performance.now()));
    document.addEventListener('visibilitychange', update);
    preference.addEventListener('change', update);
    const errorCard = document.querySelector('.error-card');
    if (errorCard && 'IntersectionObserver' in window) {
        const observer = new IntersectionObserver(([entry]) => { onscreen = entry.isIntersecting; update(); });
        observer.observe(errorCard);
    }
    update();
});
