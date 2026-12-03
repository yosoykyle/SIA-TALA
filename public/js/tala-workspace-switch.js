(() => {
    if (window.__talaWorkspaceSwitchInitialized) {
        return;
    }
    window.__talaWorkspaceSwitchInitialized = true;

    const STORAGE_KEY = 'talaRoleSwitchTransition';
    const ROLL_DURATION_MS = 1050;
    const SUBMIT_AFTER_ROLL_MS = 1160;
    const LOAD_CAP_MS = 2500;
    const FONT_CAP_MS = 400;
    const MIN_LOADING_BEAT_MS = 280;
    const LOADING_BEAT_INTERVAL_MS = 2800;
    const SETTLE_HOLD_MS = 560;
    const ARRIVAL_OUT_MS = 480;
    const SAFETY_RESET_MS = 15000;

    // Pacing profiles inspired by tala-solver-stage.js:
    // composed momentum during brief roll -> serene pulse while loading -> calm settle on completion.
    const AMBIENT_PACING = {
        rolling: { glow: 1.75, trinket: 1.65, edge: 1.5 },
        loading: { glow: 1.15, trinket: 1.12, edge: 1.1 },
        settled: { glow: 0.85, trinket: 0.88, edge: 0.8 },
    };

    const TRINKET_MOTIONS = {
        bob: [{ translate: '0 0' }, { translate: '0 -0.65rem' }, { translate: '0 0' }],
        sway: [{ rotate: '-9deg' }, { rotate: '9deg' }, { rotate: '-9deg' }],
        twinkle: [
            { opacity: 0.34, scale: 0.85 },
            { opacity: 0.95, scale: 1.18 },
            { opacity: 0.34, scale: 0.85 },
        ],
        turn: [{ rotate: '0deg' }, { rotate: '360deg' }],
        glide: [
            { translate: '0 0', rotate: '-5deg' },
            { translate: '1.35rem -1.05rem', rotate: '7deg' },
            { translate: '0 0', rotate: '-5deg' },
        ],
    };

    let rollLandTimer = null;
    let submitTimer = null;
    let loadingBeatTimer = null;
    let settleTimer = null;
    let arrivalTimer = null;
    let safetyTimer = null;
    let rollAnimation = null;
    let isDeparting = false;

    const ambient = {
        running: false,
        glows: [],
        trinkets: [],
        edge: null,
        holders: [],
        lags: [],
        vectors: [],
    };

    const isReducedMotion = () => Boolean(
        window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches,
    );

    const getOverlay = () => document.querySelector('[data-tala-role-switch-overlay]');

    const getLabel = (overlay) => overlay?.querySelector('[data-tala-role-switch-label]') ?? null;

    const formatSwitchingLabel = (targetLabel) => (
        targetLabel ? `Switching to ${targetLabel} workspace` : 'Switching workspace'
    );

    const parseReelLabels = (raw) => {
        if (Array.isArray(raw)) {
            return raw.map((item) => String(item || '').trim()).filter(Boolean);
        }
        if (typeof raw === 'string' && raw.trim() !== '') {
            try {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    return parsed.map((item) => String(item || '').trim()).filter(Boolean);
                }
            } catch {
                // Ignore malformed JSON.
            }
        }
        return [];
    };

    const clearStorage = () => {
        try {
            window.sessionStorage?.removeItem(STORAGE_KEY);
        } catch {
            // Ignore storage errors in restricted environments.
        }
    };

    const writeStorage = (details) => {
        try {
            window.sessionStorage?.setItem(
                STORAGE_KEY,
                JSON.stringify({
                    personName: details.personName || '',
                    fromContext: details.fromContext || '',
                    fromLabel: details.fromLabel || '',
                    targetContext: details.targetContext || '',
                    targetLabel: details.targetLabel || '',
                    ts: Date.now(),
                }),
            );
        } catch {
            // Ignore storage errors in restricted environments.
        }
    };

    const readStorage = () => {
        try {
            const raw = window.sessionStorage?.getItem(STORAGE_KEY);
            return raw ? JSON.parse(raw) : null;
        } catch {
            return null;
        }
    };

    const clearSafetyTimer = () => {
        if (safetyTimer !== null) {
            window.clearTimeout(safetyTimer);
            safetyTimer = null;
        }
    };

    const stopLoadingBeats = () => {
        if (loadingBeatTimer !== null) {
            window.clearInterval(loadingBeatTimer);
            loadingBeatTimer = null;
        }
    };

    const stopAmbientMotion = (overlay) => {
        stopLoadingBeats();
        [...ambient.glows, ...ambient.trinkets, ambient.edge].filter(Boolean).forEach((anim) => {
            try {
                anim.cancel();
            } catch {
                // Ignore detached animations.
            }
        });
        ambient.glows = [];
        ambient.trinkets = [];
        ambient.edge = null;
        ambient.holders = [];
        ambient.lags = [];
        ambient.vectors = [];
        ambient.running = false;
        if (overlay?.dataset) {
            delete overlay.dataset.switchWaa;
        }
    };

    const setAmbientPacing = (mode) => {
        const profile = AMBIENT_PACING[mode] || AMBIENT_PACING.settled;
        ambient.glows.forEach((anim) => {
            anim.playbackRate = profile.glow;
        });
        ambient.trinkets.forEach((anim) => {
            anim.playbackRate = profile.trinket;
        });
        if (ambient.edge) {
            ambient.edge.playbackRate = profile.edge;
        }
    };

    const startAmbientMotion = (overlay, mode = 'rolling') => {
        if (! overlay || isReducedMotion() || ambient.running) {
            if (ambient.running) {
                setAmbientPacing(mode);
            }
            return;
        }

        const glowA = overlay.querySelector?.('.tala-role-switch-glow--a');
        const glowB = overlay.querySelector?.('.tala-role-switch-glow--b');
        const glowC = overlay.querySelector?.('.tala-role-switch-glow--c');
        const edge = overlay.querySelector?.('.tala-role-switch-edge');
        const field = overlay.querySelector?.('.tala-role-switch-field');

        if (typeof glowA?.animate !== 'function') {
            return;
        }

        const profile = AMBIENT_PACING[mode] || AMBIENT_PACING.rolling;
        overlay.dataset.switchWaa = 'active';
        ambient.running = true;

        const animA = glowA.animate(
            [{ transform: 'translate(0, 0) scale(1)' }, { transform: 'translate(8.5rem, 6.5rem) scale(1.26)' }],
            { duration: 15000, iterations: Infinity, direction: 'alternate', easing: 'ease-in-out' },
        );
        animA.playbackRate = profile.glow;
        ambient.glows.push(animA);

        if (glowB && typeof glowB.animate === 'function') {
            const animB = glowB.animate(
                [{ transform: 'translate(0, 0) scale(1)' }, { transform: 'translate(-8.5rem, -6rem) scale(1.26)' }],
                { duration: 19500, iterations: Infinity, direction: 'alternate', easing: 'ease-in-out', delay: -5000 },
            );
            animB.playbackRate = profile.glow;
            ambient.glows.push(animB);
        }

        if (glowC && typeof glowC.animate === 'function') {
            const animC = glowC.animate(
                [
                    { transform: 'translate(-2rem, -1.25rem) scale(0.9)' },
                    { transform: 'translate(2rem, 1.25rem) scale(1.18)' },
                ],
                { duration: 9000, iterations: Infinity, direction: 'alternate', easing: 'ease-in-out' },
            );
            animC.playbackRate = profile.glow;
            ambient.glows.push(animC);
        }

        if (edge && typeof edge.animate === 'function') {
            const animEdge = edge.animate(
                [{ opacity: 0.34 }, { opacity: 1 }, { opacity: 0.34 }],
                { duration: 4600, iterations: Infinity, easing: 'ease-in-out' },
            );
            animEdge.playbackRate = profile.edge;
            ambient.edge = animEdge;
        }

        if (field && field.children && field.children.length) {
            const holders = Array.from(field.children);
            const rawVectors = holders.map((holder) => {
                const dx = Number(holder.dataset?.x || 50) - 50;
                const dy = Number(holder.dataset?.y || 48) - 48;
                const dist = Math.hypot(dx, dy) || 1;
                return { dx: dx / dist, dy: dy / dist, dist };
            });
            const furthest = Math.max(...rawVectors.map((v) => v.dist), 0.01);

            ambient.holders = holders;
            ambient.lags = rawVectors.map((v) => v.dist / furthest);
            ambient.vectors = rawVectors;
            ambient.trinkets = holders
                .map((holder, index) => {
                    const inner = holder.firstElementChild;
                    if (! inner || typeof inner.animate !== 'function') {
                        return null;
                    }
                    const motionKey = holder.dataset?.motion || 'bob';
                    const keyframes = TRINKET_MOTIONS[motionKey] || TRINKET_MOTIONS.bob;
                    const anim = inner.animate(keyframes, {
                        duration: (5.8 + (index % 5) * 1.35) * 1000,
                        iterations: Infinity,
                        easing: motionKey === 'turn' ? 'linear' : 'ease-in-out',
                        delay: -index * 420,
                    });
                    anim.playbackRate = profile.trinket;
                    return anim;
                })
                .filter(Boolean);
        }
    };

    const pulseTrinkets = ({ peakScale = 1.24, radialPushPx = 0, upwardLiftPx = 0, duration = 560 } = {}) => {
        if (isReducedMotion() || ! ambient.running || ! ambient.holders.length) {
            return;
        }
        ambient.holders.forEach((holder, index) => {
            if (! holder?.isConnected || typeof holder.animate !== 'function') {
                return;
            }
            const vec = ambient.vectors[index] || { dx: 0, dy: 0 };
            const tx = Math.round(vec.dx * radialPushPx);
            const ty = Math.round(vec.dy * radialPushPx + upwardLiftPx);
            try {
                holder.animate(
                    [
                        { translate: '0 0', scale: 1 },
                        { translate: `${tx}px ${ty}px`, scale: peakScale, offset: 0.36 },
                        { translate: '0 0', scale: 1 },
                    ],
                    {
                        duration,
                        easing: 'cubic-bezier(0.22, 1, 0.36, 1)',
                        delay: (ambient.lags[index] || 0) * 300,
                    },
                );
            } catch {
                // Ignore detached animations.
            }
        });
    };

    const startLoadingBeats = () => {
        stopLoadingBeats();
        if (isReducedMotion() || typeof window.setInterval !== 'function') {
            return;
        }
        // Serene ambient sonar wave synced with the 2.8s expanding center sonar ring.
        pulseTrinkets({ peakScale: 1.16, radialPushPx: -5, duration: 900 });
        loadingBeatTimer = window.setInterval(() => {
            pulseTrinkets({ peakScale: 1.16, radialPushPx: -5, duration: 900 });
        }, LOADING_BEAT_INTERVAL_MS);
    };

    const buildBriefRollStops = (details) => {
        const target = details.targetLabel || 'Workspace';
        const from = details.fromLabel && details.fromLabel !== target ? details.fromLabel : '';

        if (! from) {
            return [target];
        }

        // Only use the user's real authorized roles: at most 2 brief intermediate stops (<= 4 stops total)
        // so it rolls briefly (~0.76s) and lands right on the designated workspace.
        const intermediates = (details.reelLabels || [])
            .filter((label) => label && label !== from && label !== target)
            .slice(0, 2);

        return [from, ...intermediates, target];
    };

    const populateReelItems = (reelEl, items) => {
        if (! reelEl || typeof document.createElement !== 'function') {
            return;
        }
        reelEl.textContent = '';
        items.forEach((text, idx) => {
            const span = document.createElement('span');
            span.className = idx === items.length - 1
                ? 'tala-role-switch-reel__item is-target'
                : 'tala-role-switch-reel__item is-outgoing';
            span.textContent = text;
            reelEl.appendChild(span);
        });
    };

    const runDepartureMiniRoll = (overlay, details) => {
        const reelEl = overlay?.querySelector?.('[data-tala-role-switch-reel]');
        if (! reelEl) {
            return;
        }

        if (rollAnimation) {
            try {
                rollAnimation.cancel();
            } catch {
                // Ignore.
            }
            rollAnimation = null;
        }

        const stops = buildBriefRollStops(details);
        populateReelItems(reelEl, stops);

        const steps = stops.length - 1;
        if (steps <= 0) {
            if (reelEl.style) {
                reelEl.style.transform = 'translateY(0)';
            }
            return;
        }

        const firstItem = reelEl.firstElementChild;
        const measuredRowPx = typeof firstItem?.getBoundingClientRect === 'function'
            ? firstItem.getBoundingClientRect().height
            : 0;
        const endTransform = Number.isFinite(measuredRowPx) && measuredRowPx > 0
            ? `translateY(-${steps * measuredRowPx}px)`
            : `translateY(calc(-${steps} * var(--slot-row-h, 4.75rem)))`;

        if (typeof reelEl.animate === 'function') {
            rollAnimation = reelEl.animate(
                [
                    { transform: 'translateY(0)', filter: 'blur(0px)' },
                    { transform: endTransform, filter: 'blur(0px)' },
                ],
                {
                    duration: ROLL_DURATION_MS,
                    easing: 'cubic-bezier(0.22, 1.03, 0.36, 1)',
                    fill: 'forwards',
                },
            );
        } else if (reelEl.style) {
            reelEl.style.transform = endTransform;
        }
    };

    const mountLandedTarget = (overlay, details) => {
        const reelEl = overlay?.querySelector?.('[data-tala-role-switch-reel]');
        if (! reelEl) {
            return;
        }
        if (rollAnimation) {
            try {
                rollAnimation.cancel();
            } catch {
                // Ignore.
            }
            rollAnimation = null;
        }
        populateReelItems(reelEl, [details.targetLabel || 'Workspace']);
        if (reelEl.style) {
            reelEl.style.transform = 'translateY(0)';
        }
    };

    const populateChrome = (overlay, details, statusText) => {
        const label = getLabel(overlay);
        if (label) {
            label.textContent = formatSwitchingLabel(details.targetLabel);
        }

        const personEl = overlay?.querySelector?.('[data-tala-role-switch-person]');
        const sepEl = overlay?.querySelector?.('[data-tala-role-switch-sep]');
        const statusEl = overlay?.querySelector?.('[data-tala-role-switch-status]');

        if (personEl) {
            personEl.textContent = details.personName || '';
        }
        if (sepEl) {
            sepEl.hidden = ! details.personName;
        }
        if (statusEl && statusText) {
            statusEl.textContent = statusText;
        }
    };

    const resetOverlay = () => {
        if (rollLandTimer !== null) {
            window.clearTimeout(rollLandTimer);
            rollLandTimer = null;
        }
        if (submitTimer !== null) {
            window.clearTimeout(submitTimer);
            submitTimer = null;
        }
        if (settleTimer !== null) {
            window.clearTimeout(settleTimer);
            settleTimer = null;
        }
        if (arrivalTimer !== null) {
            window.clearTimeout(arrivalTimer);
            arrivalTimer = null;
        }
        clearSafetyTimer();
        stopLoadingBeats();

        if (rollAnimation) {
            try {
                rollAnimation.cancel();
            } catch {
                // Ignore.
            }
            rollAnimation = null;
        }

        isDeparting = false;

        const root = document.documentElement;
        delete root.dataset.talaRoleSwitching;
        delete root.dataset.talaRoleTarget;
        delete root.dataset.talaRoleTargetContext;
        delete root.dataset.talaRoleFrom;
        delete root.dataset.talaRoleFromContext;
        delete root.dataset.talaRolePerson;

        const overlay = getOverlay();
        if (overlay) {
            stopAmbientMotion(overlay);
            overlay.hidden = true;
            overlay.dataset.phase = 'idle';
            overlay.dataset.state = 'idle';
            overlay.dataset.settled = 'false';
            overlay.setAttribute('aria-hidden', 'true');
            const label = getLabel(overlay);
            if (label) {
                label.textContent = '';
            }
            const reelEl = overlay.querySelector?.('[data-tala-role-switch-reel]');
            if (reelEl) {
                reelEl.textContent = '';
                if (reelEl.style) {
                    reelEl.style.transform = '';
                }
            }
        }
    };

    const applyRootDetails = (phase, details) => {
        const root = document.documentElement;
        root.dataset.talaRoleSwitching = phase;
        if (details.targetLabel) {
            root.dataset.talaRoleTarget = details.targetLabel;
        }
        if (details.targetContext) {
            root.dataset.talaRoleTargetContext = details.targetContext;
        }
        if (details.fromLabel) {
            root.dataset.talaRoleFrom = details.fromLabel;
        }
        if (details.fromContext) {
            root.dataset.talaRoleFromContext = details.fromContext;
        }
        if (details.personName) {
            root.dataset.talaRolePerson = details.personName;
        }
    };

    const submitNativeForm = (form) => {
        if (
            typeof HTMLFormElement !== 'undefined'
            && HTMLFormElement.prototype
            && typeof HTMLFormElement.prototype.submit === 'function'
        ) {
            HTMLFormElement.prototype.submit.call(form);
            return;
        }

        if (typeof form.submit === 'function') {
            form.submit();
        }
    };

    const armSafetyReset = () => {
        clearSafetyTimer();
        safetyTimer = window.setTimeout(() => {
            clearStorage();
            resetOverlay();
        }, SAFETY_RESET_MS);
    };

    const handleSubmit = (event) => {
        const target = event.target;
        const form = target?.matches?.('[data-tala-workspace-switch-form]')
            ? target
            : target?.closest?.('[data-tala-workspace-switch-form]');

        if (! form || event.defaultPrevented) {
            return;
        }

        if (isReducedMotion()) {
            clearStorage();
            resetOverlay();
            return;
        }

        event.preventDefault();

        if (isDeparting) {
            return;
        }

        isDeparting = true;

        const details = {
            personName: (form.dataset?.personName || form.getAttribute?.('data-person-name') || '').trim(),
            targetLabel: (form.dataset?.targetLabel || form.getAttribute?.('data-target-label') || '').trim(),
            targetContext: (form.dataset?.targetContext || form.getAttribute?.('data-target-context') || '').trim(),
            fromLabel: (form.dataset?.fromLabel || form.getAttribute?.('data-from-label') || '').trim(),
            fromContext: (form.dataset?.fromContext || form.getAttribute?.('data-from-context') || '').trim(),
            reelLabels: parseReelLabels(form.dataset?.reelLabels || form.getAttribute?.('data-reel-labels') || ''),
        };

        writeStorage(details);
        applyRootDetails('departing', details);

        const overlay = getOverlay();
        if (overlay) {
            overlay.hidden = false;
            overlay.removeAttribute('aria-hidden');
            overlay.dataset.phase = 'departing';
            overlay.dataset.state = 'rolling';
            overlay.dataset.settled = 'false';
            populateChrome(overlay, details, 'Switching workspace');
            startAmbientMotion(overlay, 'rolling');
            runDepartureMiniRoll(overlay, details);
            // Subtle upward kinetic lift across all 18 trinkets matching the unhurried upward roll.
            pulseTrinkets({ peakScale: 1.14, upwardLiftPx: -10, duration: 960 });
        }

        // Right as the ~1.05s roll lands on the target account, enter calm shimmer-loading state.
        rollLandTimer = window.setTimeout(() => {
            rollLandTimer = null;
            const activeOverlay = getOverlay();
            if (activeOverlay && document.documentElement.dataset.talaRoleSwitching === 'departing') {
                activeOverlay.dataset.state = 'loading-glow';
                populateChrome(activeOverlay, details, 'Loading workspace');
                setAmbientPacing('loading');
                startLoadingBeats();
            }
        }, ROLL_DURATION_MS - 50);

        // Submit immediately after landing so the active loading shimmer & sonar hold seamlessly during load.
        submitTimer = window.setTimeout(() => {
            submitTimer = null;
            armSafetyReset();
            submitNativeForm(form);
        }, SUBMIT_AFTER_ROLL_MS);
    };

    const waitForWindowLoadCapped = () => {
        if (document.readyState === 'complete') {
            return Promise.resolve();
        }

        return new Promise((resolve) => {
            let settled = false;
            const finish = () => {
                if (settled) {
                    return;
                }
                settled = true;
                window.removeEventListener('load', finish);
                window.clearTimeout(timerId);
                resolve();
            };

            const timerId = window.setTimeout(finish, LOAD_CAP_MS);
            window.addEventListener('load', finish, { once: true });
        });
    };

    const waitForFontsCapped = () => {
        const fontsReady = document.fonts?.ready;
        if (! fontsReady || typeof fontsReady.then !== 'function') {
            return Promise.resolve();
        }

        return Promise.race([
            fontsReady.catch(() => {}),
            new Promise((resolve) => {
                window.setTimeout(resolve, FONT_CAP_MS);
            }),
        ]);
    };

    const waitForTwoFrames = () => {
        if (typeof window.requestAnimationFrame !== 'function') {
            return Promise.resolve();
        }

        return new Promise((resolve) => {
            window.requestAnimationFrame(() => {
                window.requestAnimationFrame(resolve);
            });
        });
    };

    const runArrivalPhase = () => {
        const root = document.documentElement;
        if (root.dataset.talaRoleSwitching !== 'arriving') {
            return;
        }

        if (isReducedMotion()) {
            clearStorage();
            resetOverlay();
            return;
        }

        const stored = readStorage();
        const details = {
            personName: (root.dataset.talaRolePerson || stored?.personName || '').trim(),
            targetLabel: (root.dataset.talaRoleTarget || stored?.targetLabel || '').trim(),
            targetContext: (root.dataset.talaRoleTargetContext || stored?.targetContext || '').trim(),
            fromLabel: (root.dataset.talaRoleFrom || stored?.fromLabel || '').trim(),
            fromContext: (root.dataset.talaRoleFromContext || stored?.fromContext || '').trim(),
        };

        applyRootDetails('arriving', details);

        const overlay = getOverlay();
        if (overlay) {
            overlay.hidden = false;
            overlay.removeAttribute('aria-hidden');
            overlay.dataset.phase = 'arriving';
            overlay.dataset.state = 'loading-glow';
            overlay.dataset.settled = 'false';
            populateChrome(overlay, details, 'Loading workspace');
            startAmbientMotion(overlay, 'loading');
            mountLandedTarget(overlay, details);
            startLoadingBeats();
        }

        // Keep kinetic shimmer + sonar gliding calmly while loading (minimum 280ms grace on fast local loads so nothing snaps).
        const minBeat = new Promise((resolve) => {
            window.setTimeout(resolve, MIN_LOADING_BEAT_MS);
        });

        Promise.all([waitForWindowLoadCapped(), waitForFontsCapped(), minBeat])
            .then(() => waitForTwoFrames())
            .then(() => {
                if (root.dataset.talaRoleSwitching !== 'arriving') {
                    return;
                }

                stopLoadingBeats();
                root.dataset.talaRoleSwitching = 'revealing';
                const activeOverlay = getOverlay();
                if (activeOverlay) {
                    activeOverlay.dataset.phase = 'revealing';
                    activeOverlay.dataset.state = 'settled';
                    activeOverlay.dataset.settled = 'true';
                    populateChrome(activeOverlay, details, 'Workspace ready');
                }
                setAmbientPacing('settled');
                // Graceful outward starburst push + scale ripple clearing the stage for the new workspace.
                pulseTrinkets({ peakScale: 1.3, radialPushPx: 14, duration: 720 });

                settleTimer = window.setTimeout(() => {
                    settleTimer = null;
                    if (root.dataset.talaRoleSwitching !== 'revealing') {
                        return;
                    }

                    clearStorage();
                    root.dataset.talaRoleSwitching = 'leaving';

                    const leavingOverlay = getOverlay();
                    if (leavingOverlay) {
                        leavingOverlay.dataset.phase = 'leaving';
                    }

                    arrivalTimer = window.setTimeout(() => {
                        arrivalTimer = null;
                        resetOverlay();
                    }, ARRIVAL_OUT_MS);
                }, SETTLE_HOLD_MS);
            });
    };

    const isBackForwardNavigation = () => {
        try {
            const entries = window.performance?.getEntriesByType?.('navigation');
            return Array.isArray(entries) && entries[0]?.type === 'back_forward';
        } catch {
            return false;
        }
    };

    const handlePageShow = (event) => {
        if (event?.persisted || isBackForwardNavigation()) {
            clearStorage();
            resetOverlay();
        }
    };

    document.addEventListener('submit', handleSubmit);
    window.addEventListener('pageshow', handlePageShow);

    runArrivalPhase();
})();
