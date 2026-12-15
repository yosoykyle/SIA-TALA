// Filament's theme-switcher buttons call `(theme = '...') && close()`, assuming an enclosing dropdown x-data scope.
// On standalone auth pages (.fi-auth-theme-switcher-wrapper), provide a no-op `close()` scope so Alpine never falls through to `window.close()`.
const ensureStandaloneThemeSwitcherCloseScope = () => {
    if (typeof document?.querySelectorAll !== 'function') {
        return;
    }

    document.querySelectorAll('.fi-auth-theme-switcher-wrapper:not([x-data])').forEach((wrapper) => {
        wrapper.setAttribute('x-data', '{ close() {} }');
    });
};

// System-wide live validation cleanup: when a user edits a previously invalid field in any deferred Filament form
// and the input becomes natively valid (`checkValidity()`), clear its stale `.fi-invalid`, `aria-invalid`, and field error message immediately.
const clearResolvedFieldValidationState = (event) => {
    const target = event.target;
    if (
        ! (target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement || target instanceof HTMLSelectElement)
        || typeof target.checkValidity !== 'function'
        || ! target.checkValidity()
    ) {
        return;
    }

    const inputWrapper = target.closest('.fi-input-wrp');
    const fieldContainer = target.closest('.fi-fo-field, .fi-fo-field-wrp');

    if (! inputWrapper && ! fieldContainer) {
        return;
    }

    if (target.hasAttribute('aria-invalid')) {
        target.removeAttribute('aria-invalid');
    }

    inputWrapper?.classList.remove('fi-invalid');
    fieldContainer?.querySelectorAll('.fi-fo-field-wrp-error-message, .fi-fo-field-wrp-error-list, [data-tala-client-error]').forEach((errorNode) => {
        errorNode.remove();
    });
};

document.addEventListener('input', clearResolvedFieldValidationState, true);
document.addEventListener('change', clearResolvedFieldValidationState, true);

// Dynamic auth header banner crossfade slideshow (CampusGallery: managed photos, else `public/images/auth/*`):
// mounts `.tala-auth-slideshow` inside `.fi-auth-media-wrapper` beneath `.fi-auth-media-overlay`,
// preloads each photo before transitioning, pauses when tab is hidden, and disables motion under `prefers-reduced-motion: reduce`.
let authSlideshowTimer = null;
let mountedSlideshowNode = null;

const stopAuthBannerSlideshow = () => {
    if (authSlideshowTimer) {
        window.clearInterval(authSlideshowTimer);
        authSlideshowTimer = null;
    }
    mountedSlideshowNode = null;
};

const preloadSlideImage = (url) => new Promise((resolve) => {
    const probe = new Image();
    probe.decoding = 'async';
    probe.onload = () => resolve(true);
    probe.onerror = () => resolve(false);
    probe.src = url;
});

const setUpAuthBannerSlideshow = () => {
    if (typeof document?.querySelector !== 'function') {
        return;
    }

    const authMain = document.querySelector('.tala-auth-main');
    const slideshow = authMain?.querySelector('.tala-auth-slideshow[data-auth-slideshow]') ?? null;
    const mediaWrapper = authMain?.querySelector('.fi-auth-media-wrapper') ?? null;

    if (! authMain || ! slideshow || ! mediaWrapper) {
        stopAuthBannerSlideshow();
        return;
    }

    if (mountedSlideshowNode === slideshow && authSlideshowTimer !== null) {
        return;
    }

    stopAuthBannerSlideshow();

    let slides = [];
    try {
        const parsed = JSON.parse(slideshow.getAttribute('data-slides') ?? '[]');
        if (Array.isArray(parsed)) {
            slides = parsed.filter((url) => typeof url === 'string' && url.trim() !== '');
        }
    } catch {
        slides = [];
    }

    if (slides.length === 0) {
        return;
    }

    const mediaOverlay = mediaWrapper.querySelector('.fi-auth-media-overlay');
    if (slideshow.parentElement !== mediaWrapper) {
        mediaWrapper.insertBefore(slideshow, mediaOverlay ?? null);
    }

    let slideElements = Array.from(slideshow.querySelectorAll('.tala-auth-slideshow__slide'));
    if (slideElements.length !== slides.length) {
        slideshow.replaceChildren();
        slideElements = slides.map((url, index) => {
            const img = document.createElement('img');
            img.className = index === 0
                ? 'tala-auth-slideshow__slide is-active'
                : 'tala-auth-slideshow__slide';
            img.src = url;
            img.alt = '';
            img.decoding = 'async';
            slideshow.appendChild(img);

            return img;
        });
    }

    mountedSlideshowNode = slideshow;

    if (slides.length === 1 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    let currentIndex = 0;
    let transitioning = false;

    authSlideshowTimer = window.setInterval(async () => {
        if (
            document.hidden
            || transitioning
            || ! slideshow.isConnected
            || window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ) {
            return;
        }

        const nextIndex = (currentIndex + 1) % slideElements.length;
        transitioning = true;

        const loaded = await preloadSlideImage(slides[nextIndex]);
        transitioning = false;

        if (! loaded || ! slideshow.isConnected) {
            return;
        }

        slideElements[currentIndex]?.classList.remove('is-active');
        slideElements[nextIndex]?.classList.add('is-active');
        currentIndex = nextIndex;
    }, 12000);
};

// 3-state transient auth ambient choreography on `.tala-ambient--auth`:
// 1. `data-auth-error-pulse="peak"` (700ms swell) -> `data-auth-error-pulse="settle"` (600ms settle) -> removed (1.1s smooth CSS glide back to green/blue)
// 2. `data-auth-state="loading"` (full-card processing sweep while auth form commit is in flight)
// 3. `data-auth-state="success"` (2400ms soft celebratory emerald/mint/sky bloom on valid auth submission/redirect)
const AUTH_ERROR_SELECTOR = '.fi-fo-field-wrp-error-message, .fi-invalid, [aria-invalid="true"]';
let authErrorObserver = null;
let observedAuthMain = null;
let authErrorPeakTimer = null;
let authErrorSettleTimer = null;
let authStateTimer = null;
let lastAuthErrorState = false;
let pendingAuthSubmit = false;
let lastAuthPulseAt = 0;

const getAuthAmbientTargets = () => {
    if (typeof document?.querySelector !== 'function') {
        return { authMain: null, backdrop: null };
    }

    const authMain = document.querySelector('.tala-auth-main');
    const backdrop = authMain?.querySelector('.tala-ambient--auth') ?? null;

    return { authMain, backdrop };
};

const clearAuthAmbientTimers = () => {
    if (authErrorPeakTimer) {
        window.clearTimeout(authErrorPeakTimer);
        authErrorPeakTimer = null;
    }

    if (authErrorSettleTimer) {
        window.clearTimeout(authErrorSettleTimer);
        authErrorSettleTimer = null;
    }

    if (authStateTimer) {
        window.clearTimeout(authStateTimer);
        authStateTimer = null;
    }
};

const triggerAuthErrorPulse = (backdrop) => {
    if (! backdrop || backdrop.getAttribute('data-auth-state') === 'success') {
        return;
    }

    const now = Date.now();
    if (now - lastAuthPulseAt < 120) {
        return;
    }
    lastAuthPulseAt = now;

    clearAuthAmbientTimers();
    backdrop.removeAttribute('data-auth-state');

    if (backdrop.getAttribute('data-auth-error-pulse') === 'peak') {
        backdrop.setAttribute('data-auth-error-pulse', 'settle');
        void backdrop.offsetWidth;
    }

    backdrop.setAttribute('data-auth-error-pulse', 'peak');

    authErrorPeakTimer = window.setTimeout(() => {
        if (backdrop.getAttribute('data-auth-error-pulse') === 'peak') {
            backdrop.setAttribute('data-auth-error-pulse', 'settle');
        }
        authErrorPeakTimer = null;
    }, 700);

    authErrorSettleTimer = window.setTimeout(() => {
        backdrop.removeAttribute('data-auth-error-pulse');
        authErrorSettleTimer = null;
    }, 1300);
};

const setAuthLoadingState = (backdrop) => {
    if (! backdrop) {
        return;
    }

    clearAuthAmbientTimers();
    backdrop.removeAttribute('data-auth-error-pulse');
    backdrop.setAttribute('data-auth-state', 'loading');
};

const setAuthSuccessState = (backdrop) => {
    if (! backdrop) {
        return;
    }

    clearAuthAmbientTimers();
    backdrop.removeAttribute('data-auth-error-pulse');
    backdrop.setAttribute('data-auth-state', 'success');

    authStateTimer = window.setTimeout(() => {
        if (backdrop.getAttribute('data-auth-state') === 'success') {
            backdrop.removeAttribute('data-auth-state');
        }
        authStateTimer = null;
    }, 2400);
};

const syncAuthAmbientErrorState = (forcePulse = false) => {
    const { authMain, backdrop } = getAuthAmbientTargets();

    if (! authMain || ! backdrop) {
        lastAuthErrorState = false;
        pendingAuthSubmit = false;
        return;
    }

    if (backdrop.getAttribute('data-auth-state') === 'success') {
        return;
    }

    const hasError = authMain.querySelector(AUTH_ERROR_SELECTOR) !== null;

    if (hasError && (! lastAuthErrorState || forcePulse || pendingAuthSubmit)) {
        pendingAuthSubmit = false;
        triggerAuthErrorPulse(backdrop);
    }

    lastAuthErrorState = hasError;
};

const setUpAuthAmbientErrorWatcher = () => {
    ensureStandaloneThemeSwitcherCloseScope();
    setUpAuthBannerSlideshow();

    const { authMain } = getAuthAmbientTargets();

    if (! authMain) {
        if (authErrorObserver) {
            authErrorObserver.disconnect();
            authErrorObserver = null;
        }
        clearAuthAmbientTimers();
        observedAuthMain = null;
        lastAuthErrorState = false;
        pendingAuthSubmit = false;
        return;
    }

    if (observedAuthMain !== authMain) {
        if (authErrorObserver) {
            authErrorObserver.disconnect();
        }
        observedAuthMain = authMain;
        lastAuthErrorState = false;
        authErrorObserver = new MutationObserver(() => {
            syncAuthAmbientErrorState(false);
        });
        authErrorObserver.observe(authMain, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['class', 'aria-invalid'],
        });
    }

    syncAuthAmbientErrorState(false);
};

setUpAuthAmbientErrorWatcher();
document.addEventListener('DOMContentLoaded', setUpAuthAmbientErrorWatcher);
document.addEventListener('alpine:init', ensureStandaloneThemeSwitcherCloseScope);
document.addEventListener('livewire:navigated', setUpAuthAmbientErrorWatcher);

// Auth-only ambient loading/error state choreography (auth form field validation itself is handled by tala-auth-validation.js;
// complex Filament page and modal forms validate natively through Livewire/Filament in a single server pass).
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (! (form instanceof HTMLFormElement) || form.closest('.tala-auth-main') === null) {
        return;
    }

    if (event.defaultPrevented) {
        const { backdrop } = getAuthAmbientTargets();
        pendingAuthSubmit = false;
        lastAuthErrorState = true;
        triggerAuthErrorPulse(backdrop);
        return;
    }

    const { backdrop } = getAuthAmbientTargets();
    pendingAuthSubmit = true;
    setAuthLoadingState(backdrop);
});

document.addEventListener('invalid', (event) => {
    if (event.target instanceof Element && event.target.closest('.tala-auth-main')) {
        const { backdrop } = getAuthAmbientTargets();
        pendingAuthSubmit = false;
        lastAuthErrorState = true;
        triggerAuthErrorPulse(backdrop);
    }
}, true);

const snapshotHasValidationErrors = (snapshot) => {
    try {
        const parsed = typeof snapshot === 'string' ? JSON.parse(snapshot) : snapshot;
        const errors = parsed?.memo?.errors;

        return Boolean(errors && typeof errors === 'object' && Object.keys(errors).length > 0);
    } catch {
        return null;
    }
};

const AUTH_SUBMIT_METHODS = new Set([
    'authenticate',
    'activate',
    'request',
    'resetPassword',
    'register',
    'sendEmailVerificationNotification',
]);

const isAuthSubmitCall = (call) => {
    if (! call || typeof call !== 'object') {
        return false;
    }

    if (typeof call.method === 'string' && AUTH_SUBMIT_METHODS.has(call.method)) {
        return true;
    }

    const params = Array.isArray(call.params) ? call.params : [];

    return params.some((param) => typeof param === 'string' && /resend/i.test(param));
};

document.addEventListener('livewire:init', () => {
    window.Livewire?.hook('commit', ({ component, commit, succeed, fail }) => {
        const isInsideAuthMain = component?.el instanceof Element && component.el.closest('.tala-auth-main') !== null;
        if (! isInsideAuthMain) {
            return;
        }

        const { backdrop } = getAuthAmbientTargets();
        const isActionCommit = pendingAuthSubmit || (Array.isArray(commit?.calls) && commit.calls.some(isAuthSubmitCall));

        if (isActionCommit) {
            setAuthLoadingState(backdrop);
        }

        succeed(({ snapshot, effect }) => {
            const { authMain: currentAuthMain, backdrop: currentBackdrop } = getAuthAmbientTargets();
            if (! currentAuthMain || ! currentBackdrop) {
                pendingAuthSubmit = false;
                return;
            }

            const hasRedirect = Boolean(effect && effect.redirect);
            if (hasRedirect) {
                pendingAuthSubmit = false;
                lastAuthErrorState = false;
                setAuthSuccessState(currentBackdrop);
                return;
            }

            const serverHasErrors = snapshotHasValidationErrors(snapshot);
            if (serverHasErrors === true) {
                pendingAuthSubmit = false;
                lastAuthErrorState = true;
                triggerAuthErrorPulse(currentBackdrop);
                return;
            }

            if (serverHasErrors === false && isActionCommit) {
                pendingAuthSubmit = false;
                lastAuthErrorState = false;
                setAuthSuccessState(currentBackdrop);
                return;
            }

            window.requestAnimationFrame(() => {
                const { authMain: nextAuthMain, backdrop: nextBackdrop } = getAuthAmbientTargets();
                if (! nextAuthMain || ! nextBackdrop || nextBackdrop.getAttribute('data-auth-state') === 'success') {
                    pendingAuthSubmit = false;
                    return;
                }

                const hasError = nextAuthMain.querySelector(AUTH_ERROR_SELECTOR) !== null;
                lastAuthErrorState = hasError;

                if (hasError) {
                    pendingAuthSubmit = false;
                    triggerAuthErrorPulse(nextBackdrop);
                } else if (isActionCommit) {
                    pendingAuthSubmit = false;
                    setAuthSuccessState(nextBackdrop);
                } else if (nextBackdrop.getAttribute('data-auth-state') === 'loading') {
                    nextBackdrop.removeAttribute('data-auth-state');
                }
            });
        });

        fail(() => {
            pendingAuthSubmit = false;
            const { backdrop: nextBackdrop } = getAuthAmbientTargets();
            triggerAuthErrorPulse(nextBackdrop);
        });
    });
});

// Adapt Filament's SPA guard to the shared modal; retain its dirty hash and cleanup lifecycle.
window.setUpSpaModeUnsavedDataChangesAlert = ({ resolveLivewireComponentUsing, $wire }) => {
    let approvedDestination = null;
    let active = true;

    const hasUnsavedChanges = () => (
        typeof resolveLivewireComponentUsing() !== 'undefined'
        && ! $wire?.__instance?.effects?.redirect
        && window.jsMd5(JSON.stringify($wire.data).replace(/\\/g, '')) !== $wire.savedDataHash
    );

    const navigateHandler = (event) => {
        const destination = event.detail.url.href;

        if (destination === approvedDestination) {
            approvedDestination = null;
            return;
        }

        if (event.defaultPrevented || ! hasUnsavedChanges()) return;

        event.preventDefault();
        window.dispatchEvent(new CustomEvent('tala-confirm-leave', {
            detail: {
                leave: () => {
                    if (! active) return;
                    approvedDestination = destination;
                    window.Livewire.navigate(destination);
                },
            },
        }));
    };

    const beforeUnloadHandler = (event) => {
        if (! hasUnsavedChanges()) return;
        event.preventDefault();
        event.returnValue = true;
    };

    document.addEventListener('livewire:navigate', navigateHandler);
    window.addEventListener('beforeunload', beforeUnloadHandler);

    $wire.__instance.addCleanup(() => {
        active = false;
        document.removeEventListener('livewire:navigate', navigateHandler);
        window.removeEventListener('beforeunload', beforeUnloadHandler);
    });
};

// Always-on inline drag-and-drop + keyboard ArrowUp/ArrowDown reordering for Public Content tables.
const initTalaInlineSortableTables = () => {
    document.querySelectorAll('.tala-inline-sortable-table table tbody').forEach((tbody) => {
        if (tbody.dataset.talaSortableBound === 'true' || ! tbody.querySelector('[data-tala-drag-handle]')) {
            return;
        }
        tbody.dataset.talaSortableBound = 'true';

        let draggedRow = null;

        const commitOrder = () => {
            const wireRoot = tbody.closest('[wire\\:id]');
            const wireId = wireRoot?.getAttribute('wire:id');
            if (! wireId || ! window.Livewire?.find) {
                return;
            }
            const orderedIds = Array.from(tbody.querySelectorAll('[data-tala-drag-handle][data-record-id]'))
                .map((el) => el.getAttribute('data-record-id'))
                .filter(Boolean);
            if (orderedIds.length > 0) {
                window.Livewire.find(wireId)?.call('reorderTable', orderedIds);
            }
        };

        const clearDropHighlights = () => {
            tbody.querySelectorAll('tr[data-tala-drop-target]').forEach((row) => {
                row.removeAttribute('data-tala-drop-target');
                row.style.outline = '';
                row.style.outlineOffset = '';
            });
        };

        tbody.addEventListener('dragstart', (event) => {
            const handle = event.target instanceof Element ? event.target.closest('[data-tala-drag-handle]') : null;
            const row = handle?.closest('tr');
            if (! handle || ! row) {
                event.preventDefault();
                return;
            }
            draggedRow = row;
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', handle.getAttribute('data-record-id') ?? '');
            }
            row.style.opacity = '0.55';
        });

        tbody.addEventListener('dragend', () => {
            if (draggedRow) {
                draggedRow.style.opacity = '';
                draggedRow = null;
            }
            clearDropHighlights();
        });

        tbody.addEventListener('dragover', (event) => {
            if (! draggedRow) {
                return;
            }
            const targetRow = event.target instanceof Element ? event.target.closest('tr') : null;
            if (! targetRow || targetRow.parentElement !== tbody || targetRow === draggedRow) {
                return;
            }
            event.preventDefault();
            clearDropHighlights();
            targetRow.setAttribute('data-tala-drop-target', 'true');
            targetRow.style.outline = '2px solid #2f7d3b';
            targetRow.style.outlineOffset = '-2px';
        });

        tbody.addEventListener('drop', (event) => {
            if (! draggedRow) {
                return;
            }
            const targetRow = event.target instanceof Element ? event.target.closest('tr') : null;
            clearDropHighlights();
            if (! targetRow || targetRow.parentElement !== tbody || targetRow === draggedRow) {
                return;
            }
            event.preventDefault();
            const rect = targetRow.getBoundingClientRect();
            const insertAfter = event.clientY > rect.top + rect.height / 2;
            tbody.insertBefore(draggedRow, insertAfter ? targetRow.nextSibling : targetRow);
            commitOrder();
        });

        tbody.addEventListener('keydown', (event) => {
            const handle = event.target instanceof Element ? event.target.closest('[data-tala-drag-handle]') : null;
            if (! handle || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) {
                return;
            }
            const row = handle.closest('tr');
            if (! row || row.parentElement !== tbody) {
                return;
            }
            const sibling = event.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling;
            if (! sibling || sibling.tagName !== 'TR') {
                return;
            }
            event.preventDefault();
            tbody.insertBefore(row, event.key === 'ArrowUp' ? sibling : sibling.nextSibling);
            handle.focus();
            commitOrder();
        });
    });
};

// Live character counters for all `textarea[maxlength]` (unless opted out with `data-tala-no-counter`)
// and explicit `[data-tala-char-limit]` controls across Admin, Student, and Applicant panels.
const talaCharCounterEntries = new WeakMap();
const talaCharCounterNodeOwners = new WeakMap();
let talaCharCounterSeq = 0;
let talaCharCounterLivewireHooksBound = false;
let talaCharCounterObserverBound = false;

const talaCharNumberFormatter = typeof Intl !== 'undefined' && typeof Intl.NumberFormat === 'function'
    ? new Intl.NumberFormat('en-US')
    : null;

const formatTalaCharCount = (value) => (talaCharNumberFormatter ? talaCharNumberFormatter.format(value) : String(value));

const scheduleTalaCharMicrotask = (fn) => {
    if (typeof queueMicrotask === 'function') {
        queueMicrotask(fn);
    } else {
        Promise.resolve().then(fn);
    }
};

const resolveTalaCharLimit = (control) => {
    const explicitAttr = control.getAttribute('data-tala-char-limit');
    const rawLimit = explicitAttr !== null && explicitAttr.trim() !== ''
        ? explicitAttr
        : (control.getAttribute('maxlength') ?? '');
    const limit = Number.parseInt(rawLimit, 10);

    return Number.isFinite(limit) && limit > 0 ? limit : null;
};

const isTalaCharCounterOptedOut = (control) => {
    if (! control.hasAttribute('data-tala-no-counter')) {
        return false;
    }

    return control.getAttribute('data-tala-no-counter') !== 'false';
};

const computeTalaCharState = (len, limit) => {
    if (len >= limit) {
        return 'danger';
    }
    if (len * 10 >= limit * 9) {
        return 'warning';
    }

    return 'normal';
};

const ensureTalaAriaDescribedBy = (control, hintId) => {
    const current = (control.getAttribute('aria-describedby') ?? '')
        .split(/\s+/)
        .filter(Boolean);

    if (! current.includes(hintId)) {
        current.push(hintId);
        control.setAttribute('aria-describedby', current.join(' '));
    }
};

const removeTalaAriaDescribedBy = (control, hintId) => {
    if (! hintId) {
        return;
    }

    const current = (control.getAttribute('aria-describedby') ?? '')
        .split(/\s+/)
        .filter((id) => id && id !== hintId);

    if (current.length > 0) {
        control.setAttribute('aria-describedby', current.join(' '));
    } else {
        control.removeAttribute('aria-describedby');
    }
};

const resolveTalaCounterLabelCtn = (control, fieldWrapper) => {
    const candidate = fieldWrapper?.querySelector('.fi-fo-field-label-ctn') ?? null;
    if (! candidate) {
        return null;
    }

    const candidateWrapper = typeof candidate.closest === 'function'
        ? candidate.closest('.fi-fo-field, .fi-fo-field-wrp')
        : null;

    if (fieldWrapper && candidateWrapper && candidateWrapper !== fieldWrapper) {
        return null;
    }

    if (
        candidate.classList?.contains('fi-hidden')
        || candidate.classList?.contains('sr-only')
        || candidate.classList?.contains('fi-sr-only')
    ) {
        return null;
    }

    return candidate;
};

const cleanupStaleTalaCounterNodes = (container, currentControl) => {
    if (! container || typeof container.querySelectorAll !== 'function') {
        return;
    }

    container.querySelectorAll('.tala-char-counter, .tala-char-counter-row, [data-tala-char-hint], [data-tala-char-live]').forEach((node) => {
        const owner = talaCharCounterNodeOwners.get(node);
        if (owner && owner !== currentControl && owner.isConnected === false) {
            node.remove();
        }
    });
};

const isTalaCharCounterControl = (control) => {
    const isInput = typeof HTMLInputElement !== 'undefined' && control instanceof HTMLInputElement;
    const isTextarea = typeof HTMLTextAreaElement !== 'undefined' && control instanceof HTMLTextAreaElement;
    if (! isInput && ! isTextarea) {
        return false;
    }
    if (isInput && control.type === 'hidden') {
        return false;
    }

    return true;
};

const initTalaCharCounters = () => {
    if (typeof document?.querySelectorAll !== 'function') {
        return;
    }

    document.querySelectorAll('textarea[maxlength], [data-tala-char-limit]').forEach((control) => {
        if (! isTalaCharCounterControl(control)) {
            return;
        }

        const existingEntry = talaCharCounterEntries.get(control);

        if (isTalaCharCounterOptedOut(control)) {
            if (existingEntry) {
                existingEntry.destroy();
                talaCharCounterEntries.delete(control);
            }

            return;
        }

        const limit = resolveTalaCharLimit(control);
        if (limit === null) {
            if (existingEntry) {
                existingEntry.destroy();
                talaCharCounterEntries.delete(control);
            }

            return;
        }

        if (existingEntry) {
            existingEntry.ensureMounted();
            existingEntry.sync({ announce: false });

            return;
        }

        const badge = document.createElement('span');
        badge.className = 'tala-char-counter';
        badge.setAttribute('aria-hidden', 'true');
        talaCharCounterNodeOwners.set(badge, control);

        const row = document.createElement('div');
        row.className = 'tala-char-counter-row';
        talaCharCounterNodeOwners.set(row, control);

        let hintId = control.id ? `${control.id}-tala-char-hint` : `tala-char-hint-${++talaCharCounterSeq}`;
        const existingById = typeof document.getElementById === 'function' ? document.getElementById(hintId) : null;
        if (existingById && talaCharCounterNodeOwners.get(existingById) !== control) {
            hintId = `${hintId}-${++talaCharCounterSeq}`;
        }

        const hintEl = document.createElement('span');
        hintEl.id = hintId;
        hintEl.className = 'sr-only tala-char-counter-sr';
        hintEl.setAttribute('data-tala-char-hint', 'true');
        hintEl.textContent = `Maximum ${formatTalaCharCount(limit)} characters.`;
        talaCharCounterNodeOwners.set(hintEl, control);

        const liveEl = document.createElement('span');
        liveEl.className = 'sr-only tala-char-counter-sr';
        liveEl.setAttribute('data-tala-char-live', 'true');
        liveEl.setAttribute('role', 'status');
        liveEl.setAttribute('aria-live', 'polite');
        liveEl.setAttribute('aria-atomic', 'true');
        liveEl.textContent = '';
        talaCharCounterNodeOwners.set(liveEl, control);

        const entry = {
            limit,
            lastState: null,
            badge,
            row,
            hintId,
            hintEl,
            liveEl,
            ensureMounted: () => {
                const fieldWrapper = typeof control.closest === 'function'
                    ? control.closest('.fi-fo-field, .fi-fo-field-wrp')
                    : null;
                const labelCtn = resolveTalaCounterLabelCtn(control, fieldWrapper);

                cleanupStaleTalaCounterNodes(fieldWrapper ?? control.parentNode, control);

                if (labelCtn) {
                    cleanupStaleTalaCounterNodes(labelCtn, control);
                    if (row.parentNode) {
                        row.remove();
                    }
                    badge.className = 'tala-char-counter';
                    if (badge.parentNode !== labelCtn) {
                        labelCtn.appendChild(badge);
                    }
                } else {
                    const belowAnchor = (typeof control.closest === 'function'
                        ? (control.closest('.fi-fo-field-content-ctn') ?? control.closest('.fi-input-wrp, .fi-fo-textarea'))
                        : null) ?? control;

                    badge.className = 'tala-char-counter tala-char-counter--below';
                    if (badge.parentNode !== row) {
                        row.appendChild(badge);
                    }
                    if (belowAnchor.parentNode && belowAnchor.nextSibling !== row) {
                        belowAnchor.parentNode.insertBefore(row, belowAnchor.nextSibling);
                    }
                }

                const srHost = fieldWrapper ?? (labelCtn ? labelCtn : row);
                if (srHost) {
                    if (hintEl.parentNode !== srHost) {
                        srHost.appendChild(hintEl);
                    }
                    if (liveEl.parentNode !== srHost) {
                        srHost.appendChild(liveEl);
                    }
                }

                ensureTalaAriaDescribedBy(control, hintId);
            },
            sync: ({ announce = false } = {}) => {
                const currentLimit = resolveTalaCharLimit(control) ?? entry.limit;
                entry.limit = currentLimit;

                const expectedHint = `Maximum ${formatTalaCharCount(currentLimit)} characters.`;
                if (hintEl.textContent !== expectedHint) {
                    hintEl.textContent = expectedHint;
                }

                const len = Array.from(String(control.value ?? '')).length;
                const nextState = computeTalaCharState(len, currentLimit);
                const formattedLen = formatTalaCharCount(len);
                const formattedLimit = formatTalaCharCount(currentLimit);

                let badgeText = `${formattedLen} / ${formattedLimit}`;
                if (nextState === 'danger') {
                    badgeText = `${formattedLen} / ${formattedLimit} · Limit reached`;
                } else if (nextState === 'warning') {
                    const remaining = Math.max(0, currentLimit - len);
                    badgeText = `${formattedLen} / ${formattedLimit} · ${formatTalaCharCount(remaining)} left`;
                }

                if (badge.getAttribute('data-tala-counter-state') !== nextState) {
                    badge.setAttribute('data-tala-counter-state', nextState);
                }
                if (badge.textContent !== badgeText) {
                    badge.textContent = badgeText;
                }

                if (announce && entry.lastState !== null && nextState !== entry.lastState) {
                    if (nextState === 'danger') {
                        liveEl.textContent = `Character limit of ${formattedLimit} reached.`;
                    } else if (nextState === 'warning') {
                        const remaining = Math.max(0, currentLimit - len);
                        liveEl.textContent = remaining === 1
                            ? '1 character remaining.'
                            : `${formatTalaCharCount(remaining)} characters remaining.`;
                    } else {
                        liveEl.textContent = '';
                    }
                } else if (! announce && nextState === 'normal' && liveEl.textContent !== '') {
                    liveEl.textContent = '';
                }

                entry.lastState = nextState;
            },
            destroy: () => {
                control.removeEventListener('input', onUserChange);
                control.removeEventListener('change', onUserChange);
                delete control.dataset.talaCounterBound;
                removeTalaAriaDescribedBy(control, hintId);
                badge.remove();
                row.remove();
                hintEl.remove();
                liveEl.remove();
            },
        };

        const onUserChange = () => {
            entry.ensureMounted();
            entry.sync({ announce: true });
        };

        control.dataset.talaCounterBound = 'true';
        talaCharCounterEntries.set(control, entry);

        entry.ensureMounted();
        entry.sync({ announce: false });

        control.addEventListener('input', onUserChange);
        control.addEventListener('change', onUserChange);
    });
};

window.initTalaCharCounters = initTalaCharCounters;

// Lightweight local draft recovery for Public Content create/edit forms.
const initTalaPublicContentDraftRecovery = () => {
    if (! /^\/admin\/public-content\/(public-notices|faq-entries)\/(create|\d+\/edit)$/.test(window.location.pathname)) {
        return;
    }

    const form = document.querySelector('.fi-body form');
    if (! (form instanceof HTMLFormElement) || form.dataset.talaDraftBound === 'true') {
        return;
    }
    form.dataset.talaDraftBound = 'true';

    const storageKey = `tala_public_content_draft:${window.location.pathname}`;
    const readFields = () => {
        const data = {};
        form.querySelectorAll('input[id^="form."], textarea[id^="form."], select[id^="form."], input[id^="data."], textarea[id^="data."], select[id^="data."]').forEach((el) => {
            if (el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement) {
                data[el.id] = el.value;
            }
        });
        return data;
    };

    try {
        const savedRaw = window.localStorage.getItem(storageKey);
        if (savedRaw) {
            const saved = JSON.parse(savedRaw);
            const current = readFields();
            const hasDiff = Object.keys(saved).some((k) => typeof saved[k] === 'string' && saved[k] !== '' && saved[k] !== (current[k] ?? ''));
            if (hasDiff && ! form.querySelector('[data-tala-draft-banner]')) {
                const banner = document.createElement('div');
                banner.setAttribute('data-tala-draft-banner', 'true');
                banner.className = 'mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-900 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-100';
                banner.innerHTML = '<span>Recovered an unsaved local draft from this browser.</span><span class="flex items-center gap-2"><button type="button" data-restore-draft class="font-semibold underline">Restore draft</button><button type="button" data-discard-draft class="text-zinc-600 underline dark:text-zinc-300">Discard</button></span>';
                banner.querySelector('[data-restore-draft]')?.addEventListener('click', () => {
                    Object.entries(saved).forEach(([id, value]) => {
                        const input = document.getElementById(id);
                        if (input instanceof HTMLInputElement || input instanceof HTMLTextAreaElement || input instanceof HTMLSelectElement) {
                            input.value = String(value);
                            input.dispatchEvent(new Event('input', { bubbles: true }));
                            input.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                    });
                    banner.remove();
                });
                banner.querySelector('[data-discard-draft]')?.addEventListener('click', () => {
                    window.localStorage.removeItem(storageKey);
                    banner.remove();
                });
                form.prepend(banner);
            }
        }
    } catch {
        // Ignore storage errors in restricted environments.
    }

    const persistDraft = () => {
        try {
            window.localStorage.setItem(storageKey, JSON.stringify(readFields()));
        } catch {
            // Ignore storage errors.
        }
    };

    const clearDraft = () => {
        try {
            window.localStorage.removeItem(storageKey);
        } catch {
            // Ignore storage errors.
        }
    };

    form.addEventListener('input', persistDraft);
    form.addEventListener('change', persistDraft);
    form.addEventListener('submit', clearDraft);
    form.querySelectorAll('a[href]').forEach((link) => {
        if ((link.textContent ?? '').trim().toLowerCase() === 'cancel') {
            link.addEventListener('click', clearDraft);
        }
    });
};

const TALA_MODAL_SENSITIVE_FIELD_RE = /password|secret|token|otp|mfa|recovery|two_factor|auth_code/i;
const TALA_MODAL_EXCLUDED_INPUT_TYPES = new Set(['password', 'file', 'hidden', 'submit', 'button', 'reset', 'image']);
const talaModalDraftStates = new WeakMap();
let talaModalDraftLifecycleBound = false;

const getTalaModalFieldKey = (el) => {
    const id = typeof el.id === 'string' ? el.id.trim() : '';
    const name = typeof el.name === 'string' ? el.name.trim() : '';
    const wireModel = (
        el.getAttribute?.('wire:model')
        ?? el.getAttribute?.('wire:model.live')
        ?? el.getAttribute?.('wire:model.blur')
        ?? el.getAttribute?.('wire:model.defer')
        ?? ''
    ).trim();

    const baseKey = id || name || wireModel;
    if (! baseKey) {
        return '';
    }

    const tag = (el.tagName ?? '').toUpperCase();
    const type = tag === 'INPUT' ? (el.type ?? el.getAttribute?.('type') ?? 'text').toLowerCase() : '';
    if (type === 'radio' && ! id) {
        return `${baseKey}::${String(el.value ?? '')}`;
    }

    return baseKey;
};

const isEligibleTalaModalField = (el) => {
    if (! el || typeof el !== 'object') {
        return false;
    }

    const tag = (el.tagName ?? '').toUpperCase();
    if (tag !== 'INPUT' && tag !== 'TEXTAREA' && tag !== 'SELECT') {
        return false;
    }

    if (el.disabled || el.readOnly || el.hasAttribute?.('disabled') || el.hasAttribute?.('readonly')) {
        return false;
    }

    if (tag === 'INPUT') {
        const type = (el.type ?? el.getAttribute?.('type') ?? 'text').toLowerCase();
        if (TALA_MODAL_EXCLUDED_INPUT_TYPES.has(type)) {
            return false;
        }
    }

    const autocomplete = (el.getAttribute?.('autocomplete') ?? '').toLowerCase();
    if (autocomplete.includes('password') || autocomplete.includes('one-time-code')) {
        return false;
    }

    const id = typeof el.id === 'string' ? el.id : '';
    const name = typeof el.name === 'string' ? el.name : '';
    const fieldKey = getTalaModalFieldKey(el);

    if (! fieldKey) {
        return false;
    }

    if (
        TALA_MODAL_SENSITIVE_FIELD_RE.test(fieldKey)
        || TALA_MODAL_SENSITIVE_FIELD_RE.test(id)
        || TALA_MODAL_SENSITIVE_FIELD_RE.test(name)
    ) {
        return false;
    }

    return true;
};

const readTalaModalFieldValue = (el) => {
    const tag = (el.tagName ?? '').toUpperCase();
    if (tag === 'INPUT') {
        const type = (el.type ?? el.getAttribute?.('type') ?? 'text').toLowerCase();
        if (type === 'checkbox' || type === 'radio') {
            return Boolean(el.checked);
        }
    }

    if (tag === 'SELECT' && el.multiple && el.options) {
        return Array.from(el.options)
            .filter((opt) => Boolean(opt.selected))
            .map((opt) => String(opt.value ?? ''));
    }

    return String(el.value ?? '');
};

const writeTalaModalFieldValue = (el, value) => {
    const tag = (el.tagName ?? '').toUpperCase();
    if (tag === 'INPUT') {
        const type = (el.type ?? el.getAttribute?.('type') ?? 'text').toLowerCase();
        if (type === 'checkbox' || type === 'radio') {
            el.checked = Boolean(value);
            el.dispatchEvent?.(new Event('input', { bubbles: true }));
            el.dispatchEvent?.(new Event('change', { bubbles: true }));
            return;
        }
    }

    if (tag === 'SELECT' && el.multiple && el.options && Array.isArray(value)) {
        const selectedSet = new Set(value.map((item) => String(item)));
        Array.from(el.options).forEach((opt) => {
            opt.selected = selectedSet.has(String(opt.value ?? ''));
        });
        el.dispatchEvent?.(new Event('input', { bubbles: true }));
        el.dispatchEvent?.(new Event('change', { bubbles: true }));
        return;
    }

    el.value = String(value ?? '');
    el.dispatchEvent?.(new Event('input', { bubbles: true }));
    el.dispatchEvent?.(new Event('change', { bubbles: true }));
};

const readTalaModalFields = (form) => {
    const values = {};
    const fields = form.querySelectorAll?.('input, textarea, select') ?? [];
    fields.forEach((el) => {
        if (! isEligibleTalaModalField(el)) {
            return;
        }
        const key = getTalaModalFieldKey(el);
        if (key) {
            values[key] = readTalaModalFieldValue(el);
        }
    });
    return values;
};

const applyTalaModalFields = (form, values) => {
    const fields = form.querySelectorAll?.('input, textarea, select') ?? [];
    fields.forEach((el) => {
        if (! isEligibleTalaModalField(el)) {
            return;
        }
        const key = getTalaModalFieldKey(el);
        if (key && Object.prototype.hasOwnProperty.call(values, key)) {
            writeTalaModalFieldValue(el, values[key]);
        }
    });
};

const getTalaModalStorageKey = (modal, form) => {
    const heading = (modal.querySelector?.('.fi-modal-heading')?.textContent ?? '').trim().replace(/\s+/g, ' ');
    const formAction = (form.getAttribute?.('wire:submit') ?? form.getAttribute?.('action') ?? '').trim();
    const modalId = (modal.getAttribute?.('id') ?? modal.id ?? '').trim();
    const modalKey = heading || formAction || modalId;

    if (! modalKey) {
        return '';
    }

    return `tala_modal_draft:${window.location.pathname}::${modalKey}`;
};

const removeTalaModalRestoredNotice = (modal) => {
    modal.querySelector?.('[data-tala-modal-restored]')?.remove?.();
};

const mountTalaModalRestoredNotice = (modal, form, state) => {
    if (modal.querySelector?.('[data-tala-modal-restored]')) {
        return;
    }

    const host = modal.querySelector?.('.fi-modal-content') ?? form;
    if (! host || typeof document.createElement !== 'function') {
        return;
    }

    const notice = document.createElement('div');
    notice.setAttribute('data-tala-modal-restored', 'true');
    notice.setAttribute('role', 'status');
    notice.className = 'mb-3 flex items-center justify-between gap-2 rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-1.5 text-xs text-zinc-600 dark:border-zinc-700/70 dark:bg-zinc-900/60 dark:text-zinc-300';

    const label = document.createElement('span');
    label.textContent = 'Restored your unsaved entries from this session.';

    const clearButton = document.createElement('button');
    clearButton.type = 'button';
    clearButton.setAttribute('data-tala-modal-clear', 'true');
    clearButton.className = 'shrink-0 font-semibold text-zinc-700 underline decoration-zinc-400 underline-offset-2 transition hover:text-zinc-900 dark:text-zinc-200 dark:hover:text-white';
    clearButton.textContent = 'Clear';
    clearButton.addEventListener('click', () => {
        try {
            window.sessionStorage?.removeItem(state.storageKey);
        } catch {
            // Ignore storage errors.
        }
        state.suppressPersist = true;
        try {
            applyTalaModalFields(form, state.initialValues);
        } finally {
            state.suppressPersist = false;
        }
        notice.remove();
    });

    notice.appendChild(label);
    notice.appendChild(clearButton);

    if (typeof host.prepend === 'function') {
        host.prepend(notice);
    } else if (typeof host.insertBefore === 'function') {
        host.insertBefore(notice, host.firstChild ?? null);
    }
};

// System-wide silent modal input recovery (tab-scoped sessionStorage, zero "Save draft" UI).
const initTalaModalDraftRecovery = () => {
    if (typeof document?.querySelectorAll !== 'function' || typeof window?.sessionStorage === 'undefined') {
        return;
    }

    if (! talaModalDraftLifecycleBound && typeof window.addEventListener === 'function') {
        talaModalDraftLifecycleBound = true;
        window.addEventListener('close-modal', () => {
            document.querySelectorAll?.('.fi-modal form')?.forEach((form) => {
                if (form.dataset) {
                    form.dataset.talaModalDraftOpen = 'false';
                }
            });
        });
    }

    document.querySelectorAll('.fi-modal').forEach((modal) => {
        const isOpen = modal.classList?.contains('fi-modal-open') ?? false;
        const form = modal.querySelector?.('form');
        if (! form) {
            return;
        }

        if (! isOpen) {
            if (form.dataset) {
                form.dataset.talaModalDraftOpen = 'false';
            }
            removeTalaModalRestoredNotice(modal);
            return;
        }

        if (form.dataset?.talaModalDraftOpen === 'true') {
            return;
        }

        const storageKey = getTalaModalStorageKey(modal, form);
        if (! storageKey) {
            return;
        }

        const initialValues = readTalaModalFields(form);
        if (Object.keys(initialValues).length === 0) {
            return;
        }

        const initialSnapshot = JSON.stringify(initialValues);
        const state = {
            storageKey,
            initialValues,
            initialSnapshot,
            suppressPersist: false,
        };
        talaModalDraftStates.set(form, state);

        if (form.dataset) {
            form.dataset.talaModalDraftOpen = 'true';
        }

        try {
            const savedRaw = window.sessionStorage.getItem(storageKey);
            if (savedRaw) {
                const saved = JSON.parse(savedRaw);
                if (saved && saved.initialSnapshot === initialSnapshot && saved.values && typeof saved.values === 'object') {
                    const hasDiff = Object.keys(saved.values).some(
                        (key) => Object.prototype.hasOwnProperty.call(initialValues, key)
                            && JSON.stringify(saved.values[key]) !== JSON.stringify(initialValues[key]),
                    );
                    if (hasDiff) {
                        state.suppressPersist = true;
                        try {
                            applyTalaModalFields(form, saved.values);
                        } finally {
                            state.suppressPersist = false;
                        }
                        mountTalaModalRestoredNotice(modal, form, state);
                    } else {
                        window.sessionStorage.removeItem(storageKey);
                    }
                } else {
                    window.sessionStorage.removeItem(storageKey);
                }
            }
        } catch {
            // Ignore storage or JSON errors in restricted environments.
        }

        if (form.dataset?.talaModalDraftListenersBound === 'true') {
            return;
        }

        if (form.dataset) {
            form.dataset.talaModalDraftListenersBound = 'true';
        }

        const persist = () => {
            const currentState = talaModalDraftStates.get(form);
            if (! currentState || currentState.suppressPersist) {
                return;
            }
            try {
                const currentValues = readTalaModalFields(form);
                if (JSON.stringify(currentValues) === currentState.initialSnapshot) {
                    window.sessionStorage.removeItem(currentState.storageKey);
                } else {
                    window.sessionStorage.setItem(currentState.storageKey, JSON.stringify({
                        initialSnapshot: currentState.initialSnapshot,
                        values: currentValues,
                    }));
                }
            } catch {
                // Ignore storage errors.
            }
        };

        const clearOnSubmit = () => {
            const currentState = talaModalDraftStates.get(form);
            if (! currentState) {
                return;
            }
            try {
                window.sessionStorage.removeItem(currentState.storageKey);
            } catch {
                // Ignore storage errors.
            }
            removeTalaModalRestoredNotice(modal);
        };

        form.addEventListener('input', persist);
        form.addEventListener('change', persist);
        form.addEventListener('submit', clearOnSubmit);
    });
};

window.initTalaModalDraftRecovery = initTalaModalDraftRecovery;

const isTalaCharCounterOnlyMutation = (mutation) => {
    const isCounterNode = (node) => (
        typeof Element !== 'undefined'
        && node instanceof Element
        && (
            node.classList?.contains('tala-char-counter')
            || node.classList?.contains('tala-char-counter-row')
            || node.classList?.contains('tala-char-counter-sr')
            || node.hasAttribute?.('data-tala-modal-restored')
        )
    );

    if (isCounterNode(mutation?.target)) {
        return true;
    }

    const added = Array.from(mutation?.addedNodes ?? []);
    const removed = Array.from(mutation?.removedNodes ?? []);

    return (added.length > 0 || removed.length > 0)
        && added.every(isCounterNode)
        && removed.every(isCounterNode);
};

const registerTalaCharCounterLivewireHooks = () => {
    if (talaCharCounterLivewireHooksBound) {
        return;
    }

    const hasHook = window?.Livewire && typeof window.Livewire.hook === 'function';
    const hasInterceptMessage = window?.Livewire && typeof window.Livewire.interceptMessage === 'function';

    if (hasHook || hasInterceptMessage) {
        talaCharCounterLivewireHooksBound = true;
        if (hasHook) {
            window.Livewire.hook('morph.updated', () => {
                initTalaCharCounters();
                initTalaModalDraftRecovery();
                scheduleTalaCharMicrotask(() => {
                    initTalaCharCounters();
                    initTalaModalDraftRecovery();
                });
            });
        }
        if (hasInterceptMessage) {
            window.Livewire.interceptMessage(({ onSuccess }) => {
                if (typeof onSuccess === 'function') {
                    onSuccess(({ onRender } = {}) => {
                        const resync = () => scheduleTalaCharMicrotask(() => {
                            initTalaCharCounters();
                            initTalaModalDraftRecovery();
                        });
                        if (typeof onRender === 'function') {
                            onRender(resync);
                        } else {
                            resync();
                        }
                    });
                }
            });
        } else if (hasHook) {
            window.Livewire.hook('commit', ({ succeed }) => {
                if (typeof succeed === 'function') {
                    succeed(() => {
                        scheduleTalaCharMicrotask(() => {
                            initTalaCharCounters();
                            initTalaModalDraftRecovery();
                        });
                    });
                }
            });
        }
    }
};

const attachTalaBodyMutationObserver = () => {
    if (talaCharCounterObserverBound || ! document?.body || typeof MutationObserver !== 'function') {
        return;
    }

    talaCharCounterObserverBound = true;
    new MutationObserver((mutations) => {
        if (Array.isArray(mutations) && mutations.length > 0 && mutations.every(isTalaCharCounterOnlyMutation)) {
            return;
        }
        bootTalaPublicContentEnhancements();
    }).observe(document.body, { childList: true, subtree: true });
};

const bootTalaPublicContentEnhancements = () => {
    if (typeof document?.querySelectorAll !== 'function' || typeof window?.location === 'undefined') {
        return;
    }

    registerTalaCharCounterLivewireHooks();
    attachTalaBodyMutationObserver();
    initTalaInlineSortableTables();
    initTalaCharCounters();
    initTalaPublicContentDraftRecovery();
    initTalaModalDraftRecovery();
};

bootTalaPublicContentEnhancements();
document.addEventListener('DOMContentLoaded', bootTalaPublicContentEnhancements);
document.addEventListener('livewire:init', registerTalaCharCounterLivewireHooks);
document.addEventListener('livewire:navigated', bootTalaPublicContentEnhancements);
document.addEventListener('livewire:morph.updated', () => {
    initTalaCharCounters();
    initTalaModalDraftRecovery();
    scheduleTalaCharMicrotask(() => {
        initTalaCharCounters();
        initTalaModalDraftRecovery();
    });
});
window.addEventListener('open-modal', () => {
    initTalaCharCounters();
    initTalaModalDraftRecovery();
    scheduleTalaCharMicrotask(() => {
        initTalaCharCounters();
        initTalaModalDraftRecovery();
    });
});
