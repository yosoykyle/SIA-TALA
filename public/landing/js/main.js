/* TALA public landing interactions. Requires the locally served Bootstrap 5.3 bundle. */

const initPublicLanding = () => {
    if (document.documentElement?.dataset?.talaLandingInitialized === 'true') {
        return;
    }

    if (document.documentElement?.dataset) {
        document.documentElement.dataset.talaLandingInitialized = 'true';
    }

    const colorScheme = window.matchMedia('(prefers-color-scheme: dark)');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const forcedColors = window.matchMedia('(forced-colors: active)');
    const scrollButton = document.querySelector('.btn-scroll-top');
    const skipLink = document.querySelector('.tala-skip-link');
    const ambientStage = document.querySelector?.('.landing-ambient-stage') ?? null;
    const bottomBlurStrip = document.querySelector?.('.bottom-blur-strip') ?? null;
    const heroContainer = document.querySelector?.('.hero-section .hero-container') ?? null;
    const nowMs = () => window.performance?.now?.() ?? Date.now();
    let isSheetDragging = false;
    let scheduleScrollButtonUpdate = () => {};
    let scheduleScrollProgress = () => {};
    let scheduleNavbarContrastUpdate = () => {};

    skipLink?.addEventListener('click', () => {
        window.requestAnimationFrame(() => {
            document.getElementById(skipLink.hash.slice(1))?.focus({ preventScroll: true });
        });
    });

    if (scrollButton) {
        const interactiveRegions = [document.querySelector('iframe.institution-map')].filter(Boolean);
        let cachedButtonMetrics = null;
        let scrollButtonFrame = null;
        let scrollButtonTimer = null;
        let lastScrollButtonCheckAt = 0;

        const refreshScrollButtonMetrics = () => {
            const buttonBounds = scrollButton.getBoundingClientRect?.();

            if (!buttonBounds) {
                cachedButtonMetrics = null;
                return;
            }

            const computedBottom = typeof window.getComputedStyle === 'function'
                ? parseFloat(window.getComputedStyle(scrollButton).bottom)
                : NaN;
            const buttonBottom = Number.isFinite(computedBottom)
                ? (window.innerHeight || 800) - computedBottom
                : (window.innerHeight || 800) - 28;

            cachedButtonMetrics = {
                left: buttonBounds.left,
                right: buttonBounds.right,
                height: buttonBounds.height,
                buttonBottom,
            };
        };

        const updateScrollButton = () => {
            const scrollY = window.scrollY || 0;

            if (scrollY <= 300) {
                scrollButton.classList.toggle('visible', false);
                return;
            }

            if (!cachedButtonMetrics) {
                refreshScrollButtonMetrics();
            }

            const metrics = cachedButtonMetrics;
            const overlapsInteractiveRegion = metrics
                ? interactiveRegions.some((region) => {
                    const regionBounds = region.getBoundingClientRect();

                    return regionBounds.right > metrics.left
                        && regionBounds.left < metrics.right
                        && regionBounds.bottom > metrics.buttonBottom - metrics.height
                        && regionBounds.top < metrics.buttonBottom;
                })
                : false;

            scrollButton.classList.toggle('visible', !overlapsInteractiveRegion);
        };

        const runScrollButtonFrame = () => {
            lastScrollButtonCheckAt = nowMs();

            if (typeof window.requestAnimationFrame === 'function') {
                if (scrollButtonFrame !== null) {
                    return;
                }

                scrollButtonFrame = window.requestAnimationFrame(() => {
                    scrollButtonFrame = null;
                    updateScrollButton();
                });
            } else {
                updateScrollButton();
            }
        };

        scheduleScrollButtonUpdate = ({ immediate = false } = {}) => {
            if (isSheetDragging && !immediate) {
                return;
            }

            if (immediate) {
                if (scrollButtonTimer !== null) {
                    window.clearTimeout?.(scrollButtonTimer);
                    scrollButtonTimer = null;
                }
                refreshScrollButtonMetrics();
                updateScrollButton();
                return;
            }

            if (typeof window.setTimeout === 'function') {
                const elapsed = nowMs() - lastScrollButtonCheckAt;

                if (elapsed >= 120) {
                    runScrollButtonFrame();
                }

                if (scrollButtonTimer !== null) {
                    window.clearTimeout(scrollButtonTimer);
                }

                scrollButtonTimer = window.setTimeout(() => {
                    scrollButtonTimer = null;
                    if (!isSheetDragging) {
                        runScrollButtonFrame();
                    }
                }, 120);
                return;
            }

            runScrollButtonFrame();
        };

        scrollButton.addEventListener('click', () => {
            document.getElementById('main-content')?.focus({ preventScroll: true });
            window.scrollTo({
                top: 0,
                behavior: reducedMotion.matches ? 'auto' : 'smooth'
            });
        });

        window.addEventListener('scroll', () => scheduleScrollButtonUpdate(), { passive: true });
        window.addEventListener('resize', () => scheduleScrollButtonUpdate({ immediate: true }));
        refreshScrollButtonMetrics();
        updateScrollButton();
    }

    const clearRequestedModalUrl = (requestedModal) => {
        const currentUrl = new URL(window.location.href);
        const hadModalParam = currentUrl.searchParams.has('modal');
        const hadSupportHash = requestedModal === 'support' && currentUrl.hash === '#support';

        if (!hadModalParam && !hadSupportHash) {
            return;
        }

        currentUrl.searchParams.delete('modal');

        if (hadSupportHash) {
            currentUrl.hash = '';
        }

        window.history.replaceState(
            window.history.state,
            '',
            `${currentUrl.pathname}${currentUrl.search}${currentUrl.hash}`
        );
    };

    const revealRequestedModal = () => {
        const requestedModal = window.location.hash === '#support'
            ? 'support'
            : new URLSearchParams(window.location.search).get('modal');

        if (!['privacy', 'accessibility', 'support'].includes(requestedModal) || !window.bootstrap?.Modal) {
            return;
        }

        const modalElement = document.getElementById(`${requestedModal}Modal`);

        if (modalElement) {
            clearRequestedModalUrl(requestedModal);
            window.bootstrap.Modal.getOrCreateInstance(modalElement).show();

            modalElement.addEventListener('hidden.bs.modal', () => {
                clearRequestedModalUrl(requestedModal);
            }, { once: true });
        }
    };

    window.addEventListener('hashchange', revealRequestedModal);
    revealRequestedModal();

    const replaceProgramParameter = (programId) => {
        const currentUrl = new URL(window.location.href);

        if (programId) {
            currentUrl.searchParams.set('program', programId);
        } else {
            currentUrl.searchParams.delete('program');
        }

        window.history.replaceState(window.history.state, '', `${currentUrl.pathname}${currentUrl.search}${currentUrl.hash}`);
    };

    const bindProgramDetailModal = (modalElement) => {
        if (!modalElement || modalElement.dataset?.talaModalBound === 'true') {
            return;
        }

        if (modalElement.dataset) {
            modalElement.dataset.talaModalBound = 'true';
        }

        const programId = modalElement.dataset?.programDetailModal;

        modalElement.addEventListener?.('shown.bs.modal', () => replaceProgramParameter(programId));
        modalElement.addEventListener?.('hidden.bs.modal', () => {
            replaceProgramParameter(null);
            document.querySelector(`[data-program-read-more="${programId}"]`)?.focus({ preventScroll: true });
        });
    };

    document.querySelectorAll('[data-program-detail-modal]').forEach(bindProgramDetailModal);

    const requestedProgramModal = new URLSearchParams(window.location.search).get('program');
    const requestedProgramElement = requestedProgramModal
        ? document.getElementById(`programDetailModal-${requestedProgramModal}`)
        : null;

    if (requestedProgramElement && window.bootstrap?.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(requestedProgramElement).show();
    }

    const navbar = document.querySelector('.navbar');
    const navbarBar = navbar?.querySelector('[data-navbar-bar], .container') ?? null;
    const navigation = document.getElementById('navbarNav');
    const navigationToggle = navbar?.querySelector('.navbar-toggler');

    let cachedNavbarHeight = 80;
    let cachedNavbarBottom = 80;

    const updateNavbarHeight = () => {
        if (navigation?.classList.contains('show') && !navbarBar) {
            return;
        }

        const target = navbarBar ?? navbar;
        const rect = target?.getBoundingClientRect?.();
        const height = rect?.height;

        if (height) {
            cachedNavbarHeight = height;
            cachedNavbarBottom = navbar?.getBoundingClientRect?.().bottom ?? height;
            document.documentElement?.style?.setProperty?.('--tala-navbar-height', `${height}px`);
        }
    };

    updateNavbarHeight();
    window.addEventListener('resize', updateNavbarHeight);

    const closeNavigation = () => {
        if (navigation && window.bootstrap?.Collapse) {
            window.bootstrap.Collapse.getOrCreateInstance(navigation, { toggle: false }).hide();
        }
    };

    if (navigation && navigationToggle && window.bootstrap?.Collapse) {
        let navigationDestination = null;

        navigation.addEventListener('shown.bs.collapse', () => {
            navigationToggle.setAttribute('aria-label', 'Close navigation menu');
            navigation.querySelector('a[href]')?.focus({ preventScroll: true });
        });
        navigation.addEventListener('hidden.bs.collapse', () => {
            updateNavbarHeight();
            navigationToggle.setAttribute('aria-label', 'Open navigation menu');

            if (navigationDestination) {
                navigationDestination.setAttribute('tabindex', '-1');
                navigationDestination.focus({ preventScroll: true });
                navigationDestination = null;
            } else if (navigation.contains(document.activeElement)) {
                navigationToggle.focus({ preventScroll: true });
            }
        });
        navigation.addEventListener('click', (event) => {
            const link = event.target.closest('a[href^="#"]');

            if (!link || !navigation.classList.contains('show')) {
                return;
            }

            navigationDestination = document.getElementById(link.hash.slice(1));

            closeNavigation();
        });
        navbar.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && navigation.classList.contains('show') && !navbar.querySelector('.dropdown-menu.show')) {
                event.preventDefault?.();
                closeNavigation();
                navigationToggle.focus();
            }
        });
    }

    const navigationLinks = navigation ? [...navigation.querySelectorAll('a[href^="#"]')] : [];
    const navTrack = navigation?.querySelector?.('.landing-nav-track') ?? null;
    const navList = navigation?.querySelector?.('.navbar-nav') ?? null;
    const navIndicator = navTrack?.querySelector?.('[data-nav-indicator]')
        ?? navList?.querySelector?.('[data-nav-indicator]')
        ?? null;
    const indicatorContainer = navTrack ?? navList;
    let hoveredNavLink = null;

    const updateNavIndicator = () => {
        if (!indicatorContainer || !navIndicator) {
            return;
        }

        const isDesktop = typeof window.innerWidth !== 'number' || window.innerWidth >= 992;
        if (!isDesktop || navigation?.classList?.contains('show')) {
            navIndicator.style.opacity = '0';
            return;
        }

        const activeLink = hoveredNavLink
            ?? navigationLinks.find((link) => link.getAttribute?.('aria-current') === 'location' || link.attributes?.has?.('aria-current'))
            ?? null;

        if (!activeLink || !indicatorContainer.getBoundingClientRect || !activeLink.getBoundingClientRect) {
            navIndicator.style.opacity = '0';
            return;
        }

        const listRect = indicatorContainer.getBoundingClientRect();
        const linkRect = activeLink.getBoundingClientRect();

        if (linkRect.width > 0) {
            const x = linkRect.left - listRect.left;
            navIndicator.style.transform = `translateX(${x}px)`;
            navIndicator.style.width = `${linkRect.width}px`;
            navIndicator.style.opacity = '1';
        } else {
            navIndicator.style.opacity = '0';
        }
    };

    if (indicatorContainer && navIndicator) {
        let indicatorFrame = null;
        const scheduleNavIndicatorUpdate = () => {
            if (indicatorFrame !== null || typeof window.requestAnimationFrame !== 'function') {
                if (typeof window.requestAnimationFrame !== 'function') {
                    updateNavIndicator();
                }
                return;
            }

            indicatorFrame = window.requestAnimationFrame(() => {
                indicatorFrame = null;
                updateNavIndicator();
            });
        };

        indicatorContainer.addEventListener?.('pointerover', (event) => {
            const link = event.target?.closest?.('a[href^="#"]');
            if (link && navigationLinks.includes(link)) {
                hoveredNavLink = link;
                updateNavIndicator();
            }
        });
        indicatorContainer.addEventListener?.('pointerleave', () => {
            hoveredNavLink = null;
            updateNavIndicator();
        });
        window.addEventListener('resize', scheduleNavIndicatorUpdate);
    }

    const pageSections = [...document.querySelectorAll('main section[id]')];
    const hasStaticSectionOffsets = typeof window.scrollY === 'number'
        && pageSections.length > 0
        && pageSections.every((section) => typeof section.offsetTop === 'number' && typeof section.getBoundingClientRect === 'function');
    let cachedSectionTops = null;
    let lastActiveHash = null;

    const refreshSectionOffsets = () => {
        if (!hasStaticSectionOffsets) {
            cachedSectionTops = null;
            return;
        }

        const scrollY = window.scrollY || 0;
        cachedSectionTops = pageSections.map((section) => ({
            id: section.id,
            top: section.id === 'top' ? 0 : section.getBoundingClientRect().top + scrollY,
        }));
    };

    refreshSectionOffsets();

    const updateActiveNavigation = ({ force = false } = {}) => {
        let currentSection = null;

        if (cachedSectionTops) {
            const scrollY = window.scrollY || 0;
            const boundary = cachedNavbarBottom + 40;
            currentSection = cachedSectionTops
                .filter((section) => (section.id === 'top' ? 0 : section.top - scrollY) <= boundary)
                .at(-1) ?? cachedSectionTops[0];
        } else {
            const boundary = (navbar?.getBoundingClientRect().bottom ?? 0) + 40;
            currentSection = pageSections.filter((section) => section.getBoundingClientRect().top <= boundary).at(-1)
                ?? pageSections[0];
        }

        const currentHash = currentSection?.id === 'top'
            ? (window.location.hash === '#notices' ? '#notices' : '')
            : currentSection ? `#${currentSection.id}` : '';

        if (force || currentHash !== lastActiveHash) {
            lastActiveHash = currentHash;

            navigationLinks.forEach((link) => {
                if (link.hash === currentHash) {
                    link.setAttribute('aria-current', 'location');
                } else {
                    link.removeAttribute('aria-current');
                }
            });

            updateNavIndicator();
        }
    };

    const contrastTargets = navbar
        ? [...navbar.querySelectorAll('[data-navbar-contrast-target]')].filter(
            (target) => !target.closest?.('.landing-nav-track')
        )
        : [];
    const canSampleContrast = Boolean(navbar && contrastTargets.length && document.elementsFromPoint);
    let contrastFrame = null;
    let contrastTimer = null;
    let lastContrastSampleAt = 0;

    const foregroundFor = (target) => {
        const bounds = target.getBoundingClientRect();

        if (bounds.width === 0 || bounds.height === 0) {
            return null;
        }

        const sampleX = Math.min(
            window.innerWidth - 1,
            Math.max(0, bounds.left + (bounds.width / 2))
        );
        const sampleY = Math.min(
            window.innerHeight - 1,
            Math.max(0, bounds.top + (bounds.height / 2))
        );
        const surface = document.elementsFromPoint(sampleX, sampleY)
            .filter((element) => !navbar.contains(element))
            .map((element) => element.closest('iframe.institution-map, [data-navbar-contrast-surface]'))
            .find((element) => element);
        const surfaceTone = surface?.matches('iframe.institution-map')
            ? 'light'
            : surface?.getAttribute('data-navbar-contrast-surface') ?? 'dark';
        const isLightSurface = surfaceTone === 'light'
            || (
                surfaceTone === 'theme'
                && document.documentElement.getAttribute('data-bs-theme') !== 'dark'
            );

        return isLightSurface ? 'black' : 'white';
    };

    const runNavbarContrastAndSpy = ({ forceNav = false } = {}) => {
        updateActiveNavigation({ force: forceNav });

        if (!canSampleContrast) {
            return;
        }

        contrastTargets.forEach((target) => {
            const foreground = foregroundFor(target);

            if (foreground) {
                target.setAttribute('data-navbar-foreground', foreground);
            }
        });
    };

    const queueContrastFrame = ({ forceNav = false } = {}) => {
        lastContrastSampleAt = nowMs();

        if (typeof window.requestAnimationFrame !== 'function') {
            runNavbarContrastAndSpy({ forceNav });
            return;
        }

        if (contrastFrame !== null) {
            return;
        }

        contrastFrame = window.requestAnimationFrame(() => {
            contrastFrame = null;
            runNavbarContrastAndSpy({ forceNav });
        });
    };

    scheduleNavbarContrastUpdate = ({ forceNav = false, immediate = false } = {}) => {
        if (isSheetDragging && !immediate) {
            return;
        }

        if (immediate || typeof window.setTimeout !== 'function') {
            if (contrastTimer !== null) {
                window.clearTimeout?.(contrastTimer);
                contrastTimer = null;
            }
            queueContrastFrame({ forceNav });
            return;
        }

        const elapsed = nowMs() - lastContrastSampleAt;

        if (elapsed >= 120) {
            queueContrastFrame({ forceNav });
        }

        if (contrastTimer !== null) {
            window.clearTimeout(contrastTimer);
        }

        contrastTimer = window.setTimeout(() => {
            contrastTimer = null;
            if (!isSheetDragging) {
                queueContrastFrame({ forceNav });
            }
        }, 120);
    };

    if (canSampleContrast) {
        window.addEventListener('load', () => {
            updateNavbarHeight();
            refreshSectionOffsets();
            scheduleNavbarContrastUpdate({ forceNav: true, immediate: true });
        });
        window.addEventListener('resize', () => {
            refreshSectionOffsets();
            scheduleNavbarContrastUpdate({ forceNav: true, immediate: true });
        });
        navbar.addEventListener('shown.bs.collapse', () => scheduleNavbarContrastUpdate({ immediate: true }));
        navbar.addEventListener('hidden.bs.collapse', () => scheduleNavbarContrastUpdate({ immediate: true }));
        navbar.addEventListener('shown.bs.dropdown', () => scheduleNavbarContrastUpdate({ immediate: true }));
        navbar.addEventListener('hidden.bs.dropdown', () => scheduleNavbarContrastUpdate({ immediate: true }));
        scheduleNavbarContrastUpdate({ forceNav: true, immediate: true });
    } else {
        updateActiveNavigation({ force: true });
        window.addEventListener('resize', () => {
            refreshSectionOffsets();
            updateActiveNavigation({ force: true });
        });
    }

    window.addEventListener('hashchange', () => {
        updateActiveNavigation({ force: true });
    });
    window.addEventListener('scroll', () => scheduleNavbarContrastUpdate(), { passive: true });

    let themeTransitionTimer = null;

    const applyThemeDom = (isDark) => {
        const theme = isDark ? 'dark' : 'light';

        document.documentElement?.setAttribute?.('data-bs-theme', theme);
        document.documentElement?.classList?.toggle?.('dark', isDark);

        if (document.documentElement?.style) {
            document.documentElement.style.colorScheme = theme;
        }

        if (canSampleContrast) {
            scheduleNavbarContrastUpdate({ immediate: true });
        }
    };

    const applyTheme = (isDark, { animate = false } = {}) => {
        const root = document.documentElement;

        if (!animate || reducedMotion.matches) {
            applyThemeDom(isDark);
            return;
        }

        if (typeof document.startViewTransition === 'function') {
            root?.classList?.add?.('is-theme-view-transition');
            try {
                const transition = document.startViewTransition(() => {
                    applyThemeDom(isDark);
                });
                const cleanup = () => {
                    root?.classList?.remove?.('is-theme-view-transition');
                };
                if (typeof transition?.finished?.then === 'function') {
                    transition.finished.then(cleanup, cleanup);
                } else {
                    cleanup();
                }
            } catch {
                root?.classList?.remove?.('is-theme-view-transition');
                applyThemeDom(isDark);
            }
            return;
        }

        if (themeTransitionTimer !== null) {
            window.clearTimeout?.(themeTransitionTimer);
            themeTransitionTimer = null;
        }

        root?.classList?.add?.('is-theme-transitioning');
        applyThemeDom(isDark);

        if (typeof window.setTimeout === 'function') {
            themeTransitionTimer = window.setTimeout(() => {
                themeTransitionTimer = null;
                root?.classList?.remove?.('is-theme-transitioning');
            }, 380);
        } else {
            root?.classList?.remove?.('is-theme-transitioning');
        }
    };

    const readStoredTheme = () => {
        try {
            const stored = window.localStorage?.getItem?.('theme');
            return stored === 'dark' || stored === 'light' ? stored : null;
        } catch {
            return null;
        }
    };

    const resolveEffectiveDark = (systemMatches = colorScheme.matches) => {
        const stored = readStoredTheme();
        if (stored === 'dark') {
            return true;
        }
        if (stored === 'light') {
            return false;
        }
        return Boolean(systemMatches);
    };

    applyTheme(resolveEffectiveDark(colorScheme.matches));

    colorScheme.addEventListener('change', (event) => {
        if (readStoredTheme() === null) {
            applyTheme(Boolean(event.matches), { animate: true });
        }
    });

    window.addEventListener('storage', (event) => {
        if (event && event.key !== null && event.key !== 'theme') {
            return;
        }
        applyTheme(resolveEffectiveDark(colorScheme.matches), { animate: true });
    });

    const spotlightCards = [...document.querySelectorAll('[data-spotlight]')];
    const hasHoverPointer = window.matchMedia('(hover: hover)').matches;
    const allowsMotion = window.matchMedia('(prefers-reduced-motion: no-preference)').matches;

    if (spotlightCards.length && hasHoverPointer && allowsMotion) {
        const cardRects = new WeakMap();
        let spotlightScrollGen = 0;

        if ('ResizeObserver' in window) {
            const resizeObserver = new window.ResizeObserver((entries) => {
                entries.forEach((entry) => {
                    cardRects.set(entry.target, {
                        rect: entry.target.getBoundingClientRect(),
                        gen: spotlightScrollGen,
                    });
                });
            });

            spotlightCards.forEach((card) => resizeObserver.observe(card));
        }

        window.addEventListener('scroll', () => {
            spotlightScrollGen += 1;
        }, { passive: true });

        spotlightCards.forEach((card) => {
            card.addEventListener('pointerenter', () => {
                cardRects.set(card, {
                    rect: card.getBoundingClientRect(),
                    gen: spotlightScrollGen,
                });
            });

            card.addEventListener('pointermove', (event) => {
                let entry = cardRects.get(card);

                if (!entry || entry.gen !== spotlightScrollGen) {
                    entry = {
                        rect: card.getBoundingClientRect(),
                        gen: spotlightScrollGen,
                    };
                    cardRects.set(card, entry);
                }

                const { rect } = entry;

                if (rect.width > 0 && rect.height > 0) {
                    const x = ((event.clientX - rect.left) / rect.width) * 100;
                    const y = ((event.clientY - rect.top) / rect.height) * 100;
                    card.style?.setProperty?.('--mouse-x', `${x.toFixed(1)}%`);
                    card.style?.setProperty?.('--mouse-y', `${y.toFixed(1)}%`);
                }
            });
        });
    }

    const copyResetTimers = new WeakMap();
    const showCopyFeedback = (button, feedback, message, succeeded) => {
        const existingTimer = copyResetTimers.get(button);

        if (existingTimer) {
            window.clearTimeout?.(existingTimer);
        }

        button.classList?.toggle?.('is-copied', succeeded);

        if (feedback) {
            feedback.textContent = feedback.textContent === message ? `${message}\u00A0` : message;
        }

        const timer = window.setTimeout?.(() => {
            button.classList?.toggle?.('is-copied', false);

            if (feedback) {
                feedback.textContent = '';
            }

            copyResetTimers.delete(button);
        }, 2000);

        if (timer) {
            copyResetTimers.set(button, timer);
        }
    };

    const handleCopyCommand = (button) => {
        const targetId = button.getAttribute?.('commandfor');
        const target = targetId ? document.getElementById(targetId) : null;
        const text = (target?.textContent ?? '').trim();

        if (!text) {
            return;
        }

        const wrapper = button.closest?.('.copy-control') ?? button.parentElement;
        const feedback = wrapper?.querySelector?.('[data-copy-feedback], [role="status"]') ?? null;
        const clipboard = window.navigator?.clipboard ?? (typeof navigator !== 'undefined' ? navigator.clipboard : null);

        if (!clipboard?.writeText) {
            showCopyFeedback(button, feedback, 'Copy failed', false);
            return;
        }

        Promise.resolve(clipboard.writeText(text))
            .then(() => showCopyFeedback(button, feedback, 'Copied', true))
            .catch(() => showCopyFeedback(button, feedback, 'Copy failed', false));
    };

    document.addEventListener('command', (event) => {
        if (event.command !== '--copy') {
            return;
        }

        const button = event.source?.closest?.('[command="--copy"]') ?? event.target?.closest?.('[command="--copy"]');

        if (button) {
            handleCopyCommand(button);
        }
    }, true);

    if (!('CommandEvent' in window)) {
        document.addEventListener('click', (event) => {
            const button = event.target?.closest?.('button[command="--copy"]');

            if (button) {
                handleCopyCommand(button);
            }
        });
    }

    const supportsScrollTimeline = typeof CSS !== 'undefined'
        && typeof CSS.supports === 'function'
        && CSS.supports('(animation-timeline: view()) and (animation-range: entry)');
    const parallaxTarget = ambientStage ?? document.documentElement;
    const blurStripTarget = bottomBlurStrip ?? document.documentElement;
    const heroProgressTarget = heroContainer ?? document.documentElement;

    const scrollToTopDestination = ({ updateHistory = true, hash = '#top' } = {}) => {
        window.scrollTo?.({
            top: 0,
            left: 0,
            behavior: reducedMotion.matches ? 'auto' : 'smooth'
        });

        if (updateHistory && window.history?.replaceState && window.location?.pathname !== undefined) {
            window.history.replaceState(
                window.history.state,
                '',
                `${window.location.pathname}${window.location.search ?? ''}${hash}`
            );
        }
    };

    document.addEventListener('click', (event) => {
        const homeLink = event.target?.closest?.('a[data-landing-home-link]');
        if (homeLink) {
            if (event.defaultPrevented || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            const currentPathname = window.location?.pathname ?? '/';
            if (!homeLink.pathname || homeLink.pathname === currentPathname) {
                event.preventDefault?.();
                if (navigation?.classList?.contains?.('show')) {
                    closeNavigation();
                }
                scrollToTopDestination({ updateHistory: true, hash: '' });
                updateActiveNavigation({ force: true });
                return;
            }
        }

        const topLink = event.target?.closest?.('a[href="#top"]');

        if (!topLink) {
            return;
        }

        event.preventDefault?.();
        scrollToTopDestination({ updateHistory: true, hash: '#top' });
    });

    window.addEventListener('hashchange', () => {
        if (window.location.hash === '#top') {
            scrollToTopDestination({ updateHistory: false });
        }
    });

    let cachedViewportWidth = window.innerWidth || 1;
    let cachedViewportHeight = window.innerHeight || 800;
    let cachedMaxScroll = Math.max(1, (document.documentElement?.scrollHeight ?? cachedViewportHeight) - cachedViewportHeight);
    let lastScrollProgress = '';
    let lastBottomBlurOpacity = '';
    let lastHeroProgress = '';

    const refreshScrollDimensions = () => {
        cachedViewportWidth = window.innerWidth || 1;
        cachedViewportHeight = window.innerHeight || 800;
        cachedMaxScroll = Math.max(1, (document.documentElement?.scrollHeight ?? cachedViewportHeight) - cachedViewportHeight);
    };

    if ('ResizeObserver' in window && document.documentElement) {
        const docResizeObserver = new window.ResizeObserver(() => {
            refreshScrollDimensions();
            refreshSectionOffsets();
        });
        docResizeObserver.observe(document.documentElement);
        if (document.body) {
            docResizeObserver.observe(document.body);
        }
    }

    const updateScrollProgress = () => {
        const scrollY = window.scrollY || 0;
        const scrollProgress = Math.min(1, Math.max(0, scrollY / cachedMaxScroll)).toFixed(4);
        const bottomBlurOpacity = Math.min(1, Math.max(0, (scrollY - 96) / 144)).toFixed(4);

        if (scrollProgress !== lastScrollProgress) {
            lastScrollProgress = scrollProgress;
            parallaxTarget?.style?.setProperty?.('--scroll-progress', scrollProgress);
        }

        if (bottomBlurOpacity !== lastBottomBlurOpacity) {
            lastBottomBlurOpacity = bottomBlurOpacity;
            blurStripTarget?.style?.setProperty?.('--bottom-blur-opacity', bottomBlurOpacity);
        }

        if (!supportsScrollTimeline) {
            const heroProgress = Math.min(1, Math.max(0, scrollY / Math.max(1, cachedViewportHeight))).toFixed(4);

            if (heroProgress !== lastHeroProgress) {
                lastHeroProgress = heroProgress;
                heroProgressTarget?.style?.setProperty?.('--hero-progress', heroProgress);
            }
        }
    };

    let progressFrame = null;
    scheduleScrollProgress = () => {
        if (progressFrame !== null || typeof window.requestAnimationFrame !== 'function') {
            if (typeof window.requestAnimationFrame !== 'function') {
                updateScrollProgress();
            }
            return;
        }

        progressFrame = window.requestAnimationFrame(() => {
            progressFrame = null;
            updateScrollProgress();
        });
    };

    updateScrollProgress();
    window.addEventListener('scroll', scheduleScrollProgress, { passive: true });
    window.addEventListener('resize', () => {
        refreshScrollDimensions();
        scheduleScrollProgress();
    });
    window.addEventListener('load', () => {
        refreshScrollDimensions();
        scheduleScrollProgress();
    });

    if (hasHoverPointer && allowsMotion && typeof window.requestAnimationFrame === 'function') {
        let currentPx = 0;
        let currentPy = 0;
        let targetPx = 0;
        let targetPy = 0;
        let parallaxRafId = null;

        const stepParallax = () => {
            currentPx += (targetPx - currentPx) * 0.1;
            currentPy += (targetPy - currentPy) * 0.1;

            if (Math.abs(targetPx - currentPx) < 0.002 && Math.abs(targetPy - currentPy) < 0.002) {
                currentPx = targetPx;
                currentPy = targetPy;
                parallaxTarget?.style?.setProperty?.('--px', currentPx.toFixed(4));
                parallaxTarget?.style?.setProperty?.('--py', currentPy.toFixed(4));
                parallaxRafId = null;
                return;
            }

            parallaxTarget?.style?.setProperty?.('--px', currentPx.toFixed(4));
            parallaxTarget?.style?.setProperty?.('--py', currentPy.toFixed(4));
            parallaxRafId = window.requestAnimationFrame(stepParallax);
        };

        const scheduleParallax = () => {
            if (parallaxRafId === null) {
                parallaxRafId = window.requestAnimationFrame(stepParallax);
            }
        };

        window.addEventListener('pointermove', (event) => {
            targetPx = Math.min(1, Math.max(-1, ((event.clientX / cachedViewportWidth) * 2) - 1));
            targetPy = Math.min(1, Math.max(-1, ((event.clientY / cachedViewportHeight) * 2) - 1));
            scheduleParallax();
        }, { passive: true });

        document.addEventListener('pointerleave', () => {
            targetPx = 0;
            targetPy = 0;
            scheduleParallax();
        });
    }

    const campusDeck = document.querySelector('[data-campus-deck]');
    const deckCards = campusDeck ? [...campusDeck.querySelectorAll('[data-deck-card]')] : [];

    if (campusDeck && deckCards.length > 0) {
        let activeIndex = 0;
        let isPaused = false;
        let isStopped = deckCards.length < 2;
        let isInViewport = true;
        let cycleTimer = null;
        let exitTimer = null;

        const deckThumbs = [...campusDeck.querySelectorAll('[data-deck-thumb]')];
        const syncDeckCards = (previousIndex = -1) => {
            const total = deckCards.length;
            const nextIndex = (activeIndex + 1) % total;

            deckCards.forEach((card, index) => {
                const isActive = index === activeIndex;
                const isNext = index === nextIndex;
                const isBack = !isActive && !isNext;
                const isExiting = index === previousIndex && previousIndex !== activeIndex;

                card.classList?.toggle?.('is-active', isActive);
                card.classList?.toggle?.('is-next', isNext);
                card.classList?.toggle?.('is-back', isBack);
                card.classList?.toggle?.('is-exiting', isExiting);
                card.setAttribute?.('aria-hidden', isActive ? 'false' : 'true');
            });

            const counter = campusDeck.querySelector?.('[data-deck-counter]');
            if (counter) {
                counter.textContent = `${activeIndex + 1} / ${total}`;
            }

            deckThumbs.forEach((thumb, index) => {
                if (index === activeIndex) {
                    thumb.setAttribute('aria-current', 'true');
                } else {
                    thumb.removeAttribute('aria-current');
                }
            });

            if (previousIndex !== -1 && previousIndex !== activeIndex) {
                if (exitTimer) {
                    window.clearTimeout?.(exitTimer);
                }
                const exitingCard = deckCards[previousIndex];
                exitTimer = window.setTimeout?.(() => {
                    exitingCard?.classList?.remove?.('is-exiting');
                    exitTimer = null;
                }, 450);
            }
        };

        const canAutoCycle = () => !reducedMotion.matches
            && !forcedColors.matches
            && !isPaused
            && !isStopped
            && !document.hidden
            && isInViewport;

        let restartAutoCycle = () => {};
        const goToSlide = (nextIndex, { restartTimer = true } = {}) => {
            const previousIndex = activeIndex;
            activeIndex = ((nextIndex % deckCards.length) + deckCards.length) % deckCards.length;
            syncDeckCards(previousIndex);

            if (restartTimer) {
                restartAutoCycle();
            }
        };

        restartAutoCycle = () => {
            if (cycleTimer) {
                window.clearInterval?.(cycleTimer);
                cycleTimer = null;
            }

            if (canAutoCycle() && typeof window.setInterval === 'function') {
                cycleTimer = window.setInterval(() => {
                    if (canAutoCycle()) {
                        goToSlide(activeIndex + 1, { restartTimer: false });
                    }
                }, 4200);
            }
        };

        campusDeck.querySelector?.('[data-deck-prev]')?.addEventListener?.('click', () => {
            goToSlide(activeIndex - 1);
        });
        campusDeck.querySelector?.('[data-deck-next]')?.addEventListener?.('click', () => {
            goToSlide(activeIndex + 1);
        });
        deckThumbs.forEach((thumb, index) => thumb.addEventListener('click', () => goToSlide(index)));

        const toggle = campusDeck.querySelector('[data-deck-toggle]');
        toggle?.addEventListener('click', () => {
            isStopped = !isStopped;
            toggle.classList.toggle('is-stopped', isStopped);
            toggle.setAttribute('aria-label', isStopped ? 'Play campus photos' : 'Pause campus photos');
            restartAutoCycle();
        });

        // Horizontal swipe on touch and pen; vertical movement stays with page scrolling.
        let swipeStart = null;
        let suppressDeckClick = false;
        const stage = campusDeck.querySelector('.campus-deck__stage');
        stage?.addEventListener('pointerdown', (event) => {
            suppressDeckClick = false;
            swipeStart = event.pointerType === 'mouse' ? null : { x: event.clientX, y: event.clientY };
        });
        stage?.addEventListener('pointerup', (event) => {
            const moveX = swipeStart ? event.clientX - swipeStart.x : 0;
            const moveY = swipeStart ? event.clientY - swipeStart.y : 0;
            swipeStart = null;

            if (Math.abs(moveX) > 40 && Math.abs(moveX) > Math.abs(moveY)) {
                suppressDeckClick = true;
                goToSlide(activeIndex + (moveX < 0 ? 1 : -1));
            }
        });
        stage?.addEventListener('pointercancel', () => { swipeStart = null; });

        const viewer = campusDeck.querySelector('[data-deck-viewer]');
        const syncViewer = () => {
            const photo = deckCards[activeIndex].querySelector('img');
            const image = viewer.querySelector('[data-viewer-image]');
            image.src = photo.src;
            image.alt = photo.alt;
            viewer.querySelector('[data-viewer-caption]').textContent = photo.alt;
        };
        const stepTo = (index) => {
            goToSlide(index);

            if (viewer?.open) {
                syncViewer();
            }
        };

        campusDeck.querySelector('[data-deck-expand]')?.addEventListener('click', () => {
            syncViewer();
            viewer.showModal();
            isPaused = true;
            restartAutoCycle();
        });
        viewer?.querySelector('[data-viewer-prev]')?.addEventListener('click', () => stepTo(activeIndex - 1));
        viewer?.querySelector('[data-viewer-next]')?.addEventListener('click', () => stepTo(activeIndex + 1));
        viewer?.querySelector('[data-viewer-close]')?.addEventListener('click', () => viewer.close());

        // Safari has no closedby: close when the click lands outside the dialog box.
        if (viewer && !('closedBy' in window.HTMLDialogElement.prototype)) {
            viewer.addEventListener('click', (event) => {
                const box = viewer.getBoundingClientRect();
                const isInside = box.top <= event.clientY && event.clientY <= box.bottom
                    && box.left <= event.clientX && event.clientX <= box.right;

                if (event.target === viewer && !isInside) {
                    viewer.close();
                }
            });
        }

        campusDeck.addEventListener?.('keydown', (event) => {
            if (deckCards.length > 1 && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
                event.preventDefault();
                stepTo(activeIndex + (event.key === 'ArrowRight' ? 1 : -1));
            }
        });

        campusDeck.addEventListener?.('click', (event) => {
            if (suppressDeckClick || event.target?.closest?.('[data-deck-prev], [data-deck-next], [data-deck-viewer]')) {
                suppressDeckClick = false;
                return;
            }

            const clickedCard = event.target?.closest?.('[data-deck-card]');
            if (clickedCard?.classList?.contains?.('is-active')) {
                goToSlide(activeIndex + 1);
            }
        });

        campusDeck.addEventListener?.('pointerenter', () => {
            isPaused = true;
            restartAutoCycle();
        });
        campusDeck.addEventListener?.('pointerleave', () => {
            isPaused = Boolean(viewer?.open);
            restartAutoCycle();
        });
        campusDeck.addEventListener?.('focusin', () => {
            isPaused = true;
            restartAutoCycle();
        });
        campusDeck.addEventListener?.('focusout', (event) => {
            isPaused = Boolean(viewer?.open || campusDeck.contains?.(event.relatedTarget));
            restartAutoCycle();
        });

        if ('IntersectionObserver' in window) {
            new window.IntersectionObserver(([entry]) => {
                isInViewport = entry.isIntersecting;
                restartAutoCycle();
            }).observe(campusDeck);
        }

        document.addEventListener('visibilitychange', restartAutoCycle);
        reducedMotion.addEventListener('change', restartAutoCycle);
        forcedColors.addEventListener('change', restartAutoCycle);

        syncDeckCards(-1);
        restartAutoCycle();
    }

    const sheetHandle = document.querySelector('[data-sheet-handle]');
    const contentSheet = sheetHandle?.closest?.('.landing-content-sheet') ?? document.querySelector('.landing-content-sheet');

    if (sheetHandle) {
        let dragPointerId = null;
        let dragStartClientY = 0;
        let dragStartScrollY = 0;
        let pendingClientY = 0;
        let lastClientY = 0;
        let lastMoveTime = 0;
        let velocityY = 0;
        let didDrag = false;
        let suppressNextClick = false;
        let dragRafId = null;
        let snapRafId = null;
        let cachedDragHeroHeight = 800;
        let cachedDragMaxScroll = 0;
        let cachedDragOpenY = 680;

        const cancelDragFrame = () => {
            if (dragRafId !== null) {
                window.cancelAnimationFrame?.(dragRafId);
                dragRafId = null;
            }
        };

        const cancelSnapAnimation = () => {
            if (snapRafId !== null) {
                window.cancelAnimationFrame?.(snapRafId);
                snapRafId = null;
            }
        };

        const setDraggingClass = (active) => {
            isSheetDragging = active;
            document.documentElement?.classList?.toggle?.('is-dragging', active);
            sheetHandle.classList?.toggle?.('is-dragging', active);
            contentSheet?.classList?.toggle?.('is-dragging', active);
        };

        const notifySheetSettled = () => {
            scheduleScrollProgress();
            scheduleScrollButtonUpdate({ immediate: true });
            scheduleNavbarContrastUpdate({ immediate: true });
        };

        const getSheetOpenScrollY = () => {
            const target = contentSheet ?? sheetHandle ?? document.getElementById('notices');
            const navRect = navbar?.getBoundingClientRect?.();
            const navBottom = navRect?.bottom ?? navRect?.height ?? cachedNavbarBottom;

            if (target?.getBoundingClientRect) {
                const rectTop = target.getBoundingClientRect().top;
                return Math.max(0, Math.round((window.scrollY || 0) + rectTop - navBottom - 8));
            }

            return Math.max(0, Math.round((window.innerHeight || 800) * 0.85));
        };

        const instantSheetScrollTo = (y) => {
            try {
                window.scrollTo?.({ top: y, left: 0, behavior: 'instant' });
            } catch {
                window.scrollTo?.(0, y);
            }
        };

        const flushDragMove = () => {
            dragRafId = null;

            if (dragPointerId === null) {
                return;
            }

            const deltaY = pendingClientY - dragStartClientY;
            const nextScrollY = Math.min(cachedDragMaxScroll, Math.max(0, dragStartScrollY - deltaY));
            instantSheetScrollTo(nextScrollY);
        };

        const snapSheetTo = (targetTop) => {
            cancelDragFrame();
            cancelSnapAnimation();
            const clampedTarget = Math.max(0, targetTop);

            if (reducedMotion.matches || typeof window.requestAnimationFrame !== 'function') {
                instantSheetScrollTo(clampedTarget);
                notifySheetSettled();
                return;
            }

            const startY = window.scrollY || 0;
            const distance = clampedTarget - startY;

            if (Math.abs(distance) < 1) {
                instantSheetScrollTo(clampedTarget);
                notifySheetSettled();
                return;
            }

            const duration = 680;
            const startTime = nowMs();

            const stepSnap = (timestamp) => {
                const now = typeof timestamp === 'number' ? timestamp : nowMs();
                const progress = Math.min(1, Math.max(0, (now - startTime) / duration));
                const eased = 1 - Math.pow(1 - progress, 3);
                instantSheetScrollTo(startY + (distance * eased));

                if (progress < 1) {
                    snapRafId = window.requestAnimationFrame(stepSnap);
                } else {
                    snapRafId = null;
                    notifySheetSettled();
                }
            };

            snapRafId = window.requestAnimationFrame(stepSnap);
        };

        sheetHandle.addEventListener('pointerdown', (event) => {
            if (event.button !== undefined && event.button !== 0) {
                return;
            }

            cancelDragFrame();
            cancelSnapAnimation();
            dragPointerId = event.pointerId ?? 'mouse';
            dragStartClientY = event.clientY ?? 0;
            dragStartScrollY = window.scrollY || 0;
            pendingClientY = dragStartClientY;
            lastClientY = dragStartClientY;
            lastMoveTime = nowMs();
            velocityY = 0;
            didDrag = false;
            suppressNextClick = false;
            cachedDragHeroHeight = window.innerHeight || 800;
            cachedDragMaxScroll = Math.max(0, (document.documentElement?.scrollHeight ?? 0) - cachedDragHeroHeight);
            cachedDragOpenY = getSheetOpenScrollY();
            setDraggingClass(true);
            sheetHandle.setPointerCapture?.(event.pointerId);
        });

        sheetHandle.addEventListener('pointermove', (event) => {
            if (
                dragPointerId === null
                || (event.pointerId !== undefined && dragPointerId !== 'mouse' && event.pointerId !== dragPointerId)
            ) {
                return;
            }

            pendingClientY = event.clientY ?? 0;
            const deltaY = pendingClientY - dragStartClientY;

            if (Math.abs(deltaY) >= 6) {
                didDrag = true;
            }

            const now = nowMs();
            const dt = Math.max(1, now - lastMoveTime);
            velocityY = (pendingClientY - lastClientY) / dt;
            lastClientY = pendingClientY;
            lastMoveTime = now;

            if (typeof window.requestAnimationFrame === 'function') {
                if (dragRafId === null) {
                    dragRafId = window.requestAnimationFrame(flushDragMove);
                }
            } else {
                flushDragMove();
            }
        });

        const endSheetDrag = (event) => {
            if (dragPointerId === null) {
                return;
            }

            const clientY = event.clientY ?? pendingClientY;
            const deltaY = clientY - dragStartClientY;
            const wasDragged = didDrag || Math.abs(deltaY) >= 6;
            const hadPendingFrame = dragRafId !== null;

            cancelDragFrame();
            dragPointerId = null;
            setDraggingClass(false);

            if (event.pointerId !== undefined) {
                sheetHandle.releasePointerCapture?.(event.pointerId);
            }

            if (!wasDragged) {
                notifySheetSettled();
                return;
            }

            suppressNextClick = true;
            const currentScrollY = hadPendingFrame
                ? Math.min(cachedDragMaxScroll, Math.max(0, dragStartScrollY - deltaY))
                : (window.scrollY || 0);

            if (hadPendingFrame) {
                instantSheetScrollTo(currentScrollY);
            }

            if (deltaY < 0 && (velocityY < -0.55 || deltaY <= -(cachedDragHeroHeight * 0.38))) {
                snapSheetTo(Math.max(currentScrollY, cachedDragOpenY));
            } else if (deltaY > 0 && (velocityY > 0.55 || deltaY >= cachedDragHeroHeight * 0.38 || currentScrollY < cachedDragHeroHeight * 0.25)) {
                snapSheetTo(0);
            } else {
                notifySheetSettled();
            }
        };

        sheetHandle.addEventListener('pointerup', endSheetDrag);
        sheetHandle.addEventListener('pointercancel', endSheetDrag);

        sheetHandle.addEventListener('click', () => {
            if (suppressNextClick) {
                suppressNextClick = false;
                return;
            }

            const openY = getSheetOpenScrollY();
            const currentScrollY = window.scrollY || 0;
            const threshold = Math.max(40, openY * 0.4);
            snapSheetTo(currentScrollY >= threshold ? 0 : openY);
        });
    }

    const programCatalog = document.querySelector?.('[data-program-catalog]') ?? null;
    const programFilterForm = programCatalog?.querySelector?.('[data-program-filters]') ?? null;
    const programList = programCatalog?.querySelector?.('[data-program-list]') ?? null;

    if (programCatalog && programFilterForm && programList) {
        document.documentElement?.classList?.add?.('has-program-filter-js');

        const programSummary = programCatalog.querySelector?.('[data-program-summary]') ?? null;
        const programStatusRegion = programCatalog.querySelector?.('[data-program-filter-status]') ?? null;
        const programEmptyItem = programList.querySelector?.('[data-program-empty]') ?? null;
        const programClearControls = [...(programCatalog.querySelectorAll?.('[data-program-filter-clear]') ?? [])];
        const totalProgramCount = Number.parseInt(programCatalog.dataset?.catalogTotal ?? '', 10);
        const totalOpenCount = Number.parseInt(programCatalog.dataset?.catalogOpenTotal ?? '', 10);
        let isCatalogComplete = programCatalog.dataset?.catalogComplete === 'true';
        let hydrateCatalogPromise = null;
        let lastAnnouncedStatus = '';

        const getProgramCards = () => [...(programList.querySelectorAll?.('[data-program-card]') ?? [])];

        const readSelectedFilters = () => {
            const checkedDuration = programFilterForm.querySelector?.('input[name="duration"]:checked')?.value ?? '';
            const checkedAvailability = programFilterForm.querySelector?.('input[name="availability"]:checked')?.value ?? '';

            return {
                duration: checkedDuration,
                availability: checkedAvailability,
            };
        };

        const buildFilteredHref = (filters, extraParams = {}) => {
            const baseHref = programCatalog.dataset?.catalogBaseUrl || window.location?.pathname || '/';
            const params = new URLSearchParams();

            if (filters.duration) {
                params.set('duration', filters.duration);
            }

            if (filters.availability) {
                params.set('availability', filters.availability);
            }

            Object.entries(extraParams).forEach(([key, value]) => {
                if (value !== null && value !== undefined && value !== '') {
                    params.set(key, String(value));
                }
            });

            const query = params.toString();
            const separator = query ? `?${query}` : '';

            return `${baseHref}${separator}#programs`;
        };

        const syncHistoryUrl = (filters) => {
            if (!window.history?.replaceState || typeof URL !== 'function' || !window.location?.href) {
                return;
            }

            const nextUrl = new URL(window.location.href);
            const preservedEntries = [];

            nextUrl.searchParams.forEach((value, key) => {
                if (key !== 'duration' && key !== 'availability') {
                    preservedEntries.push([key, value]);
                }
            });

            const nextParams = new URLSearchParams();

            if (filters.duration) {
                nextParams.set('duration', filters.duration);
            }

            if (filters.availability) {
                nextParams.set('availability', filters.availability);
            }

            preservedEntries.forEach(([key, value]) => {
                nextParams.append(key, value);
            });

            const query = nextParams.toString();
            const search = query ? `?${query}` : '';
            const hasFilters = Boolean(filters.duration || filters.availability);
            const nextHash = hasFilters ? '#programs' : (nextUrl.hash || '');

            window.history.replaceState(
                window.history.state,
                '',
                `${nextUrl.pathname}${search}${nextHash}`
            );
        };

        const pluralizeProgram = (count) => (count === 1 ? 'program' : 'programs');

        const updateProgramSummary = (visibleCount, openCount, totalCount, hasFilters) => {
            if (!programSummary) {
                return;
            }

            if (typeof document.createElement === 'function' && typeof programSummary.replaceChildren === 'function') {
                const strong = (value) => {
                    const el = document.createElement('strong');
                    el.textContent = String(value);
                    return el;
                };

                if (hasFilters) {
                    const span = document.createElement('span');
                    span.append('Showing ', strong(visibleCount), ' of ', strong(totalCount), ` ${pluralizeProgram(totalCount)}`);
                    programSummary.replaceChildren(span);
                } else {
                    const countSpan = document.createElement('span');
                    countSpan.append(strong(visibleCount), ` ${pluralizeProgram(visibleCount)}`);

                    const sep = document.createElement('span');
                    sep.className = 'catalog-summary__sep';
                    sep.setAttribute('aria-hidden', 'true');
                    sep.textContent = '·';

                    const openSpan = document.createElement('span');
                    openSpan.append(strong(openCount), ' accepting applications');

                    programSummary.replaceChildren(countSpan, sep, openSpan);
                }
            } else {
                programSummary.textContent = hasFilters
                    ? `Showing ${visibleCount} of ${totalCount} ${pluralizeProgram(totalCount)}`
                    : `${visibleCount} ${pluralizeProgram(visibleCount)} · ${openCount} accepting applications`;
            }
        };

        const announceProgramFilterState = (visibleCount, totalCount, hasFilters) => {
            if (!programStatusRegion) {
                return;
            }

            const message = visibleCount === 0
                ? 'No programs match the selected filters.'
                : hasFilters
                    ? `Showing ${visibleCount} of ${totalCount} ${pluralizeProgram(totalCount)}.`
                    : `Showing all ${visibleCount} ${pluralizeProgram(visibleCount)}.`;

            programStatusRegion.textContent = lastAnnouncedStatus === message ? `${message}\u00A0` : message;
            lastAnnouncedStatus = message;
        };

        const applyProgramFiltersNow = (filters, { announce = true, syncUrl = true } = {}) => {
            const cards = getProgramCards();
            const hasFilters = Boolean(filters.duration || filters.availability);
            let visibleCount = 0;
            let visibleOpenCount = 0;

            cards.forEach((card) => {
                const cardDuration = String(card.dataset?.duration ?? '');
                const cardAvailability = String(card.dataset?.availability ?? '');
                const matchesDuration = !filters.duration || cardDuration === filters.duration;
                const matchesAvailability = !filters.availability || cardAvailability === filters.availability;
                const matches = matchesDuration && matchesAvailability;

                card.hidden = !matches;

                if (matches) {
                    visibleCount += 1;
                    if (cardAvailability === 'open') {
                        visibleOpenCount += 1;
                    }
                }

                const readMoreLink = card.querySelector?.('[data-program-read-more]');
                const programId = card.dataset?.programId;
                if (readMoreLink && programId) {
                    readMoreLink.setAttribute?.('href', buildFilteredHref(filters, { program: programId }));
                }
            });

            document.querySelectorAll?.('[data-program-modal-back]')?.forEach?.((backLink) => {
                backLink.setAttribute?.('href', buildFilteredHref(filters));
            });

            if (programEmptyItem) {
                programEmptyItem.hidden = visibleCount > 0;
            }

            programClearControls.forEach((control) => {
                if (control.closest?.('[data-program-filters]')) {
                    control.hidden = !hasFilters;
                }
            });

            const resolvedTotal = Number.isFinite(totalProgramCount) && totalProgramCount > 0
                ? totalProgramCount
                : cards.length;
            const resolvedOpenTotal = Number.isFinite(totalOpenCount)
                ? totalOpenCount
                : visibleOpenCount;

            updateProgramSummary(
                visibleCount,
                hasFilters ? visibleOpenCount : resolvedOpenTotal,
                resolvedTotal,
                hasFilters
            );

            if (announce) {
                announceProgramFilterState(visibleCount, resolvedTotal, hasFilters);
            }

            if (syncUrl) {
                syncHistoryUrl(filters);
            }

            refreshScrollDimensions();
            refreshSectionOffsets();
            scheduleScrollProgress();
            scheduleNavbarContrastUpdate({ immediate: true });
        };

        const runProgramFilterUpdate = (filters, options = {}) => {
            const update = () => applyProgramFiltersNow(filters, options);

            if (typeof document.startViewTransition === 'function' && !reducedMotion.matches) {
                try {
                    document.startViewTransition(update);
                    return;
                } catch {
                    // Fall through to synchronous update
                }
            }

            update();
        };

        const hydrateFullCatalog = () => {
            if (isCatalogComplete) {
                return Promise.resolve(true);
            }

            if (hydrateCatalogPromise) {
                return hydrateCatalogPromise;
            }

            const baseHref = programCatalog.dataset?.catalogBaseUrl;
            const fetchFn = window.fetch ?? (typeof fetch === 'function' ? fetch : null);
            const Parser = window.DOMParser ?? (typeof DOMParser === 'function' ? DOMParser : null);

            if (!baseHref || !fetchFn || !Parser) {
                return Promise.resolve(false);
            }

            hydrateCatalogPromise = Promise.resolve(
                fetchFn(baseHref, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            )
                .then((response) => {
                    if (!response?.ok) {
                        return false;
                    }

                    return response.text();
                })
                .then((html) => {
                    if (!html) {
                        return false;
                    }

                    const parsed = new Parser().parseFromString(html, 'text/html');
                    const freshCards = [...parsed.querySelectorAll('[data-program-catalog] [data-program-card]')];

                    if (!freshCards.length) {
                        return false;
                    }

                    getProgramCards().forEach((card) => card.remove());

                    freshCards.forEach((freshCard) => {
                        const importedCard = document.importNode(freshCard, true);
                        if (programEmptyItem) {
                            programList.insertBefore(importedCard, programEmptyItem);
                        } else {
                            programList.appendChild(importedCard);
                        }
                    });

                    parsed.querySelectorAll('[data-program-detail-modal]').forEach((freshModal) => {
                        const modalId = freshModal.id;
                        if (modalId && !document.getElementById(modalId) && document.body) {
                            const importedModal = document.importNode(freshModal, true);
                            document.body.appendChild(importedModal);
                            bindProgramDetailModal(importedModal);
                        }
                    });

                    isCatalogComplete = true;
                    if (programCatalog.dataset) {
                        programCatalog.dataset.catalogComplete = 'true';
                    }

                    return true;
                })
                .catch(() => false)
                .finally(() => {
                    hydrateCatalogPromise = null;
                });

            return hydrateCatalogPromise;
        };

        const handleFilterChange = () => {
            const filters = readSelectedFilters();

            if (isCatalogComplete) {
                runProgramFilterUpdate(filters);
                return;
            }

            hydrateFullCatalog().then((hydrated) => {
                if (hydrated) {
                    runProgramFilterUpdate(readSelectedFilters());
                } else {
                    programFilterForm.submit?.();
                }
            });
        };

        const resetProgramFilters = (event) => {
            event?.preventDefault?.();

            const durationAll = programFilterForm.querySelector?.('input[name="duration"][value=""]');
            const availabilityAll = programFilterForm.querySelector?.('input[name="availability"][value=""]');

            if (durationAll) {
                durationAll.checked = true;
            }

            if (availabilityAll) {
                availabilityAll.checked = true;
            }

            handleFilterChange();
        };

        programFilterForm.addEventListener?.('change', (event) => {
            if (event.target?.matches?.('input[type="radio"]')) {
                handleFilterChange();
            }
        });

        programFilterForm.addEventListener?.('submit', (event) => {
            event.preventDefault?.();
            handleFilterChange();
        });

        programClearControls.forEach((control) => {
            control.addEventListener?.('click', resetProgramFilters);
        });
    }

    const trinketShapeCycle = ['spark', 'star', 'ring', 'plus', 'arc', 'squiggle', 'plane', 'dot'];
    const trinketSvgMap = {
        spark: '<svg viewBox="0 0 24 24" focusable="false"><path d="M12 1 C 13 8, 16 11, 23 12 C 16 13, 13 16, 12 23 C 11 16, 8 13, 1 12 C 8 11, 11 8, 12 1 Z"/></svg>',
        star: '<svg viewBox="0 0 24 24" focusable="false"><path d="M12 2.5 L 14.1 9.9 L 21.5 12 L 14.1 14.1 L 12 21.5 L 9.9 14.1 L 2.5 12 L 9.9 9.9 Z"/></svg>',
        ring: '<svg viewBox="0 0 24 24" focusable="false"><circle class="tala-ambient-line" cx="12" cy="12" r="8.75"/></svg>',
        plus: '<svg viewBox="0 0 24 24" focusable="false"><path class="tala-ambient-line" d="M12 3.5 V 20.5 M3.5 12 H 20.5"/></svg>',
        squiggle: '<svg viewBox="0 0 64 20" focusable="false"><path class="tala-ambient-line" d="M2 10 C 8 0, 14 20, 20 10 S 32 0, 38 10 S 50 20, 62 10"/></svg>',
        arc: '<svg viewBox="0 0 32 20" focusable="false"><path class="tala-ambient-line" d="M3 16 C 9 4, 23 4, 29 16"/></svg>',
        plane: '<svg viewBox="0 0 48 44" focusable="false"><path d="M2 16 L 46 2 L 22 40 L 15 27 Z"/></svg>',
        dot: '<span class="tala-ambient-dot"></span>',
    };

    const createLandingAudio = () => {
        const storageKey = 'tala-landing-sound';
        const readMuted = () => {
            try {
                return window.localStorage?.getItem?.(storageKey) === 'muted';
            } catch {
                return false;
            }
        };
        const writeMuted = (value) => {
            try {
                window.localStorage?.setItem?.(storageKey, value ? 'muted' : 'on');
            } catch {
                // Ignore storage unavailability
            }
        };

        let muted = readMuted();
        let ctx = null;
        let swellNodes = null;
        const pentatonicNotes = [523.25, 587.33, 659.25, 783.99, 880.0, 1046.5, 1174.66];

        const ensureContext = () => {
            if (muted) {
                return null;
            }

            const AudioCtor = window.AudioContext || window.webkitAudioContext;
            if (typeof AudioCtor !== 'function') {
                return null;
            }

            try {
                if (!ctx) {
                    ctx = new AudioCtor();
                }
                if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
                    ctx.resume().catch(() => {});
                }
                return ctx;
            } catch {
                return null;
            }
        };

        const stopSwell = (fadeSeconds = 0.14) => {
            if (!swellNodes || !ctx) {
                swellNodes = null;
                return;
            }

            const active = swellNodes;
            swellNodes = null;

            try {
                const now = ctx.currentTime;
                active.gain.gain.cancelScheduledValues(now);
                active.gain.gain.setTargetAtTime(0.0001, now, Math.max(0.02, fadeSeconds * 0.35));
                const stopAt = now + fadeSeconds + 0.05;
                active.oscA.stop(stopAt);
                active.oscB.stop(stopAt);
            } catch {
                // Ignore already-stopped oscillators
            }
        };

        const startOrUpdateSwell = (progress) => {
            if (muted) {
                stopSwell(0.08);
                return;
            }

            const audio = ensureContext();
            if (!audio) {
                return;
            }

            const clamped = Math.min(1, Math.max(0, progress));

            try {
                const now = audio.currentTime;

                if (!swellNodes) {
                    const filter = audio.createBiquadFilter();
                    filter.type = 'lowpass';
                    filter.frequency.setValueAtTime(320, now);
                    filter.Q.setValueAtTime(2.4, now);

                    const gain = audio.createGain();
                    gain.gain.setValueAtTime(0.0001, now);

                    const oscA = audio.createOscillator();
                    oscA.type = 'sine';
                    oscA.frequency.setValueAtTime(110, now);

                    const oscB = audio.createOscillator();
                    oscB.type = 'triangle';
                    oscB.frequency.setValueAtTime(165, now);

                    oscA.connect(filter);
                    oscB.connect(filter);
                    filter.connect(gain);
                    gain.connect(audio.destination);

                    oscA.start(now);
                    oscB.start(now);

                    swellNodes = { oscA, oscB, filter, gain };
                }

                const baseFreq = 110 + (clamped * 110);
                const fifthFreq = baseFreq * 1.5;
                const cutoff = 320 + (clamped * 1180);
                const targetGain = 0.012 + (clamped * 0.058);

                swellNodes.oscA.frequency.setTargetAtTime(baseFreq, now, 0.06);
                swellNodes.oscB.frequency.setTargetAtTime(fifthFreq, now, 0.06);
                swellNodes.filter.frequency.setTargetAtTime(cutoff, now, 0.06);
                swellNodes.gain.gain.setTargetAtTime(targetGain, now, 0.08);
            } catch {
                stopSwell(0.05);
            }
        };

        const playTone = (freq, delaySeconds, durationSeconds, peakGain, type = 'sine') => {
            const audio = ensureContext();
            if (!audio) {
                return;
            }

            try {
                const startAt = audio.currentTime + delaySeconds;
                const osc = audio.createOscillator();
                const gain = audio.createGain();
                osc.type = type;
                osc.frequency.setValueAtTime(freq, startAt);

                gain.gain.setValueAtTime(0.0001, startAt);
                gain.gain.linearRampToValueAtTime(peakGain, startAt + 0.025);
                gain.gain.exponentialRampToValueAtTime(0.0001, startAt + durationSeconds);

                osc.connect(gain);
                gain.connect(audio.destination);

                osc.start(startAt);
                osc.stop(startAt + durationSeconds + 0.03);
            } catch {
                // Ignore Web Audio errors on restricted devices
            }
        };

        const playLockChord = () => {
            stopSwell(0.18);
            if (muted) {
                return;
            }
            // Warm Cmaj9 crystalline convergence chord
            playTone(261.63, 0.00, 1.35, 0.048, 'sine');
            playTone(329.63, 0.04, 1.25, 0.038, 'sine');
            playTone(392.00, 0.08, 1.20, 0.034, 'triangle');
            playTone(587.33, 0.13, 1.10, 0.024, 'sine');
        };

        const playReleaseChime = () => {
            stopSwell(0.08);
            if (muted) {
                return;
            }

            const audio = ensureContext();
            if (audio && typeof audio.createBuffer === 'function') {
                try {
                    const duration = 0.28;
                    const bufferLength = Math.floor(audio.sampleRate * duration);
                    const buffer = audio.createBuffer(1, bufferLength, audio.sampleRate);
                    const data = buffer.getChannelData(0);
                    for (let i = 0; i < bufferLength; i += 1) {
                        data[i] = (Math.random() * 2) - 1;
                    }

                    const noise = audio.createBufferSource();
                    noise.buffer = buffer;

                    const filter = audio.createBiquadFilter();
                    filter.type = 'bandpass';
                    filter.frequency.setValueAtTime(920, audio.currentTime);
                    filter.Q.setValueAtTime(1.2, audio.currentTime);

                    const gain = audio.createGain();
                    gain.gain.setValueAtTime(0.0001, audio.currentTime);
                    gain.gain.linearRampToValueAtTime(0.026, audio.currentTime + 0.04);
                    gain.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + duration);

                    noise.connect(filter);
                    filter.connect(gain);
                    gain.connect(audio.destination);
                    noise.start(audio.currentTime);
                    noise.stop(audio.currentTime + duration + 0.02);
                } catch {
                    // Ignore optional noise breath error
                }
            }

            // Ascending fifth shimmer on supernova release
            playTone(392.00, 0.00, 0.85, 0.038, 'sine');
            playTone(587.33, 0.05, 0.85, 0.032, 'sine');
            playTone(783.99, 0.10, 0.90, 0.024, 'triangle');
        };

        const playQuoteTick = () => {
            if (muted) {
                return;
            }
            playTone(523.25, 0, 0.22, 0.03, 'sine');
        };

        const playPentatonicPop = (stepIndex = 0) => {
            if (muted) {
                return;
            }
            const freq = pentatonicNotes[((stepIndex % pentatonicNotes.length) + pentatonicNotes.length) % pentatonicNotes.length];
            playTone(freq, 0, 0.28, 0.032, 'triangle');
        };

        const playCelebrationArpeggio = () => {
            if (muted) {
                return;
            }
            playTone(523.25, 0.00, 0.34, 0.034, 'sine');
            playTone(659.25, 0.06, 0.36, 0.032, 'sine');
            playTone(783.99, 0.12, 0.40, 0.030, 'triangle');
            playTone(1046.50, 0.18, 0.56, 0.028, 'sine');
        };

        const playPaperWhoosh = () => {
            if (muted) {
                return;
            }
            playTone(440.00, 0.00, 0.24, 0.020, 'sine');
            playTone(659.25, 0.04, 0.28, 0.018, 'triangle');
        };

        const playFooterBoom = () => {
            if (muted) {
                return;
            }
            playTone(196.00, 0.00, 0.42, 0.036, 'sine');
            playTone(392.00, 0.02, 0.52, 0.032, 'triangle');
            playTone(783.99, 0.06, 0.60, 0.024, 'sine');
        };

        const playSquadronFanfare = () => {
            if (muted) {
                return;
            }
            const notes = [261.63, 329.63, 392.00, 523.25, 659.25, 783.99, 1046.50];
            notes.forEach((freq, idx) => {
                playTone(freq, idx * 0.055, 0.72, 0.026, idx % 2 === 0 ? 'sine' : 'triangle');
            });
        };

        return {
            isMuted: () => muted,
            setMuted: (nextMuted) => {
                muted = Boolean(nextMuted);
                writeMuted(muted);
                if (muted) {
                    stopSwell(0.08);
                } else {
                    playQuoteTick();
                }
                return muted;
            },
            startOrUpdateSwell,
            stopSwell,
            playLockChord,
            playReleaseChime,
            playQuoteTick,
            playPentatonicPop,
            playCelebrationArpeggio,
            playPaperWhoosh,
            playFooterBoom,
            playSquadronFanfare,
        };
    };

    const landingAudio = createLandingAudio();

    const createSecretDiscoveryHunt = () => {
        const storageKey = 'tala-landing-secrets';
        const secrets = [
            {
                id: 'singularity',
                title: 'Hero Singularity',
                clue: 'Press and hold an open space on the hero canvas for 3 seconds — and don\'t let go too soon.',
                foundCopy: 'You bent spacetime and stepped into the TALA cosmos.',
            },
            {
                id: 'crest',
                title: 'Spinning Crest',
                clue: 'Look closely at the Servitech crest at the top of the hero. Tilt it, then tap it five times quickly.',
                foundCopy: 'Five taps — the crest spun and whispered its San Pedro roots.',
            },
            {
                id: 'established',
                title: 'Living History',
                clue: 'Numbers age quietly. Find when Servitech was established in the hero facts and hover or tap it.',
                foundCopy: '2017 to today — every year accounted for.',
            },
            {
                id: 'footer_explosion',
                title: 'Footer Overdrive',
                clue: 'Scroll down to the footer where shapes drift upward. Click open space there rapidly until the Servitech colors ignite and detonate.',
                foundCopy: 'Servitech tri-color overdrive unlocked.',
            },
            {
                id: 'tala_stars',
                title: 'TALA Shooting Stars',
                clue: 'No clicking needed for the final secret. Anywhere on the page outside a form, type the four-letter name of this platform.',
                foundCopy: 'Shooting stars across the whole sky — TALA in flight.',
            },
        ];
        const secretById = new Map(secrets.map((entry, index) => [entry.id, { ...entry, index }]));
        const greenBadgeStyle = 'background:#2f7d3b;color:#ffffff;font-weight:700;padding:4px 8px;border-radius:4px 0 0 4px;';
        const goldBadgeStyle = 'background:#d4a017;color:#18181b;font-weight:700;padding:4px 8px;border-radius:0 4px 4px 0;';
        const progressBadgeStyle = 'background:#1e293b;color:#f8fafc;font-weight:700;padding:4px 8px;border-radius:4px 0 0 4px;';
        const titleBadgeStyle = 'background:#d4a017;color:#18181b;font-weight:700;padding:4px 8px;border-radius:0 4px 4px 0;';
        const bodyStyle = 'color:#71717a;font-size:12px;line-height:1.6;';

        const loadDiscovered = () => {
            const set = new Set();
            try {
                const raw = window.localStorage?.getItem?.(storageKey);
                if (!raw) {
                    return set;
                }
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    parsed.forEach((id) => {
                        if (secretById.has(id)) {
                            set.add(id);
                        }
                    });
                }
            } catch {
                // Ignore blocked or unavailable localStorage
            }
            return set;
        };

        const saveDiscovered = (set) => {
            try {
                window.localStorage?.setItem?.(storageKey, JSON.stringify([...set]));
            } catch {
                // Ignore blocked or unavailable localStorage
            }
        };

        const canLog = () => (
            typeof window !== 'undefined'
            && typeof window.location?.protocol === 'string'
            && window.location.protocol.startsWith('http')
            && typeof console !== 'undefined'
            && typeof console.log === 'function'
        );

        const discovered = loadDiscovered();
        const getNextUndiscovered = () => secrets.find((entry) => !discovered.has(entry.id)) ?? null;

        const greet = () => {
            if (!canLog()) {
                return;
            }
            const count = discovered.size;
            const next = getNextUndiscovered();

            if (count === 0) {
                console.log(
                    `%c Servitech Institute Asia Inc. %c TALA %c\nCurious mind spotted. Welcome behind the curtain.\nThere are ${secrets.length} hidden Easter eggs woven across this page — discover them one by one.\nClue (1/${secrets.length}): ${secrets[0].clue}`,
                    greenBadgeStyle,
                    goldBadgeStyle,
                    bodyStyle,
                );
                return;
            }

            if (next) {
                const nextNum = (secretById.get(next.id)?.index ?? 0) + 1;
                console.log(
                    `%c Servitech Institute Asia Inc. %c TALA · ${count}/${secrets.length} Found %c\nWelcome back, Explorer. ${count} down, ${secrets.length - count} to go.\nNext clue (${nextNum}/${secrets.length}): ${next.clue}`,
                    greenBadgeStyle,
                    goldBadgeStyle,
                    bodyStyle,
                );
                return;
            }

            console.log(
                `%c Servitech Institute Asia Inc. %c ${secrets.length}/${secrets.length} Master Explorer %c\nWelcome back! You have uncovered every secret tucked inside this page. Keep exploring, questioning, and building.`,
                greenBadgeStyle,
                goldBadgeStyle,
                bodyStyle,
            );
        };

        const discover = (id) => {
            const secret = secretById.get(id);
            if (!secret || discovered.has(id)) {
                return false;
            }
            discovered.add(id);
            saveDiscovered(discovered);

            if (!canLog()) {
                return true;
            }

            const count = discovered.size;
            const next = getNextUndiscovered();

            if (next) {
                const nextNum = (secretById.get(next.id)?.index ?? 0) + 1;
                console.log(
                    `%c ★ Secret ${count}/${secrets.length} Found %c ${secret.title} %c\n${secret.foundCopy}\nNext clue (${nextNum}/${secrets.length}): ${next.clue}`,
                    progressBadgeStyle,
                    titleBadgeStyle,
                    bodyStyle,
                );
                return true;
            }

            console.log(
                `%c ★ Secret ${count}/${secrets.length} Found %c ${secret.title} %c\n${secret.foundCopy}`,
                progressBadgeStyle,
                titleBadgeStyle,
                bodyStyle,
            );
            console.log(
                `%c Servitech Institute Asia Inc. %c ${secrets.length}/${secrets.length} Master Explorer %c\nCongratulations — you found every hidden Easter egg on the page!\nCuriosity and patience turn ordinary explorers into builders. Keep poking at things to see how they work — that instinct will take you far.\n(Tip: run localStorage.removeItem('${storageKey}') and reload if you ever want to replay the hunt.)`,
                greenBadgeStyle,
                goldBadgeStyle,
                bodyStyle,
            );
            return true;
        };

        return { greet, discover };
    };

    const secretHunt = createSecretDiscoveryHunt();
    secretHunt.greet();

    const fgTrinketsContainer = document.querySelector?.('[data-trinkets-fg]') ?? null;
    const fgTrinkets = fgTrinketsContainer
        ? [...(fgTrinketsContainer.querySelectorAll?.('.landing-fg-trinket') ?? [])]
        : [];

    if (fgTrinkets.length > 0 && typeof window.setInterval === 'function') {
        const trinketScaleCycle = [1, 1.14, 0.9, 1.06];
        // Choreographed sweep alternating left & right flanks top-to-bottom
        const leftHalf = Math.ceil(fgTrinkets.length / 2);
        const trinketWaveOrder = [];
        for (let offset = 0; offset < leftHalf; offset += 1) {
            if (offset < fgTrinkets.length) {
                trinketWaveOrder.push(offset);
            }
            const rightIndex = leftHalf + offset;
            if (rightIndex < fgTrinkets.length) {
                trinketWaveOrder.push(rightIndex);
            }
        }

        let waveCursor = 0;
        let trinketInterval = null;
        let morphSwapTimer = null;

        const canMorphTrinkets = () => !reducedMotion.matches
            && !forcedColors.matches
            && !document.hidden;

        const morphNextTrinket = () => {
            if (!canMorphTrinkets() || !trinketWaveOrder.length) {
                return;
            }

            const targetIndex = trinketWaveOrder[waveCursor % trinketWaveOrder.length];
            const trinket = fgTrinkets[targetIndex];
            const glyph = trinket?.querySelector?.('[data-trinket-glyph]') ?? null;

            waveCursor += 1;

            if (!trinket || !glyph) {
                return;
            }

            const currentShape = trinket.dataset?.shape ?? 'spark';
            const currentPos = trinketShapeCycle.indexOf(currentShape);
            const nextShape = trinketShapeCycle[(currentPos + 1) % trinketShapeCycle.length];
            const nextScale = trinketScaleCycle[waveCursor % trinketScaleCycle.length];

            trinket.classList?.add?.('is-morphing');

            if (morphSwapTimer !== null) {
                window.clearTimeout?.(morphSwapTimer);
            }

            morphSwapTimer = window.setTimeout?.(() => {
                morphSwapTimer = null;

                if (trinket.dataset) {
                    trinket.dataset.shape = nextShape;
                }

                glyph.innerHTML = trinketSvgMap[nextShape] ?? trinketSvgMap.spark;
                trinket.style?.setProperty?.('--fmorph-scale', String(nextScale));
                trinket.classList?.remove?.('is-morphing');
            }, 640);
        };

        const syncTrinketMorphLoop = () => {
            if (trinketInterval !== null) {
                window.clearInterval?.(trinketInterval);
                trinketInterval = null;
            }

            if (canMorphTrinkets()) {
                trinketInterval = window.setInterval(morphNextTrinket, 2800);
            } else {
                fgTrinkets.forEach((trinket) => trinket.classList?.remove?.('is-morphing'));
            }
        };

        document.addEventListener?.('visibilitychange', syncTrinketMorphLoop);
        reducedMotion.addEventListener?.('change', syncTrinketMorphLoop);
        forcedColors.addEventListener?.('change', syncTrinketMorphLoop);
        syncTrinketMorphLoop();
    }

    const footerTrinketStream = document.querySelector?.('[data-footer-trinket-stream]') ?? null;

    if (footerTrinketStream) {
        const footerTones = ['green', 'gold', 'crimson'];
        let isFooterVisible = true;

        const randomizeStreamTrinketMotion = (trinket) => {
            const nextX = (4 + (Math.random() * 92)).toFixed(1);
            const nextDrift = Math.round(-28 + (Math.random() * 56));
            const nextRot = Math.round(-45 + (Math.random() * 90));
            trinket.style?.setProperty?.('--fx', `${nextX}%`);
            trinket.style?.setProperty?.('--fdrift', `${nextDrift}px`);
            trinket.style?.setProperty?.('--frot', `${nextRot}deg`);
        };

        [...(footerTrinketStream.querySelectorAll?.('[data-footer-trinket]') ?? [])].forEach((trinket) => {
            randomizeStreamTrinketMotion(trinket);
        });

        const syncFooterStreamPlayback = () => {
            const shouldPause = !isFooterVisible
                || Boolean(document.hidden)
                || reducedMotion.matches
                || forcedColors.matches;

            footerTrinketStream.classList?.toggle?.('is-paused', shouldPause);
        };

        footerTrinketStream.addEventListener?.('animationiteration', (event) => {
            const trinket = event.target?.closest?.('[data-footer-trinket]') ?? event.target;

            if (!trinket?.dataset) {
                return;
            }

            const currentShape = trinket.dataset.shape ?? 'spark';
            const nextShape = trinketShapeCycle[(trinketShapeCycle.indexOf(currentShape) + 1) % trinketShapeCycle.length];
            const currentTone = trinket.dataset.tone ?? 'green';
            const nextTone = footerTones[(footerTones.indexOf(currentTone) + 1) % footerTones.length];
            const nextSize = Math.round(12 + (Math.random() * 12));

            trinket.dataset.shape = nextShape;
            trinket.dataset.tone = nextTone;
            trinket.innerHTML = trinketSvgMap[nextShape] ?? trinketSvgMap.spark;
            randomizeStreamTrinketMotion(trinket);
            trinket.style?.setProperty?.('--fsize', `${nextSize}px`);
        });

        if ('IntersectionObserver' in window) {
            const footerObserveTarget = footerTrinketStream.closest?.('.footer-shell') ?? footerTrinketStream;
            new window.IntersectionObserver(([entry]) => {
                isFooterVisible = Boolean(entry?.isIntersecting);
                syncFooterStreamPlayback();
            }, { rootMargin: '80px 0px' }).observe(footerObserveTarget);
        }

        document.addEventListener?.('visibilitychange', syncFooterStreamPlayback);
        reducedMotion.addEventListener?.('change', syncFooterStreamPlayback);
        forcedColors.addEventListener?.('change', syncFooterStreamPlayback);
        syncFooterStreamPlayback();
    }

    const footerShell = document.querySelector?.('.footer-shell') ?? null;
    const footerFxLayer = document.querySelector?.('[data-footer-fx-layer]') ?? null;
    const footerShockTargets = [...(document.querySelectorAll?.('[data-footer-shock-target]') ?? [])];

    if (footerShell && footerFxLayer) {
        const footerShotTones = ['green', 'gold', 'crimson'];
        const footerSparkShapes = ['spark', 'star', 'plus', 'plane', 'ring', 'dot'];
        const MAX_ACTIVE_FOOTER_EXPLOSIONS = 2;
        const FOOTER_EXPLOSION_DURATION_MS = 1150;
        let spamClickTimes = [];
        let activeFooterExplosions = 0;
        let shockResetTimer = null;
        let blastResetTimer = null;
        let heatDecayTimer = null;
        let explosionGlowTimer = null;

        const pruneFooterFxChildren = () => {
            if (!footerFxLayer?.children) {
                return;
            }
            while (footerFxLayer.children.length >= 72) {
                const oldest = footerFxLayer.children[0];
                if (typeof oldest?.remove === 'function') {
                    oldest.remove();
                } else {
                    footerFxLayer.removeChild?.(oldest);
                    break;
                }
            }
        };

        const spawnFooterShot = ({ xPct, kind, tone, size, dx, dy, rot, durMs, opacity = 0.72, exploder = false }) => {
            if (typeof document.createElement !== 'function' || reducedMotion.matches || forcedColors.matches) {
                return;
            }
            pruneFooterFxChildren();
            const item = document.createElement('span');
            item.className = exploder ? 'footer-shot-trinket is-exploder' : 'footer-shot-trinket';
            if (item.dataset) {
                item.dataset.shape = kind;
                item.dataset.kind = kind;
                item.dataset.tone = tone;
            }
            item.setAttribute?.('data-shape', kind);
            item.setAttribute?.('data-kind', kind);
            item.setAttribute?.('data-tone', tone);
            item.style?.setProperty?.('--fx', `${xPct}%`);
            item.style?.setProperty?.('--fx-size', `${size}px`);
            item.style?.setProperty?.('--fx-dx', `${Math.round(dx)}px`);
            item.style?.setProperty?.('--fx-dy', `${Math.round(dy)}px`);
            item.style?.setProperty?.('--fx-rot', `${Math.round(rot)}deg`);
            item.style?.setProperty?.('--fx-dur', `${durMs}ms`);
            item.style?.setProperty?.('--fx-opacity', opacity.toFixed(2));
            item.innerHTML = trinketSvgMap[kind] ?? trinketSvgMap.spark;
            footerFxLayer.appendChild?.(item);
            window.setTimeout?.(() => {
                if (typeof item.remove === 'function') {
                    item.remove();
                } else {
                    footerFxLayer.removeChild?.(item);
                }
            }, durMs + 80);
        };

        const triggerFooterExplosionShockwave = (detLocalX, detLocalY, shellRect, leadTone = 'gold', onComplete = null) => {
            if (reducedMotion.matches || forcedColors.matches) {
                onComplete?.();
                return;
            }

            if (explosionGlowTimer !== null) {
                window.clearTimeout?.(explosionGlowTimer);
                explosionGlowTimer = null;
            }
            footerShell.classList?.remove?.('is-exploding');
            void footerShell.offsetWidth;
            footerShell.classList?.add?.('is-exploding');
            explosionGlowTimer = window.setTimeout?.(() => {
                explosionGlowTimer = null;
                footerShell.classList?.remove?.('is-exploding');
            }, 960) ?? null;

            if (typeof document.createElement === 'function') {
                const flash = document.createElement('span');
                flash.className = 'footer-explosion-flash';
                if (flash.dataset) {
                    flash.dataset.tone = leadTone;
                }
                flash.setAttribute?.('data-tone', leadTone);
                flash.style?.setProperty?.('--sw-x', `${Math.round(detLocalX)}px`);
                flash.style?.setProperty?.('--sw-y', `${Math.round(detLocalY)}px`);
                pruneFooterFxChildren();
                footerFxLayer.appendChild?.(flash);
                window.setTimeout?.(() => {
                    if (typeof flash.remove === 'function') {
                        flash.remove();
                    } else {
                        footerFxLayer.removeChild?.(flash);
                    }
                }, 1100);

                const ring = document.createElement('span');
                ring.className = 'footer-shockwave-ring';
                if (ring.dataset) {
                    ring.dataset.tone = leadTone;
                }
                ring.setAttribute?.('data-tone', leadTone);
                ring.style?.setProperty?.('--sw-x', `${Math.round(detLocalX)}px`);
                ring.style?.setProperty?.('--sw-y', `${Math.round(detLocalY)}px`);
                pruneFooterFxChildren();
                footerFxLayer.appendChild?.(ring);
                window.setTimeout?.(() => {
                    if (typeof ring.remove === 'function') {
                        ring.remove();
                    } else {
                        footerFxLayer.removeChild?.(ring);
                    }
                }, 1140);

                for (let idx = 0; idx < 12; idx += 1) {
                    const spark = document.createElement('span');
                    spark.className = 'footer-explosion-spark';
                    const shape = footerSparkShapes[Math.floor(Math.random() * footerSparkShapes.length)];
                    const tone = idx < 5 ? leadTone : footerShotTones[Math.floor(Math.random() * footerShotTones.length)];
                    const sizePx = Math.round(10 + (Math.random() * 6));
                    if (spark.dataset) {
                        spark.dataset.shape = shape;
                        spark.dataset.tone = tone;
                    }
                    spark.setAttribute?.('data-shape', shape);
                    spark.setAttribute?.('data-tone', tone);
                    const angle = ((Math.PI * 2 * idx) / 12) + ((Math.random() - 0.5) * 0.38);
                    const dist = 44 + (Math.random() * 74);
                    const spinDeg = (idx % 2 === 0 ? 1 : -1) * Math.round(110 + (Math.random() * 150));
                    spark.style?.setProperty?.('--px', `${Math.round(detLocalX)}px`);
                    spark.style?.setProperty?.('--py', `${Math.round(detLocalY)}px`);
                    spark.style?.setProperty?.('--ex-size', `${sizePx}px`);
                    spark.style?.setProperty?.('--ex-dx', `${Math.round(Math.cos(angle) * dist)}px`);
                    spark.style?.setProperty?.('--ex-dy', `${Math.round(Math.sin(angle) * dist)}px`);
                    spark.style?.setProperty?.('--ex-rot', `${spinDeg}deg`);
                    spark.innerHTML = trinketSvgMap[shape] ?? trinketSvgMap.spark;
                    pruneFooterFxChildren();
                    footerFxLayer.appendChild?.(spark);
                    window.setTimeout?.(() => {
                        if (typeof spark.remove === 'function') {
                            spark.remove();
                        } else {
                            footerFxLayer.removeChild?.(spark);
                        }
                    }, 1140);
                }
            }

            const originX = shellRect.left + detLocalX;
            const originY = shellRect.top + detLocalY;

            // Shockwave blasts nearby rising footer trinkets outward smoothly just like Hero burst physics
            const liveTrinkets = [...new Set([
                ...(footerShell.querySelectorAll?.('[data-footer-trinket], .footer-shot-trinket') ?? []),
                ...(footerFxLayer.children ? [...footerFxLayer.children].filter((el) => el.classList?.contains?.('footer-shot-trinket')) : []),
            ])];

            const blastedTrinkets = [];
            liveTrinkets.forEach((trinket, idx) => {
                if (trinket.classList?.contains?.('is-exploder')) {
                    return;
                }
                const rect = trinket.getBoundingClientRect?.();
                if (!rect || (rect.width === 0 && rect.height === 0)) {
                    return;
                }
                const cx = rect.left + (rect.width * 0.5);
                const cy = rect.top + (rect.height * 0.5);
                const dx = cx - originX;
                const dy = cy - originY;
                const dist = Math.hypot(dx, dy);
                if (dist > 280) {
                    return;
                }
                const falloff = 1 - (dist / 280);
                const nx = dist > 4 ? (dx / dist) : Math.cos((idx + 1) * 1.3);
                const ny = dist > 4 ? (dy / dist) : Math.sin((idx + 1) * 1.3);
                const kick = 22 + (falloff * 52);

                trinket.classList?.add?.('is-blasted');
                trinket.style?.setProperty?.('--fpush-x', `${(nx * kick).toFixed(1)}px`);
                trinket.style?.setProperty?.('--fpush-y', `${(ny * kick).toFixed(1)}px`);
                trinket.style?.setProperty?.('--fpush-scale', (1 + (falloff * 0.22)).toFixed(3));
                blastedTrinkets.push(trinket);
            });

            if (blastedTrinkets.length) {
                if (blastResetTimer !== null) {
                    window.clearTimeout?.(blastResetTimer);
                    blastResetTimer = null;
                }
                blastResetTimer = window.setTimeout?.(() => {
                    blastResetTimer = null;
                    liveTrinkets.forEach((trinket) => {
                        trinket.classList?.remove?.('is-blasted');
                        trinket.style?.setProperty?.('--fpush-x', '0px');
                        trinket.style?.setProperty?.('--fpush-y', '0px');
                        trinket.style?.setProperty?.('--fpush-scale', '1');
                    });
                }, 260) ?? null;
            }

            if (footerShockTargets.length) {
                footerShockTargets.forEach((target, idx) => {
                    const rect = target.getBoundingClientRect?.();
                    const cx = rect ? (rect.left + (rect.width * 0.5)) : (originX + ((idx - 2) * 80));
                    const cy = rect ? (rect.top + (rect.height * 0.5)) : originY;
                    const dx = cx - originX;
                    const dy = cy - originY;
                    const dist = Math.hypot(dx, dy);
                    const nx = dist > 4 ? (dx / dist) : Math.cos((idx + 1) * 1.1);
                    const ny = dist > 4 ? (dy / dist) : -0.8;
                    const kick = 5 + (idx % 4);
                    target.classList?.add?.('is-shocked');
                    target.style?.setProperty?.('--fshock-x', `${(nx * kick).toFixed(1)}px`);
                    target.style?.setProperty?.('--fshock-y', `${(ny * kick).toFixed(1)}px`);
                    target.style?.setProperty?.('--fshock-scale', '1.012');
                });

                if (shockResetTimer !== null) {
                    window.clearTimeout?.(shockResetTimer);
                    shockResetTimer = null;
                }
                shockResetTimer = window.setTimeout?.(() => {
                    shockResetTimer = null;
                    footerShockTargets.forEach((target) => {
                        target.classList?.remove?.('is-shocked');
                        target.style?.setProperty?.('--fshock-x', '0px');
                        target.style?.setProperty?.('--fshock-y', '0px');
                        target.style?.setProperty?.('--fshock-scale', '1');
                    });
                }, 240) ?? null;
            }

            landingAudio.playFooterBoom();
            secretHunt.discover('footer_explosion');

            if (onComplete) {
                const completionTimer = window.setTimeout?.(() => {
                    onComplete();
                }, FOOTER_EXPLOSION_DURATION_MS) ?? null;
                if (completionTimer === null) {
                    onComplete();
                }
            }
        };

        footerShell.addEventListener?.('click', (event) => {
            if (reducedMotion.matches || forcedColors.matches) {
                return;
            }
            if (event.target?.closest?.('a, button, input, select, textarea, label')) {
                return;
            }
            const shellRect = footerShell.getBoundingClientRect?.() ?? { left: 0, top: 0, width: 1000, height: 480 };
            const now = nowMs();
            spamClickTimes = spamClickTimes.filter((t) => (now - t) < 1800);
            spamClickTimes.push(now);
            const spamLevel = spamClickTimes.length;
            const heat = Math.min(1, spamLevel / 6);
            footerShell.style?.setProperty?.('--footer-heat', heat.toFixed(2));
            footerShell.classList?.add?.('is-surging');
            if (heatDecayTimer !== null) {
                window.clearTimeout?.(heatDecayTimer);
                heatDecayTimer = null;
            }
            heatDecayTimer = window.setTimeout?.(() => {
                heatDecayTimer = null;
                footerShell.style?.setProperty?.('--footer-heat', '0');
                footerShell.classList?.remove?.('is-surging');
            }, 1800) ?? null;

            const surgeCount = Math.min(7, 2 + spamLevel);
            let armedExploderForClick = false;

            for (let i = 0; i < surgeCount; i += 1) {
                const kind = trinketShapeCycle[Math.floor(Math.random() * trinketShapeCycle.length)];
                const tone = footerShotTones[Math.floor(Math.random() * footerShotTones.length)];
                const shouldExplode = !armedExploderForClick
                    && i === 0
                    && spamLevel >= 3
                    && activeFooterExplosions < MAX_ACTIVE_FOOTER_EXPLOSIONS;

                if (shouldExplode) {
                    armedExploderForClick = true;
                    activeFooterExplosions += 1;
                    const xPct = (10 + (Math.random() * 80)).toFixed(1);
                    const riseMs = Math.round(420 + (Math.random() * 260));
                    const detTravel = -Math.round(Math.max(130, shellRect.height * (0.35 + (Math.random() * 0.37))));
                    const detDx = Math.round(-22 + (Math.random() * 44));
                    spawnFooterShot({
                        xPct,
                        kind,
                        tone,
                        size: Math.round(18 + (Math.random() * 6)),
                        dx: detDx,
                        dy: detTravel,
                        rot: Math.round(-36 + (Math.random() * 72)),
                        durMs: riseMs,
                        opacity: 0.94,
                        exploder: true,
                    });
                    const detLocalX = Math.max(48, Math.min(shellRect.width - 48, ((Number(xPct) / 100) * shellRect.width) + detDx));
                    const detLocalY = Math.max(44, shellRect.height + detTravel);
                    window.setTimeout?.(() => {
                        triggerFooterExplosionShockwave(detLocalX, detLocalY, shellRect, tone, () => {
                            activeFooterExplosions = Math.max(0, activeFooterExplosions - 1);
                        });
                    }, riseMs);
                } else {
                    const xPct = (4 + (Math.random() * 92)).toFixed(1);
                    const durMs = Math.round(2000 + (Math.random() * 1300));
                    spawnFooterShot({
                        xPct,
                        kind,
                        tone,
                        size: Math.round(12 + (Math.random() * 12)),
                        dx: Math.round(-32 + (Math.random() * 64)),
                        dy: -Math.round(380 + (Math.random() * 140)),
                        rot: Math.round(-48 + (Math.random() * 96)),
                        durMs,
                        opacity: 0.56 + (Math.random() * 0.32),
                    });
                }
            }

            if (spamLevel >= 2) {
                landingAudio.playPentatonicPop((spamLevel - 1) % 7);
            } else {
                landingAudio.playPaperWhoosh();
            }
        });
    }

    const heroCrestWrap = document.querySelector?.('[data-hero-crest-wrap]') ?? null;
    const heroCrestImg = document.querySelector?.('[data-hero-crest]') ?? null;
    const heroCrestWhisper = document.querySelector?.('[data-hero-crest-whisper]') ?? null;

    if (heroCrestWrap && heroCrestImg) {
        let crestTapTimes = [];
        let crestSpinTimer = null;
        let crestWhisperTimer = null;

        if (hasHoverPointer && allowsMotion) {
            heroCrestWrap.addEventListener?.('pointermove', (event) => {
                if (reducedMotion.matches || forcedColors.matches) {
                    return;
                }
                const rect = heroCrestWrap.getBoundingClientRect?.();
                if (!rect || rect.width <= 0 || rect.height <= 0) {
                    return;
                }
                const nx = Math.max(-1, Math.min(1, (((event.clientX - rect.left) / rect.width) - 0.5) * 2));
                const ny = Math.max(-1, Math.min(1, (((event.clientY - rect.top) / rect.height) - 0.5) * 2));
                heroCrestImg.classList?.add?.('is-tilting');
                heroCrestImg.style?.setProperty?.('--crest-rx', `${(-ny * 14).toFixed(2)}deg`);
                heroCrestImg.style?.setProperty?.('--crest-ry', `${(nx * 14).toFixed(2)}deg`);
                heroCrestImg.style?.setProperty?.('--crest-scale', '1.04');
            });

            heroCrestWrap.addEventListener?.('pointerleave', () => {
                heroCrestImg.classList?.remove?.('is-tilting');
                heroCrestImg.style?.setProperty?.('--crest-rx', '0deg');
                heroCrestImg.style?.setProperty?.('--crest-ry', '0deg');
                heroCrestImg.style?.setProperty?.('--crest-scale', '1');
            });
        }

        const spawnCrestSparks = () => {
            if (typeof document.createElement !== 'function' || reducedMotion.matches || forcedColors.matches) {
                return;
            }
            const tones = ['green', 'gold', 'crimson'];
            for (let i = 0; i < 8; i += 1) {
                const spark = document.createElement('span');
                spark.className = 'hero-crest-spark';
                const tone = tones[i % tones.length];
                if (spark.dataset) {
                    spark.dataset.tone = tone;
                }
                spark.setAttribute?.('data-tone', tone);
                const angle = (Math.PI * 2 * i) / 8;
                const dist = 54 + ((i % 2) * 18);
                spark.style?.setProperty?.('--cx', `${Math.round(Math.cos(angle) * dist)}px`);
                spark.style?.setProperty?.('--cy', `${Math.round(Math.sin(angle) * dist)}px`);
                heroCrestWrap.appendChild?.(spark);
                window.setTimeout?.(() => {
                    if (typeof spark.remove === 'function') {
                        spark.remove();
                    } else {
                        heroCrestWrap.removeChild?.(spark);
                    }
                }, 720);
            }
        };

        heroCrestImg.addEventListener?.('click', () => {
            if (reducedMotion.matches || forcedColors.matches) {
                return;
            }
            const now = nowMs();
            crestTapTimes = crestTapTimes.filter((t) => (now - t) < 2400);
            crestTapTimes.push(now);

            if (crestTapTimes.length < 5) {
                landingAudio.playPentatonicPop(crestTapTimes.length - 1);
                return;
            }

            crestTapTimes = [];
            if (crestSpinTimer !== null) {
                window.clearTimeout?.(crestSpinTimer);
            }
            heroCrestImg.classList?.remove?.('is-spinning');
            void heroCrestImg.offsetWidth;
            heroCrestImg.classList?.add?.('is-spinning');
            crestSpinTimer = window.setTimeout?.(() => {
                crestSpinTimer = null;
                heroCrestImg.classList?.remove?.('is-spinning');
            }, 880) ?? null;

            spawnCrestSparks();
            landingAudio.playCelebrationArpeggio();
            secretHunt.discover('crest');

            if (heroCrestWhisper) {
                if (crestWhisperTimer !== null) {
                    window.clearTimeout?.(crestWhisperTimer);
                }
                heroCrestWhisper.textContent = 'Est. 2017 · San Pedro, Laguna';
                heroCrestWhisper.hidden = false;
                heroCrestWhisper.classList?.add?.('is-visible');
                crestWhisperTimer = window.setTimeout?.(() => {
                    crestWhisperTimer = null;
                    heroCrestWhisper.classList?.remove?.('is-visible');
                    heroCrestWhisper.hidden = true;
                }, 2800) ?? null;
            }
        });
    }

    const heroEstFact = document.querySelector?.('[data-hero-est-fact]') ?? null;
    const heroEstValue = heroEstFact?.querySelector?.('[data-hero-est-value]') ?? document.querySelector?.('[data-hero-est-value]') ?? null;

    if (heroEstFact && heroEstValue) {
        const estYear = Number(heroEstFact.dataset?.estYear ?? 2017) || 2017;
        const yearsServing = Math.max(1, new Date().getFullYear() - estYear);
        const tenureLabel = `${yearsServing} ${yearsServing === 1 ? 'year' : 'years'}`;
        let estPinned = false;
        let estSwapTimer = null;

        const setEstDisplay = (showTenure) => {
            const targetText = showTenure ? tenureLabel : String(estYear);
            if (showTenure) {
                secretHunt.discover('established');
            }
            if (heroEstValue.textContent === targetText) {
                return;
            }
            if (estSwapTimer !== null) {
                window.clearTimeout?.(estSwapTimer);
                estSwapTimer = null;
            }
            heroEstValue.classList?.add?.('is-swapping');
            estSwapTimer = window.setTimeout?.(() => {
                estSwapTimer = null;
                heroEstValue.textContent = targetText;
                heroEstValue.classList?.remove?.('is-swapping');
            }, 120) ?? null;
            if (estSwapTimer === null) {
                heroEstValue.textContent = targetText;
                heroEstValue.classList?.remove?.('is-swapping');
            }
        };

        const toggleEstPinned = () => {
            estPinned = !estPinned;
            heroEstFact.setAttribute?.('aria-pressed', String(estPinned));
            setEstDisplay(estPinned);
            landingAudio.playQuoteTick();
        };

        heroEstFact.addEventListener?.('click', toggleEstPinned);
        if (heroEstFact.tagName?.toUpperCase?.() !== 'BUTTON') {
            heroEstFact.addEventListener?.('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault?.();
                    toggleEstPinned();
                }
            });
        }

        if (hasHoverPointer && allowsMotion) {
            heroEstFact.addEventListener?.('pointerenter', () => {
                if (!estPinned) {
                    setEstDisplay(true);
                }
            });
            heroEstFact.addEventListener?.('pointerleave', () => {
                if (!estPinned) {
                    setEstDisplay(false);
                }
            });
        }
    }

    const squadronLayer = document.querySelector?.('[data-tala-squadron-layer]') ?? null;
    const squadronWhisper = document.querySelector?.('[data-tala-squadron-whisper]') ?? null;

    if (squadronLayer || squadronWhisper) {
        let typedBuffer = '';
        let lastSquadronAt = 0;
        let squadronLayerTimer = null;
        let squadronWhisperTimer = null;
        let squadronBlastResetTimer = null;
        let squadronBlastCleanupTimer = null;
        let squadronShockResetTimer = null;
        let squadronShockCleanupTimer = null;
        let squadronFooterBlastResetTimer = null;
        let activeSquadronShockTargets = [];

        const SQUADRON_SHOCK_SELECTOR = [
            '[data-singularity-target]',
            '.bento-card',
            '.about-deck-panel',
            '.calendar-heading',
            '.calendar-term-switch',
            '.calendar-term-panel:not([hidden])',
            '.catalog-heading',
            '.program-filters',
            '.discovery-intro > *',
            '.accordion-custom .accordion-item',
            '.visit-guidelines-strip',
            '.visit-map',
            '[data-footer-shock-target]',
        ].join(', ');

        const launchTalaSquadron = () => {
            if (reducedMotion.matches || forcedColors.matches) {
                return;
            }
            const tones = ['starlight', 'gold', 'sapphire', 'violet', 'rose'];
            const kinds = ['plane', 'star', 'spark', 'plane', 'ring', 'plus', 'dot', 'star'];
            const sparkKinds = ['spark', 'star', 'plus', 'plane', 'ring', 'dot'];

            const viewportW = window.innerWidth || 1280;
            const viewportH = window.innerHeight || 800;
            const originX = viewportW * 0.5;
            const originY = viewportH;

            if (squadronLayer) {
                if (squadronLayerTimer !== null) {
                    window.clearTimeout?.(squadronLayerTimer);
                    squadronLayerTimer = null;
                }
                squadronLayer.classList?.remove?.('is-active');
                void squadronLayer.offsetWidth;
                squadronLayer.classList?.add?.('is-active');
                squadronLayerTimer = window.setTimeout?.(() => {
                    squadronLayerTimer = null;
                    squadronLayer.classList?.remove?.('is-active');
                }, 3100) ?? null;

                if (typeof document.createElement === 'function') {
                    const flash = document.createElement('span');
                    flash.className = 'tala-squadron-flash';
                    squadronLayer.appendChild?.(flash);
                    window.setTimeout?.(() => {
                        if (typeof flash.remove === 'function') {
                            flash.remove();
                        } else {
                            squadronLayer.removeChild?.(flash);
                        }
                    }, 1140);

                    const shockRing = document.createElement('span');
                    shockRing.className = 'tala-squadron-shock-ring';
                    squadronLayer.appendChild?.(shockRing);
                    window.setTimeout?.(() => {
                        if (typeof shockRing.remove === 'function') {
                            shockRing.remove();
                        } else {
                            squadronLayer.removeChild?.(shockRing);
                        }
                    }, 1290);

                    for (let idx = 0; idx < 18; idx += 1) {
                        const spark = document.createElement('span');
                        spark.className = 'tala-squadron-spark';
                        const shape = sparkKinds[Math.floor(Math.random() * sparkKinds.length)];
                        const tone = tones[Math.floor(Math.random() * tones.length)];
                        const sizePx = Math.round(11 + (Math.random() * 8));
                        if (spark.dataset) {
                            spark.dataset.shape = shape;
                            spark.dataset.tone = tone;
                        }
                        spark.setAttribute?.('data-shape', shape);
                        spark.setAttribute?.('data-tone', tone);
                        const baseAngleDeg = -165 + ((idx / 17) * 150) + ((Math.random() - 0.5) * 10);
                        const angle = (baseAngleDeg * Math.PI) / 180;
                        const dist = 120 + (Math.random() * 200);
                        const spinDeg = (idx % 2 === 0 ? 1 : -1) * Math.round(110 + (Math.random() * 150));

                        spark.style?.setProperty?.('--ex-size', `${sizePx}px`);
                        spark.style?.setProperty?.('--ex-dx', `${Math.round(Math.cos(angle) * dist)}px`);
                        spark.style?.setProperty?.('--ex-dy', `${Math.round(Math.sin(angle) * dist)}px`);
                        spark.style?.setProperty?.('--ex-rot', `${spinDeg}deg`);
                        spark.innerHTML = trinketSvgMap[shape] ?? trinketSvgMap.spark;
                        squadronLayer.appendChild?.(spark);
                        window.setTimeout?.(() => {
                            if (typeof spark.remove === 'function') {
                                spark.remove();
                            } else {
                                squadronLayer.removeChild?.(spark);
                            }
                        }, 1160);
                    }

                    for (let idx = 0; idx < 32; idx += 1) {
                        const item = document.createElement('span');
                        item.className = 'tala-squadron-item';
                        const kind = idx === 0
                            ? 'plane'
                            : (idx === 1 ? 'star' : kinds[Math.floor(Math.random() * kinds.length)]);
                        const tone = tones[Math.floor(Math.random() * tones.length)];
                        if (item.dataset) {
                            item.dataset.kind = kind;
                            item.dataset.tone = tone;
                        }
                        item.setAttribute?.('data-kind', kind);
                        item.setAttribute?.('data-tone', tone);
                        const xPct = (3 + (Math.random() * 94)).toFixed(1);
                        const sizePx = kind === 'plane'
                            ? Math.round(16 + (Math.random() * 24))
                            : Math.round(10 + (Math.random() * 26));
                        const durMs = Math.round(920 + (Math.random() * 560));
                        const delayMs = Math.round(Math.random() * 1450);
                        const driftPx = Math.round(-48 + (Math.random() * 96));
                        const tiltDeg = (driftPx * 0.12).toFixed(1);
                        const tailPx = Math.round(115 + (sizePx * 3.8) + (Math.random() * 65));
                        const tailWidth = `${Math.round(10 + (sizePx * 0.45))}px`;

                        item.style?.setProperty?.('--sq-x', `${xPct}vw`);
                        item.style?.setProperty?.('--sq-size', `${sizePx}px`);
                        item.style?.setProperty?.('--sq-dur', `${durMs}ms`);
                        item.style?.setProperty?.('--sq-delay', `${delayMs}ms`);
                        item.style?.setProperty?.('--sq-drift', `${driftPx}px`);
                        item.style?.setProperty?.('--sq-tilt', `${tiltDeg}deg`);
                        item.style?.setProperty?.('--sq-tail', `${tailPx}px`);
                        item.style?.setProperty?.('--sq-tail-w', tailWidth);
                        item.innerHTML = trinketSvgMap[kind] ?? trinketSvgMap.spark;
                        squadronLayer.appendChild?.(item);
                        window.setTimeout?.(() => {
                            if (typeof item.remove === 'function') {
                                item.remove();
                            } else {
                                squadronLayer.removeChild?.(item);
                            }
                        }, durMs + delayMs + 220);
                    }
                }
            }

            const squadronFgTrinkets = fgTrinkets.length
                ? fgTrinkets
                : [...(document.querySelectorAll?.('.landing-fg-trinket') ?? [])];
            if (squadronFgTrinkets.length && !fgTrinketsContainer?.classList?.contains?.('is-gravity-active')) {
                if (squadronBlastResetTimer !== null) {
                    window.clearTimeout?.(squadronBlastResetTimer);
                    squadronBlastResetTimer = null;
                }
                if (squadronBlastCleanupTimer !== null) {
                    window.clearTimeout?.(squadronBlastCleanupTimer);
                    squadronBlastCleanupTimer = null;
                }
                const maxRadius = Math.max(480, Math.hypot(viewportW * 0.55, viewportH));
                squadronFgTrinkets.forEach((trinket, idx) => {
                    const rect = trinket.getBoundingClientRect?.();
                    if (!rect || (rect.width === 0 && rect.height === 0)) {
                        return;
                    }
                    const cx = rect.left + (rect.width * 0.5);
                    const cy = rect.top + (rect.height * 0.5);
                    const dx = cx - originX;
                    const dy = cy - originY;
                    const dist = Math.hypot(dx, dy);
                    const falloff = Math.max(0.18, 1 - (dist / maxRadius));
                    const nx = dist > 4 ? (dx / dist) : Math.cos((idx + 1) * 1.1);
                    const ny = dist > 4 ? (dy / dist) : -0.9;
                    const kick = 24 + (falloff * 48);

                    trinket.classList?.remove?.('is-squadron-blast-settling');
                    trinket.classList?.add?.('is-squadron-blasted');
                    trinket.style?.setProperty?.('--gx', `${(nx * kick).toFixed(1)}px`);
                    trinket.style?.setProperty?.('--gy', `${(ny * kick).toFixed(1)}px`);
                });

                squadronBlastResetTimer = window.setTimeout?.(() => {
                    squadronBlastResetTimer = null;
                    if (fgTrinketsContainer?.classList?.contains?.('is-gravity-active')) {
                        return;
                    }
                    squadronFgTrinkets.forEach((trinket) => {
                        trinket.classList?.remove?.('is-squadron-blasted');
                        trinket.classList?.add?.('is-squadron-blast-settling');
                        trinket.style?.setProperty?.('--gx', '0px');
                        trinket.style?.setProperty?.('--gy', '0px');
                    });
                    squadronBlastCleanupTimer = window.setTimeout?.(() => {
                        squadronBlastCleanupTimer = null;
                        squadronFgTrinkets.forEach((trinket) => {
                            trinket.classList?.remove?.('is-squadron-blast-settling');
                            trinket.style?.removeProperty?.('--gx');
                            trinket.style?.removeProperty?.('--gy');
                        });
                    }, 920) ?? null;
                }, 260) ?? null;
            }

            const footerVisibleTrinkets = [...(document.querySelectorAll?.('[data-footer-trinket], .footer-shot-trinket') ?? [])].filter((el) => {
                const rect = el.getBoundingClientRect?.();
                if (!rect || (rect.width === 0 && rect.height === 0)) {
                    return false;
                }
                const rectBottom = rect.bottom ?? (rect.top + rect.height);
                return rectBottom > -40 && rect.top < (viewportH + 40);
            });
            if (footerVisibleTrinkets.length) {
                if (squadronFooterBlastResetTimer !== null) {
                    window.clearTimeout?.(squadronFooterBlastResetTimer);
                    squadronFooterBlastResetTimer = null;
                }
                const maxFooterRadius = Math.max(420, Math.hypot(viewportW * 0.55, viewportH));
                footerVisibleTrinkets.forEach((trinket, idx) => {
                    if (trinket.classList?.contains?.('is-exploder')) {
                        return;
                    }
                    const rect = trinket.getBoundingClientRect();
                    const cx = rect.left + (rect.width * 0.5);
                    const cy = rect.top + (rect.height * 0.5);
                    const dx = cx - originX;
                    const dy = cy - originY;
                    const dist = Math.hypot(dx, dy);
                    const falloff = Math.max(0.2, 1 - (dist / maxFooterRadius));
                    const nx = dist > 4 ? (dx / dist) : Math.cos((idx + 1) * 1.2);
                    const ny = dist > 4 ? (dy / dist) : -0.9;
                    const kick = 22 + (falloff * 50);

                    trinket.classList?.add?.('is-blasted');
                    trinket.style?.setProperty?.('--fpush-x', `${(nx * kick).toFixed(1)}px`);
                    trinket.style?.setProperty?.('--fpush-y', `${(ny * kick).toFixed(1)}px`);
                    trinket.style?.setProperty?.('--fpush-scale', (1 + (falloff * 0.22)).toFixed(3));
                });

                squadronFooterBlastResetTimer = window.setTimeout?.(() => {
                    squadronFooterBlastResetTimer = null;
                    footerVisibleTrinkets.forEach((trinket) => {
                        trinket.classList?.remove?.('is-blasted');
                        trinket.style?.setProperty?.('--fpush-x', '0px');
                        trinket.style?.setProperty?.('--fpush-y', '0px');
                        trinket.style?.setProperty?.('--fpush-scale', '1');
                    });
                }, 260) ?? null;
            }

            if (activeSquadronShockTargets.length) {
                activeSquadronShockTargets.forEach((target) => {
                    target.classList?.remove?.('is-squadron-shocked', 'is-squadron-shock-settling');
                    target.style?.removeProperty?.('--sq-shock-x');
                    target.style?.removeProperty?.('--sq-shock-y');
                    target.style?.removeProperty?.('--sq-shock-scale');
                    target.style?.removeProperty?.('--sq-shock-delay');
                });
                activeSquadronShockTargets = [];
            }

            const rawShockCandidates = [...new Set([...(document.querySelectorAll?.(SQUADRON_SHOCK_SELECTOR) ?? [])])];
            const scrolledPastHero = (window.scrollY || 0) >= (viewportH * 0.85);
            const visibleCandidates = rawShockCandidates.filter((el) => {
                if (el.hidden === true) {
                    return false;
                }
                if (scrolledPastHero && el.closest?.('.hero-section')) {
                    return false;
                }
                const rect = el.getBoundingClientRect?.();
                if (!rect || rect.width <= 0 || rect.height <= 0) {
                    return false;
                }
                const rectBottom = rect.bottom ?? (rect.top + rect.height);
                return rectBottom > -40 && rect.top < (viewportH + 40);
            });
            const squadronShockTargets = visibleCandidates.filter((el) => (
                !visibleCandidates.some((other) => other !== el && el.contains?.(other))
            ));

            if (squadronShockTargets.length) {
                if (squadronShockResetTimer !== null) {
                    window.clearTimeout?.(squadronShockResetTimer);
                    squadronShockResetTimer = null;
                }
                if (squadronShockCleanupTimer !== null) {
                    window.clearTimeout?.(squadronShockCleanupTimer);
                    squadronShockCleanupTimer = null;
                }
                activeSquadronShockTargets = squadronShockTargets;
                squadronShockTargets.forEach((target) => {
                    const rect = target.getBoundingClientRect();
                    const cx = rect.left + (rect.width * 0.5);
                    const cy = rect.top + (rect.height * 0.5);
                    const dx = cx - originX;
                    const dy = cy - originY;
                    const dist = Math.hypot(dx, dy);
                    const nx = dist > 4 ? (dx / dist) : 0;
                    const ny = dist > 4 ? (dy / dist) : -1;
                    const verticalProx = Math.max(0, Math.min(1, cy / viewportH));
                    const waveDelayMs = Math.round((1 - verticalProx) * 220);
                    const kick = 7 + (verticalProx * 8);
                    const swellScale = (1.01 + (verticalProx * 0.008)).toFixed(3);

                    target.classList?.remove?.('is-squadron-shock-settling');
                    target.classList?.add?.('is-squadron-shocked');
                    target.style?.setProperty?.('--sq-shock-x', `${(nx * kick).toFixed(1)}px`);
                    target.style?.setProperty?.('--sq-shock-y', `${(ny * kick).toFixed(1)}px`);
                    target.style?.setProperty?.('--sq-shock-scale', swellScale);
                    target.style?.setProperty?.('--sq-shock-delay', `${waveDelayMs}ms`);
                });

                squadronShockResetTimer = window.setTimeout?.(() => {
                    squadronShockResetTimer = null;
                    const settlingTargets = activeSquadronShockTargets;
                    settlingTargets.forEach((target) => {
                        target.classList?.remove?.('is-squadron-shocked');
                        target.classList?.add?.('is-squadron-shock-settling');
                        target.style?.setProperty?.('--sq-shock-x', '0px');
                        target.style?.setProperty?.('--sq-shock-y', '0px');
                        target.style?.setProperty?.('--sq-shock-scale', '1');
                    });
                    squadronShockCleanupTimer = window.setTimeout?.(() => {
                        squadronShockCleanupTimer = null;
                        settlingTargets.forEach((target) => {
                            target.classList?.remove?.('is-squadron-shock-settling');
                            target.style?.removeProperty?.('--sq-shock-x');
                            target.style?.removeProperty?.('--sq-shock-y');
                            target.style?.removeProperty?.('--sq-shock-scale');
                            target.style?.removeProperty?.('--sq-shock-delay');
                        });
                        if (activeSquadronShockTargets === settlingTargets) {
                            activeSquadronShockTargets = [];
                        }
                    }, 1060) ?? null;
                }, 260) ?? null;
            }

            landingAudio.playFooterBoom();
            landingAudio.playSquadronFanfare();
            secretHunt.discover('tala_stars');

            if (squadronWhisper) {
                if (squadronWhisperTimer !== null) {
                    window.clearTimeout?.(squadronWhisperTimer);
                }
                squadronWhisper.textContent = 'TALA · Shooting stars in flight';
                squadronWhisper.hidden = false;
                squadronWhisper.classList?.add?.('is-visible');
                squadronWhisperTimer = window.setTimeout?.(() => {
                    squadronWhisperTimer = null;
                    squadronWhisper.classList?.remove?.('is-visible');
                    squadronWhisper.hidden = true;
                }, 3000) ?? null;
            }
        };

        document.addEventListener?.('keydown', (event) => {
            if (!event || event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }
            const key = typeof event.key === 'string' ? event.key.toLowerCase() : '';
            if (key.length !== 1 || key < 'a' || key > 'z') {
                return;
            }
            if (reducedMotion.matches || forcedColors.matches || document.body?.classList?.contains?.('is-singularity-suspended')) {
                return;
            }
            if (event.target?.closest?.('input, textarea, select, [contenteditable]')) {
                return;
            }
            if (document.querySelector?.('.modal.show, dialog[open]')) {
                return;
            }

            typedBuffer = (typedBuffer + key).slice(-4);
            if (typedBuffer === 'tala') {
                const now = nowMs();
                if ((now - lastSquadronAt) >= 2500) {
                    lastSquadronAt = now;
                    typedBuffer = '';
                    launchTalaSquadron();
                }
            }
        });
    }

    const heroSection = document.querySelector?.('.hero-section') ?? null;
    const gravityTrinkets = [
        ...fgTrinkets,
        ...(document.querySelectorAll?.('.landing-ambient .tala-ambient-trinket') ?? []),
    ];
    const gravityAuroras = [...(document.querySelectorAll?.('.landing-ambient .tala-ambient-glow, .landing-aurora-blob') ?? [])];
    const ambientStageEl = document.querySelector?.('.landing-ambient-stage') ?? null;
    const gravityRing = document.querySelector?.('[data-hero-gravity-ring]') ?? null;
    const singularityArc = document.querySelector?.('[data-hero-singularity-arc]') ?? null;
    const singularityCore = document.querySelector?.('[data-hero-singularity-core]') ?? null;
    const singularityVoid = document.querySelector?.('[data-hero-singularity-void]') ?? null;
    const singularityCanvas = document.querySelector?.('[data-hero-singularity-canvas]') ?? null;
    const singularityFlash = document.querySelector?.('[data-hero-singularity-flash]') ?? null;
    const singularityShockwave = document.querySelector?.('[data-hero-singularity-shockwave]') ?? null;
    const singularityStage = document.querySelector?.('[data-hero-singularity-stage]') ?? null;
    const singularityControls = document.querySelector?.('[data-hero-singularity-controls]') ?? null;
    const singularityQuoteEl = document.querySelector?.('[data-singularity-quote]') ?? null;
    const singularityAuthorEl = document.querySelector?.('[data-singularity-author]') ?? null;
    const singularityCounterEl = document.querySelector?.('[data-singularity-counter]') ?? null;
    const singularityReleaseBtn = document.querySelector?.('[data-singularity-release]') ?? null;
    const singularityNextBtn = document.querySelector?.('[data-singularity-next]') ?? null;
    const singularitySoundBtn = document.querySelector?.('[data-singularity-sound]') ?? null;
    const singularitySoundLabel = document.querySelector?.('[data-singularity-sound-label]') ?? null;
    const singularityTargetEls = [...(document.querySelectorAll?.('[data-singularity-target]') ?? [])];
    const burstSparkEls = [...(document.querySelectorAll?.('[data-hero-burst-spark]') ?? [])];

    const singularityQuotes = [
        {
            text: 'Nothing in life is to be feared, it is only to be understood. Now is the time to understand more, so that we may fear less.',
            author: 'Marie Curie',
        },
        {
            text: 'All human beings by nature desire to know.',
            author: 'Aristotle',
        },
        {
            text: 'Without education and liberty, which are the soil and the sun of man, no reform is possible, no measure can give the result desired.',
            author: 'José Rizal',
        },
        {
            text: 'Somewhere, something incredible is waiting to be known.',
            author: 'Carl Sagan',
        },
        {
            text: 'As long as you live, keep learning how to live.',
            author: 'Seneca',
        },
        {
            text: 'Study hard what interests you the most in the most undisciplined, irreverent and original manner possible.',
            author: 'Richard Feynman',
        },
        {
            text: 'If I have seen further, it is by standing on the shoulders of giants.',
            author: 'Isaac Newton',
        },
    ];

    if (heroSection && (gravityTrinkets.length > 0 || gravityAuroras.length > 0) && typeof window.requestAnimationFrame === 'function') {
        const interactiveSelector = 'a, button, input, select, textarea, label, [role="button"], .navbar, .sheet-drag-handle, .school-identity-crest';
        const goldenAngle = 2.399963229728653;
        const holdThresholdMs = 150;
        const deepPullStartMs = 1300;
        const singularityLockMs = 2850;
        const singularityArcCircumference = 339.292;
        const moveCancelPx = 12;
        const singularityAudio = landingAudio;

        const bodies = gravityTrinkets.map((el, index) => ({
            el,
            isFg: fgTrinkets.includes(el),
            homeX: 0,
            homeY: 0,
            x: 0,
            y: 0,
            vx: 0,
            vy: 0,
            rot: 0,
            vrot: 0,
            scale: 1,
            orbitAngle: index * goldenAngle,
            orbitSpeed: (index % 2 === 0 ? 1 : -1) * (1.35 + ((index % 5) * 0.28)),
            orbitBaseRadius: 26 + ((index * 11) % 42),
        }));

        const auroraBodies = gravityAuroras.map((el, index) => ({
            el,
            homeX: 0,
            homeY: 0,
            x: 0,
            y: 0,
            vx: 0,
            vy: 0,
            scale: 1,
            vscale: 0,
            orbitAngle: index * 2.0943951023931953,
            orbitRadius: 36 + (index * 18),
        }));

        const createConstellationField = () => {
            const ctx = typeof singularityCanvas?.getContext === 'function'
                ? singularityCanvas.getContext('2d')
                : null;
            let width = window.innerWidth || 1280;
            let height = window.innerHeight || 800;
            let stars = [];
            let burstParticles = [];
            let meteor = null;
            let nextMeteorAt = 3.2;
            let ignitionAge = 0;
            let cursorX = null;
            let cursorY = null;
            let exploding = false;
            let fadeAlpha = 1;
            let themeMix = 1; // 0 = light mode, 1 = dark mode

            const isDarkTheme = () => (
                document.documentElement?.classList?.contains?.('dark')
                || document.documentElement?.getAttribute?.('data-bs-theme') === 'dark'
            );

            const mixChannel = (lightVal, darkVal, mix) => Math.round(lightVal + ((darkVal - lightVal) * mix));

            // Astronomical spectral star classes (zero green), adapting between Light and Dark sky
            const starPalettes = [
                { light: [37, 99, 235], dark: [147, 197, 253] },   // 0: Blue-white (O/B)
                { light: [30, 27, 75], dark: [248, 250, 252] },    // 1: Pure starlight (A)
                { light: [124, 58, 237], dark: [196, 181, 253] },  // 2: Cosmic violet
                { light: [180, 83, 9], dark: [253, 230, 138] },    // 3: Champagne gold (F/G)
                { light: [190, 24, 93], dark: [251, 182, 206] },   // 4: Rose-quartz
                { light: [194, 65, 12], dark: [253, 186, 116] },   // 5: Warm coral-peach (K/M)
            ];

            const resize = () => {
                width = window.innerWidth || 1280;
                height = window.innerHeight || 800;
                if (!singularityCanvas || !ctx) {
                    return;
                }
                const dpr = Math.min(2, window.devicePixelRatio || 1);
                singularityCanvas.width = Math.round(width * dpr);
                singularityCanvas.height = Math.round(height * dpr);
                ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            };

            const spawnBurstParticles = (ox, oy, count = 28) => {
                burstParticles = Array.from({ length: count }, (_, idx) => {
                    const angle = ((Math.PI * 2 * idx) / count) + ((Math.random() - 0.5) * 0.28);
                    const speed = 240 + (Math.random() * 520);
                    return {
                        x: ox,
                        y: oy,
                        prevX: ox,
                        prevY: oy,
                        vx: Math.cos(angle) * speed,
                        vy: Math.sin(angle) * speed,
                        age: 0,
                        life: 0.45 + (Math.random() * 0.4),
                        size: 1.2 + (Math.random() * 1.4),
                        paletteIndex: idx % starPalettes.length,
                    };
                });
            };

            const seed = (originX, originY) => {
                if (!ctx) {
                    return;
                }
                resize();
                exploding = false;
                fadeAlpha = 1;
                ignitionAge = 0;
                meteor = null;
                nextMeteorAt = 2.6 + (Math.random() * 2.4);
                themeMix = isDarkTheme() ? 1 : 0;
                const ox = originX ?? (width * 0.5);
                const oy = originY ?? (height * 0.5);
                const total = width < 640 ? 64 : 108;
                const nodeCount = Math.round(total * 0.42);
                const beaconCount = Math.min(10, Math.round(nodeCount * 0.24));
                stars = Array.from({ length: total }, (_, idx) => {
                    const isNode = idx < nodeCount;
                    const isBeacon = idx < beaconCount;
                    const paletteIndex = (idx * 5 + (isNode ? 0 : 2)) % starPalettes.length;
                    const driftAngle = (idx * goldenAngle) + (Math.random() * 0.4);
                    const speed = isNode ? (5 + (Math.random() * 9)) : (2 + (Math.random() * 5));
                    const targetX = Math.random() * width;
                    const targetY = Math.random() * height;
                    const birthAngle = (idx * goldenAngle) + (Math.random() * 0.6);
                    const birthRadius = 2 + (Math.random() * 16);
                    const startX = ox + (Math.cos(birthAngle) * birthRadius);
                    const startY = oy + (Math.sin(birthAngle) * birthRadius);
                    const dx = targetX - startX;
                    const dy = targetY - startY;
                    const dist = Math.hypot(dx, dy);
                    return {
                        x: startX,
                        y: startY,
                        startX,
                        startY,
                        targetX,
                        targetY,
                        swirlSign: idx % 2 === 0 ? 1 : -1,
                        swirlAmp: Math.min(34, dist * 0.14),
                        born: false,
                        vx: Math.cos(driftAngle) * speed,
                        vy: Math.sin(driftAngle) * speed,
                        driftVx: Math.cos(driftAngle) * speed,
                        driftVy: Math.sin(driftAngle) * speed,
                        radius: isBeacon
                            ? (2.15 + (Math.random() * 1.15))
                            : (isNode ? (1.35 + (Math.random() * 1.25)) : (0.65 + (Math.random() * 0.85))),
                        isNode,
                        isBeacon,
                        paletteIndex,
                        phase: Math.random() * Math.PI * 2,
                        twinkleSpeed: 1.1 + (Math.random() * 1.8),
                    };
                });
                spawnBurstParticles(ox, oy, width < 640 ? 20 : 30);
            };

            const pulse = (originX, originY) => {
                const ox = originX ?? (width * 0.5);
                const oy = originY ?? (height * 0.5);
                stars.forEach((star) => {
                    const dx = star.x - ox;
                    const dy = star.y - oy;
                    const dist = Math.max(40, Math.hypot(dx, dy));
                    const nudge = 28 / Math.sqrt(dist * 0.04);
                    star.vx += (dx / dist) * nudge * 0.45;
                    star.vy += (dy / dist) * nudge * 0.45;
                });
            };

            const explode = (originX, originY) => {
                exploding = true;
                meteor = null;
                const ox = originX ?? (width * 0.5);
                const oy = originY ?? (height * 0.5);
                stars.forEach((star) => {
                    star.born = true;
                    const dx = star.x - ox;
                    const dy = star.y - oy;
                    const dist = Math.max(18, Math.hypot(dx, dy));
                    const speed = 260 + (Math.random() * 340);
                    star.vx = (dx / dist) * speed;
                    star.vy = (dy / dist) * speed;
                });
                spawnBurstParticles(ox, oy, width < 640 ? 18 : 26);
            };

            const clear = () => {
                stars = [];
                burstParticles = [];
                meteor = null;
                ignitionAge = 0;
                exploding = false;
                fadeAlpha = 0;
                cursorX = null;
                cursorY = null;
                if (ctx && singularityCanvas) {
                    ctx.clearRect(0, 0, width, height);
                }
            };

            const step = (dt, now) => {
                if (!ctx || (stars.length === 0 && burstParticles.length === 0)) {
                    return false;
                }

                ignitionAge += dt;

                if (exploding) {
                    fadeAlpha = Math.max(0, fadeAlpha - (dt * 1.8));
                    if (fadeAlpha <= 0.01 && burstParticles.length === 0) {
                        clear();
                        return false;
                    }
                }

                const targetMix = isDarkTheme() ? 1 : 0;
                themeMix += (targetMix - themeMix) * Math.min(1, dt * 4.8);

                ctx.clearRect(0, 0, width, height);

                const linkDist = width < 640 ? 128 : 172;
                const linkDistSq = linkDist * linkDist;
                const cursorLinkDistSq = 185 * 185;
                const drag = exploding ? Math.exp(-1.5 * dt) : Math.exp(-0.22 * dt);
                const burstDuration = 0.92;
                const birthProgress = Math.min(1, ignitionAge / burstDuration);
                const birthEase = 1 - Math.pow(1 - birthProgress, 3);
                const linkReveal = exploding ? 1 : Math.min(1, Math.max(0, (ignitionAge - 0.16) / 0.52));

                const starColors = starPalettes.map((pal) => [
                    mixChannel(pal.light[0], pal.dark[0], themeMix),
                    mixChannel(pal.light[1], pal.dark[1], themeMix),
                    mixChannel(pal.light[2], pal.dark[2], themeMix),
                ]);

                const cursorLineR = mixChannel(79, 253, themeMix);
                const cursorLineG = mixChannel(70, 230, themeMix);
                const cursorLineB = mixChannel(229, 138, themeMix);
                const lineStrengthScale = 0.24 + (themeMix * 0.13);

                for (let i = 0; i < stars.length; i += 1) {
                    const s = stars[i];
                    if (!exploding && !s.born && birthProgress < 1) {
                        const dx = s.targetX - s.startX;
                        const dy = s.targetY - s.startY;
                        const dist = Math.hypot(dx, dy) || 1;
                        const perpX = (-dy / dist) * s.swirlSign;
                        const perpY = (dx / dist) * s.swirlSign;
                        const swirlOffset = Math.sin(birthProgress * Math.PI) * s.swirlAmp * (1 - birthProgress);
                        s.x = s.startX + (dx * birthEase) + (perpX * swirlOffset);
                        s.y = s.startY + (dy * birthEase) + (perpY * swirlOffset);
                        continue;
                    }

                    if (!s.born) {
                        s.born = true;
                        s.x = s.targetX;
                        s.y = s.targetY;
                        s.vx = s.driftVx;
                        s.vy = s.driftVy;
                    }

                    s.x += s.vx * dt;
                    s.y += s.vy * dt;
                    if (!exploding) {
                        // Gentle zero-g drift with soft speed floor
                        s.vx *= drag;
                        s.vy *= drag;
                        const speed = Math.hypot(s.vx, s.vy);
                        if (speed < 4) {
                            const angle = s.phase + (now * 0.00025);
                            s.vx += Math.cos(angle) * 2.2 * dt;
                            s.vy += Math.sin(angle) * 2.2 * dt;
                        }
                        if (s.x < -20) { s.x = width + 20; }
                        if (s.x > width + 20) { s.x = -20; }
                        if (s.y < -20) { s.y = height + 20; }
                        if (s.y > height + 20) { s.y = -20; }
                    } else {
                        s.vx *= drag;
                        s.vy *= drag;
                    }
                }

                // Draw spectral constellation threads between guide stars
                if (linkReveal > 0.01) {
                    ctx.lineWidth = 0.85;
                    for (let i = 0; i < stars.length; i += 1) {
                        const a = stars[i];
                        if (!a.isNode) {
                            continue;
                        }
                        const colA = starColors[a.paletteIndex] ?? starColors[0];

                        for (let j = i + 1; j < stars.length; j += 1) {
                            const b = stars[j];
                            if (!b.isNode) {
                                continue;
                            }

                            const dx = a.x - b.x;
                            const dy = a.y - b.y;
                            const distSq = (dx * dx) + (dy * dy);
                            if (distSq > linkDistSq) {
                                continue;
                            }

                            const colB = starColors[b.paletteIndex] ?? starColors[0];
                            const lineR = (colA[0] + colB[0]) >> 1;
                            const lineG = (colA[1] + colB[1]) >> 1;
                            const lineB = (colA[2] + colB[2]) >> 1;
                            const strength = 1 - (Math.sqrt(distSq) / linkDist);
                            const shimmer = 0.72 + (0.28 * Math.sin((now * 0.0014) + a.phase + b.phase));
                            const lineAlpha = strength * strength * lineStrengthScale * shimmer * fadeAlpha * linkReveal;
                            ctx.strokeStyle = `rgba(${lineR}, ${lineG}, ${lineB}, ${lineAlpha.toFixed(3)})`;
                            ctx.beginPath();
                            ctx.moveTo(a.x, a.y);
                            ctx.lineTo(b.x, b.y);
                            ctx.stroke();
                        }

                        if (!exploding && cursorX !== null && cursorY !== null) {
                            const cdx = a.x - cursorX;
                            const cdy = a.y - cursorY;
                            const cDistSq = (cdx * cdx) + (cdy * cdy);
                            if (cDistSq < cursorLinkDistSq) {
                                const cStrength = 1 - (Math.sqrt(cDistSq) / 185);
                                const cAlpha = cStrength * (0.24 + (themeMix * 0.14)) * fadeAlpha * linkReveal;
                                ctx.strokeStyle = `rgba(${cursorLineR}, ${cursorLineG}, ${cursorLineB}, ${cAlpha.toFixed(3)})`;
                                ctx.beginPath();
                                ctx.moveTo(a.x, a.y);
                                ctx.lineTo(cursorX, cursorY);
                                ctx.stroke();
                            }
                        }
                    }
                }

                // Draw spectral stars & layered luminous halos (zero gradient allocations)
                for (let i = 0; i < stars.length; i += 1) {
                    const s = stars[i];
                    const twinkle = 0.62 + (0.38 * Math.sin((now * 0.0018 * s.twinkleSpeed) + s.phase));
                    const alpha = Math.min(1, twinkle * fadeAlpha);
                    const col = starColors[s.paletteIndex] ?? starColors[0];
                    const r = col[0];
                    const g = col[1];
                    const b = col[2];

                    if (s.isNode) {
                        const outerAlpha = alpha * (0.14 + (themeMix * 0.08));
                        ctx.fillStyle = `rgba(${r}, ${g}, ${b}, ${outerAlpha.toFixed(3)})`;
                        ctx.beginPath();
                        ctx.arc(s.x, s.y, s.radius * 3.8, 0, Math.PI * 2);
                        ctx.fill();

                        const innerR = themeMix > 0.5 ? Math.round((r + 255) * 0.5) : r;
                        const innerG = themeMix > 0.5 ? Math.round((g + 255) * 0.5) : g;
                        const innerB = themeMix > 0.5 ? Math.round((b + 255) * 0.5) : b;
                        const innerAlpha = alpha * (0.28 - (themeMix * 0.04));
                        ctx.fillStyle = `rgba(${innerR}, ${innerG}, ${innerB}, ${innerAlpha.toFixed(3)})`;
                        ctx.beginPath();
                        ctx.arc(s.x, s.y, s.radius * 1.9, 0, Math.PI * 2);
                        ctx.fill();
                    }

                    if (s.isBeacon) {
                        const flareLen = s.radius * 4.4;
                        const flareAlpha = alpha * (0.34 + (themeMix * 0.22));
                        ctx.strokeStyle = `rgba(${r}, ${g}, ${b}, ${flareAlpha.toFixed(3)})`;
                        ctx.lineWidth = 0.75;
                        ctx.beginPath();
                        ctx.moveTo(s.x - flareLen, s.y);
                        ctx.lineTo(s.x + flareLen, s.y);
                        ctx.moveTo(s.x, s.y - flareLen);
                        ctx.lineTo(s.x, s.y + flareLen);
                        ctx.stroke();
                    }

                    ctx.fillStyle = `rgba(${r}, ${g}, ${b}, ${alpha.toFixed(3)})`;
                    ctx.beginPath();
                    ctx.arc(s.x, s.y, s.radius, 0, Math.PI * 2);
                    ctx.fill();
                }

                // Render Big Bang / Supernova burst sparks with short luminous streak trails
                const burstDrag = Math.exp(-3.4 * dt);
                for (let i = burstParticles.length - 1; i >= 0; i -= 1) {
                    const p = burstParticles[i];
                    p.age += dt;
                    if (p.age >= p.life) {
                        burstParticles.splice(i, 1);
                        continue;
                    }
                    p.prevX = p.x;
                    p.prevY = p.y;
                    p.vx *= burstDrag;
                    p.vy *= burstDrag;
                    p.x += p.vx * dt;
                    p.y += p.vy * dt;

                    const lifeRatio = 1 - (p.age / p.life);
                    const pAlpha = Math.pow(lifeRatio, 1.35);
                    const col = starColors[p.paletteIndex] ?? starColors[0];
                    ctx.strokeStyle = `rgba(${col[0]}, ${col[1]}, ${col[2]}, ${(pAlpha * 0.78).toFixed(3)})`;
                    ctx.lineWidth = p.size * 1.15;
                    ctx.beginPath();
                    ctx.moveTo(p.prevX, p.prevY);
                    ctx.lineTo(p.x, p.y);
                    ctx.stroke();

                    ctx.fillStyle = `rgba(${col[0]}, ${col[1]}, ${col[2]}, ${pAlpha.toFixed(3)})`;
                    ctx.beginPath();
                    ctx.arc(p.x, p.y, p.size * 0.72, 0, Math.PI * 2);
                    ctx.fill();
                }

                // Occasional gentle shooting star across the upper sky once settled
                if (!exploding && ignitionAge > 1.6) {
                    if (!meteor && ignitionAge >= nextMeteorAt) {
                        const startX = width * (0.12 + (Math.random() * 0.68));
                        const startY = height * (0.08 + (Math.random() * 0.28));
                        const angle = 0.36 + (Math.random() * 0.26);
                        const speed = 560 + (Math.random() * 220);
                        meteor = {
                            x: startX,
                            y: startY,
                            vx: Math.cos(angle) * speed,
                            vy: Math.sin(angle) * speed,
                            age: 0,
                            life: 0.62,
                        };
                        nextMeteorAt = ignitionAge + 3.2 + (Math.random() * 2.8);
                    }

                    if (meteor) {
                        meteor.age += dt;
                        if (meteor.age >= meteor.life) {
                            meteor = null;
                        } else {
                            meteor.x += meteor.vx * dt;
                            meteor.y += meteor.vy * dt;
                            const mRatio = meteor.age / meteor.life;
                            const mAlpha = Math.sin(mRatio * Math.PI) * fadeAlpha;
                            const tailX = meteor.x - (meteor.vx * 0.08);
                            const tailY = meteor.y - (meteor.vy * 0.08);
                            const mr = mixChannel(79, 254, themeMix);
                            const mg = mixChannel(70, 240, themeMix);
                            const mb = mixChannel(229, 138, themeMix);

                            ctx.strokeStyle = `rgba(${mr}, ${mg}, ${mb}, ${(mAlpha * 0.55).toFixed(3)})`;
                            ctx.lineWidth = 1.4;
                            ctx.beginPath();
                            ctx.moveTo(tailX, tailY);
                            ctx.lineTo(meteor.x, meteor.y);
                            ctx.stroke();

                            ctx.fillStyle = `rgba(${mr}, ${mg}, ${mb}, ${(mAlpha * 0.92).toFixed(3)})`;
                            ctx.beginPath();
                            ctx.arc(meteor.x, meteor.y, 1.8, 0, Math.PI * 2);
                            ctx.fill();
                        }
                    }
                }

                return true;
            };

            return {
                seed,
                resize,
                pulse,
                explode,
                clear,
                step,
                setCursor: (x, y) => { cursorX = x; cursorY = y; },
                isActive: () => stars.length > 0 || burstParticles.length > 0,
            };
        };

        const constellation = createConstellationField();

        const singularityTargets = singularityTargetEls.map((el, index) => ({
            el,
            homeX: 0,
            homeY: 0,
            x: 0,
            y: 0,
            vx: 0,
            vy: 0,
            scale: 1,
            vscale: 0,
            rot: 0,
            vrot: 0,
            opacity: 1,
            pullFactor: 0.84 + ((index % 3) * 0.05),
            twistDeg: (index % 2 === 0 ? 1 : -1) * (11 + ((index % 4) * 4)),
        }));

        const sparks = burstSparkEls.map((el) => ({
            el,
            active: false,
            x: 0,
            y: 0,
            vx: 0,
            vy: 0,
            rot: 0,
            vrot: 0,
            age: 0,
            life: 0.75,
        }));

        let gravityState = 'idle'; // 'idle' | 'gathering' | 'suspended' | 'burst' | 'returning'
        let pendingPointerId = null;
        let activePointerId = null;
        let holdStartTimer = null;
        let quoteSwapTimer = null;
        let afterglowTimer = null;
        let ignitionTimer = null;
        let shockwaveTimer = null;
        let targetReturnTimer = null;
        let downX = 0;
        let downY = 0;
        let pointerX = 0;
        let pointerY = 0;
        let engageAt = 0;
        let suspendedAt = 0;
        let burstAt = 0;
        let burstDurationMs = 460;
        let lastFrameAt = 0;
        let gravityRafId = null;
        let ringOpacity = 0;
        let ringScale = 0.4;
        let deepProgress = 0;
        let currentQuoteIndex = -1;

        const canRunHeroGravity = () => !reducedMotion.matches && !forcedColors.matches && !document.hidden;

        const clearHoldTimer = () => {
            if (holdStartTimer !== null) {
                window.clearTimeout?.(holdStartTimer);
                holdStartTimer = null;
            }
        };

        const clearQuoteSwapTimer = () => {
            if (quoteSwapTimer !== null) {
                window.clearTimeout?.(quoteSwapTimer);
                quoteSwapTimer = null;
            }
        };

        const clearAfterglowTimer = () => {
            if (afterglowTimer !== null) {
                window.clearTimeout?.(afterglowTimer);
                afterglowTimer = null;
            }
        };

        const clearIgnitionTimer = () => {
            if (ignitionTimer !== null) {
                window.clearTimeout?.(ignitionTimer);
                ignitionTimer = null;
            }
        };

        const clearTargetReturnTimer = () => {
            if (targetReturnTimer !== null) {
                window.clearTimeout?.(targetReturnTimer);
                targetReturnTimer = null;
            }
        };

        const triggerCosmicAfterglow = () => {
            clearAfterglowTimer();
            heroSection.classList?.add?.('is-singularity-afterglow');
            ambientStageEl?.classList?.add?.('is-singularity-afterglow');
            afterglowTimer = window.setTimeout?.(() => {
                afterglowTimer = null;
                heroSection.classList?.remove?.('is-singularity-afterglow');
                ambientStageEl?.classList?.remove?.('is-singularity-afterglow');
            }, 2900) ?? null;
        };

        const fireShockwave = (originX, originY, mode = 'release') => {
            if (!singularityShockwave && !singularityFlash) {
                return;
            }
            if (shockwaveTimer !== null) {
                window.clearTimeout?.(shockwaveTimer);
                shockwaveTimer = null;
            }
            const isIgnition = mode === 'ignition';
            const swX = `${originX.toFixed(1)}px`;
            const swY = `${originY.toFixed(1)}px`;

            [singularityShockwave, singularityFlash].forEach((el) => {
                if (!el) {
                    return;
                }
                el.style?.setProperty?.('--sw-x', swX);
                el.style?.setProperty?.('--sw-y', swY);
                el.classList?.toggle?.('is-ignition', isIgnition);
                el.classList?.remove?.('is-firing');
                void el.offsetWidth;
                el.classList?.add?.('is-firing');
            });

            shockwaveTimer = window.setTimeout?.(() => {
                shockwaveTimer = null;
                [singularityShockwave, singularityFlash].forEach((el) => {
                    el?.classList?.remove?.('is-firing');
                    el?.classList?.remove?.('is-ignition');
                });
            }, 820) ?? null;
        };

        const syncSoundButton = () => {
            if (!singularitySoundBtn) {
                return;
            }

            const soundOn = !singularityAudio.isMuted();
            singularitySoundBtn.setAttribute('aria-pressed', soundOn ? 'true' : 'false');
            if (singularitySoundLabel) {
                singularitySoundLabel.textContent = soundOn ? 'Sound on' : 'Muted';
            }
        };

        const renderSingularityQuote = (index, animate = false) => {
            const total = singularityQuotes.length;
            const safeIndex = ((index % total) + total) % total;
            currentQuoteIndex = safeIndex;
            const entry = singularityQuotes[safeIndex];

            const applyText = () => {
                if (singularityQuoteEl) {
                    singularityQuoteEl.textContent = `“${entry.text}”`;
                }
                if (singularityAuthorEl) {
                    singularityAuthorEl.textContent = `— ${entry.author}`;
                }
                if (singularityCounterEl) {
                    singularityCounterEl.textContent = `${safeIndex + 1} / ${total}`;
                }
            };

            clearQuoteSwapTimer();

            if (animate && singularityQuoteEl) {
                singularityQuoteEl.classList?.add?.('is-swapping');
                quoteSwapTimer = window.setTimeout?.(() => {
                    quoteSwapTimer = null;
                    applyText();
                    singularityQuoteEl.classList?.remove?.('is-swapping');
                }, 150) ?? null;
                if (quoteSwapTimer === null) {
                    applyText();
                    singularityQuoteEl.classList?.remove?.('is-swapping');
                }
                return;
            }

            applyText();
        };

        const syncBodyToDom = (body) => {
            body.el.style?.setProperty?.('--gx', `${body.x.toFixed(1)}px`);
            body.el.style?.setProperty?.('--gy', `${body.y.toFixed(1)}px`);
            if (body.isFg) {
                body.el.style?.setProperty?.('--gscale', body.scale.toFixed(3));
                body.el.style?.setProperty?.('--grot', `${body.rot.toFixed(1)}deg`);
            }
        };

        const syncAuroraToDom = (aurora) => {
            aurora.el.style?.setProperty?.('--gx', `${aurora.x.toFixed(1)}px`);
            aurora.el.style?.setProperty?.('--gy', `${aurora.y.toFixed(1)}px`);
            aurora.el.style?.setProperty?.('--gscale', aurora.scale.toFixed(3));
        };

        const syncSingularityTargetToDom = (target, active) => {
            if (!active) {
                target.el.classList?.remove?.('is-singularity-active');
                target.el.style?.removeProperty?.('--sgx');
                target.el.style?.removeProperty?.('--sgy');
                target.el.style?.removeProperty?.('--sgscale');
                target.el.style?.removeProperty?.('--sgrot');
                target.el.style?.removeProperty?.('--sgopacity');
                return;
            }

            target.el.classList?.add?.('is-singularity-active');
            target.el.style?.setProperty?.('--sgx', `${target.x.toFixed(1)}px`);
            target.el.style?.setProperty?.('--sgy', `${target.y.toFixed(1)}px`);
            target.el.style?.setProperty?.('--sgscale', target.scale.toFixed(3));
            target.el.style?.setProperty?.('--sgrot', `${target.rot.toFixed(1)}deg`);
            target.el.style?.setProperty?.('--sgopacity', target.opacity.toFixed(3));
        };

        const syncSingularityChrome = () => {
            if (gravityRing) {
                if (deepProgress > 0.005) {
                    const offset = singularityArcCircumference * (1 - deepProgress);
                    gravityRing.style?.setProperty?.('--sg-arc-opacity', Math.min(1, deepProgress * 2.4).toFixed(3));
                    gravityRing.style?.setProperty?.('--sg-arc-offset', offset.toFixed(2));
                    gravityRing.style?.setProperty?.('--sg-core-opacity', Math.min(1, deepProgress * 1.15).toFixed(3));
                    gravityRing.style?.setProperty?.('--sg-core-scale', (0.28 + (deepProgress * 0.92)).toFixed(3));
                } else {
                    gravityRing.style?.setProperty?.('--sg-arc-opacity', '0');
                    gravityRing.style?.setProperty?.('--sg-arc-offset', singularityArcCircumference.toFixed(2));
                    gravityRing.style?.setProperty?.('--sg-core-opacity', '0');
                    gravityRing.style?.setProperty?.('--sg-core-scale', '0.25');
                }
            }

            if (singularityArc && deepProgress > 0.005) {
                const offset = singularityArcCircumference * (1 - deepProgress);
                singularityArc.style.strokeDashoffset = offset.toFixed(2);
            } else if (singularityArc) {
                singularityArc.style.strokeDashoffset = singularityArcCircumference.toFixed(2);
            }

            if (singularityCore) {
                singularityCore.style.opacity = deepProgress > 0.005 ? Math.min(1, deepProgress * 1.15).toFixed(3) : '0';
            }

            if (singularityVoid) {
                singularityVoid.style?.setProperty?.('--sg-origin-x', `${pointerX.toFixed(1)}px`);
                singularityVoid.style?.setProperty?.('--sg-origin-y', `${pointerY.toFixed(1)}px`);
                const voidOpacity = gravityState === 'suspended' ? 1 : 0;
                singularityVoid.style.opacity = voidOpacity > 0.01 ? voidOpacity.toFixed(3) : '0';
                singularityVoid.classList?.toggle?.('is-active', gravityState === 'suspended');
            }
        };

        const syncRingToDom = () => {
            if (!gravityRing) {
                return;
            }

            if (ringOpacity <= 0.01) {
                gravityRing.style.opacity = '0';
                return;
            }

            gravityRing.style.opacity = ringOpacity.toFixed(3);
            gravityRing.style.transform = `translate3d(${pointerX.toFixed(1)}px, ${pointerY.toFixed(1)}px, 0) scale(${ringScale.toFixed(3)})`;
        };

        const hideSingularityStage = () => {
            clearIgnitionTimer();
            document.body?.classList?.remove?.('is-singularity-suspended');
            if (singularityStage) {
                singularityStage.classList?.remove?.('is-visible');
                singularityStage.hidden = true;
            }
            if (singularityVoid) {
                singularityVoid.classList?.remove?.('is-active');
                singularityVoid.classList?.remove?.('is-igniting');
            }
        };

        const resetAllToIdle = () => {
            clearHoldTimer();
            clearQuoteSwapTimer();
            clearIgnitionTimer();
            clearTargetReturnTimer();
            singularityAudio.stopSwell(0.08);
            constellation.clear();
            pendingPointerId = null;
            activePointerId = null;
            gravityState = 'idle';
            deepProgress = 0;
            if (gravityRafId !== null) {
                window.cancelAnimationFrame?.(gravityRafId);
                gravityRafId = null;
            }
            heroSection.classList?.remove?.('is-gravity-holding');
            fgTrinketsContainer?.classList?.remove?.('is-gravity-active');
            hideSingularityStage();
            ringOpacity = 0;
            syncRingToDom();
            syncSingularityChrome();

            bodies.forEach((body) => {
                body.x = 0;
                body.y = 0;
                body.vx = 0;
                body.vy = 0;
                body.rot = 0;
                body.vrot = 0;
                body.scale = 1;
                body.el.style?.removeProperty?.('--gx');
                body.el.style?.removeProperty?.('--gy');
                if (body.isFg) {
                    body.el.style?.removeProperty?.('--gscale');
                    body.el.style?.removeProperty?.('--grot');
                }
            });

            auroraBodies.forEach((aurora) => {
                aurora.x = 0;
                aurora.y = 0;
                aurora.vx = 0;
                aurora.vy = 0;
                aurora.scale = 1;
                aurora.vscale = 0;
                aurora.el.style?.removeProperty?.('--gx');
                aurora.el.style?.removeProperty?.('--gy');
                aurora.el.style?.removeProperty?.('--gscale');
            });

            singularityTargets.forEach((target) => {
                target.x = 0;
                target.y = 0;
                target.vx = 0;
                target.vy = 0;
                target.scale = 1;
                target.vscale = 0;
                target.rot = 0;
                target.vrot = 0;
                target.opacity = 1;
                target.el.classList?.remove?.('is-singularity-pre-return');
                target.el.classList?.remove?.('is-singularity-returning');
                target.el.style?.removeProperty?.('--sg-delay');
                syncSingularityTargetToDom(target, false);
            });

            sparks.forEach((spark) => {
                spark.active = false;
                spark.el.style.opacity = '0';
            });
        };

        const snapshotRestingHomes = () => {
            bodies.forEach((body) => {
                const rect = body.el.getBoundingClientRect?.();
                if (rect && (rect.width > 0 || rect.height > 0)) {
                    body.homeX = rect.left + (rect.width / 2) - body.x;
                    body.homeY = rect.top + (rect.height / 2) - body.y;
                } else {
                    body.homeX = (window.innerWidth || 1280) * 0.5;
                    body.homeY = (window.innerHeight || 800) * 0.5;
                }
            });

            auroraBodies.forEach((aurora) => {
                const rect = aurora.el.getBoundingClientRect?.();
                if (rect && (rect.width > 0 || rect.height > 0)) {
                    aurora.homeX = rect.left + (rect.width / 2) - aurora.x;
                    aurora.homeY = rect.top + (rect.height / 2) - aurora.y;
                } else {
                    aurora.homeX = (window.innerWidth || 1280) * 0.5;
                    aurora.homeY = (window.innerHeight || 800) * 0.5;
                }
            });

            singularityTargets.forEach((target) => {
                const rect = target.el.getBoundingClientRect?.();
                if (rect && (rect.width > 0 || rect.height > 0)) {
                    target.homeX = rect.left + (rect.width / 2) - target.x;
                    target.homeY = rect.top + (rect.height / 2) - target.y;
                } else {
                    target.homeX = (window.innerWidth || 1280) * 0.5;
                    target.homeY = (window.innerHeight || 800) * 0.45;
                }
            });
        };

        const triggerFireworksSparks = (originX, originY, charge) => {
            const count = sparks.length;
            if (!count) {
                return;
            }

            const speedBoost = 240 + (charge * 420);

            sparks.forEach((spark, index) => {
                const angle = ((Math.PI * 2 * index) / count) + (((index % 3) - 1) * 0.14);
                const variance = 0.72 + ((index % 5) * 0.14);
                const speed = speedBoost * variance;

                spark.active = true;
                spark.x = originX;
                spark.y = originY;
                spark.vx = Math.cos(angle) * speed;
                spark.vy = (Math.sin(angle) * speed) - (80 + charge * 90);
                spark.rot = 0;
                spark.vrot = (index % 2 === 0 ? 1 : -1) * (180 + (index * 24));
                spark.age = 0;
                spark.life = 0.58 + ((index % 4) * 0.11);
            });
        };

        const enterSuspendedSingularity = () => {
            gravityState = 'suspended';
            suspendedAt = nowMs();
            activePointerId = null;
            pendingPointerId = null;
            deepProgress = 1;
            heroSection.classList?.remove?.('is-gravity-holding');
            document.body?.classList?.add?.('is-singularity-suspended');
            secretHunt.discover('singularity');

            singularityTargets.forEach((target) => {
                target.x = (pointerX - target.homeX) * target.pullFactor;
                target.y = (pointerY - target.homeY) * target.pullFactor;
                target.scale = 0.14;
                target.rot = target.twistDeg;
                target.opacity = 0;
                syncSingularityTargetToDom(target, true);
            });

            constellation.seed(pointerX, pointerY);
            syncSingularityChrome();
            if (singularityVoid) {
                clearIgnitionTimer();
                singularityVoid.classList?.remove?.('is-igniting');
                void singularityVoid.offsetWidth;
                singularityVoid.classList?.add?.('is-igniting');
                ignitionTimer = window.setTimeout?.(() => {
                    ignitionTimer = null;
                    singularityVoid.classList?.remove?.('is-igniting');
                }, 640) ?? null;
            }
            fireShockwave(pointerX, pointerY, 'ignition');
            singularityAudio.playLockChord();
            syncSoundButton();
            renderSingularityQuote(currentQuoteIndex + 1, false);

            if (singularityStage) {
                singularityStage.hidden = false;
                singularityStage.classList?.add?.('is-visible');
                window.requestAnimationFrame?.(() => {
                    singularityReleaseBtn?.focus?.({ preventScroll: true });
                });
            }
        };

        const fireSupernovaRelease = (charge, originX, originY, withReleaseAudio, fromSuspended = false) => {
            gravityState = 'burst';
            burstAt = nowMs();
            burstDurationMs = Math.round(fromSuspended ? 680 : (380 + (charge * 220)));
            deepProgress = 0;
            heroSection.classList?.remove?.('is-gravity-holding');
            hideSingularityStage();
            syncSingularityChrome();

            if (fromSuspended) {
                fireShockwave(originX, originY, 'release');
                constellation.explode(originX, originY);
                triggerCosmicAfterglow();
            }

            if (withReleaseAudio) {
                singularityAudio.playReleaseChime();
            } else {
                singularityAudio.stopSwell(0.12);
            }

            const burstPower = 380 + (charge * 560);

            bodies.forEach((body, index) => {
                const screenX = body.homeX + body.x;
                const screenY = body.homeY + body.y;
                const dx = screenX - originX;
                const dy = screenY - originY;
                const dist = Math.hypot(dx, dy);
                const fallbackAngle = index * goldenAngle;
                const nx = dist > 2 ? (dx / dist) : Math.cos(fallbackAngle);
                const ny = dist > 2 ? (dy / dist) : Math.sin(fallbackAngle);
                const variance = 0.78 + ((index % 5) * 0.12);

                body.vx = nx * burstPower * variance;
                body.vy = (ny * burstPower * variance) - (65 + charge * 85);
                body.vrot = (index % 2 === 0 ? 1 : -1) * (170 + charge * 220);
                body.scale = 1.16 + (charge * 0.18);
            });

            const auroraBurstPower = 180 + (charge * 280);

            auroraBodies.forEach((aurora, index) => {
                const dx = (aurora.homeX + aurora.x) - originX;
                const dy = (aurora.homeY + aurora.y) - originY;
                const dist = Math.hypot(dx, dy);
                const fallbackAngle = index * 2.0943951023931953;
                const nx = dist > 2 ? (dx / dist) : Math.cos(fallbackAngle);
                const ny = dist > 2 ? (dy / dist) : Math.sin(fallbackAngle);

                aurora.vx = nx * auroraBurstPower;
                aurora.vy = ny * auroraBurstPower;
                aurora.vscale = 0.9 + (charge * 0.85);
            });

            if (fromSuspended) {
                clearTargetReturnTimer();
                singularityTargets.forEach((target, index) => {
                    target.x = 0;
                    target.y = 0;
                    target.vx = 0;
                    target.vy = 0;
                    target.scale = 1;
                    target.vscale = 0;
                    target.rot = 0;
                    target.vrot = 0;
                    target.opacity = 1;
                    syncSingularityTargetToDom(target, false);
                    target.el.classList?.remove?.('is-singularity-returning');
                    target.el.style?.setProperty?.('--sg-delay', `${index * 22}ms`);
                    target.el.classList?.add?.('is-singularity-pre-return');
                });
                void heroSection.offsetWidth;
                window.requestAnimationFrame?.(() => {
                    singularityTargets.forEach((target) => {
                        target.el.classList?.remove?.('is-singularity-pre-return');
                        target.el.classList?.add?.('is-singularity-returning');
                    });
                });
                targetReturnTimer = window.setTimeout?.(() => {
                    targetReturnTimer = null;
                    singularityTargets.forEach((target) => {
                        target.el.classList?.remove?.('is-singularity-pre-return');
                        target.el.classList?.remove?.('is-singularity-returning');
                        target.el.style?.removeProperty?.('--sg-delay');
                    });
                }, 960) ?? null;
            } else {
                singularityTargets.forEach((target) => {
                    if (
                        Math.abs(target.x) > 0.5
                        || Math.abs(target.y) > 0.5
                        || target.scale < 0.995
                        || target.opacity < 0.995
                    ) {
                        target.vx = -target.x * 1.4;
                        target.vy = -target.y * 1.4;
                        target.vscale = (1 - target.scale) * 2.4;
                        target.vrot = -target.rot * 2.2;
                        syncSingularityTargetToDom(target, true);
                    }
                });
            }

            triggerFireworksSparks(originX, originY, charge);
            startGravityLoop();
        };

        const stepGravityLoop = (timestamp) => {
            const now = typeof timestamp === 'number' ? timestamp : nowMs();
            const dt = Math.min(0.05, Math.max(0.004, (now - lastFrameAt) / 1000));
            lastFrameAt = now;

            if (gravityState === 'gathering') {
                const elapsedMs = Math.max(0, now - engageAt);
                const charge = Math.min(1, elapsedMs / 1400);
                const nextDeep = elapsedMs >= deepPullStartMs
                    ? Math.min(1, (elapsedMs - deepPullStartMs) / (singularityLockMs - deepPullStartMs))
                    : 0;
                deepProgress = nextDeep;

                const tighten = 1 - (charge * 0.58) - (deepProgress * 0.24);
                const pullStiffness = 28 + (charge * 46) + (deepProgress * 34);
                const damping = Math.exp(-7.5 * dt);
                const auroraStiffness = 14 + (charge * 22) + (deepProgress * 14);
                const auroraDamping = Math.exp(-5.4 * dt);

                ringOpacity = 0.24 + (charge * 0.52) + (deepProgress * 0.22);
                ringScale = 0.55 + (charge * 0.72) - (deepProgress * 0.22) + (Math.sin(now / 150) * 0.06);
                syncRingToDom();
                syncSingularityChrome();

                if (deepProgress > 0) {
                    singularityAudio.startOrUpdateSwell(deepProgress);
                    const pull = Math.pow(deepProgress, 1.5);

                    singularityTargets.forEach((target) => {
                        target.x = (pointerX - target.homeX) * pull * target.pullFactor;
                        target.y = (pointerY - target.homeY) * pull * target.pullFactor;
                        target.scale = 1 - (pull * 0.86);
                        target.rot = pull * target.twistDeg;
                        target.opacity = Math.max(0, 1 - Math.pow(pull, 2.1));
                        syncSingularityTargetToDom(target, true);
                    });
                }

                bodies.forEach((body) => {
                    body.orbitAngle += body.orbitSpeed * (1 + (charge * 2.1) + (deepProgress * 2.4)) * dt;
                    const radius = Math.max(10, body.orbitBaseRadius * tighten);
                    const desiredScreenX = pointerX + (Math.cos(body.orbitAngle) * radius);
                    const desiredScreenY = pointerY + (Math.sin(body.orbitAngle) * radius);
                    const targetX = desiredScreenX - body.homeX;
                    const targetY = desiredScreenY - body.homeY;

                    body.vx = (body.vx + ((targetX - body.x) * pullStiffness * dt)) * damping;
                    body.vy = (body.vy + ((targetY - body.y) * pullStiffness * dt)) * damping;
                    body.x += body.vx * dt;
                    body.y += body.vy * dt;
                    body.rot += body.orbitSpeed * (38 + (deepProgress * 84)) * dt;
                    body.scale = 1 + (charge * 0.24) - (deepProgress * 0.26);
                    syncBodyToDom(body);
                });

                auroraBodies.forEach((aurora) => {
                    aurora.orbitAngle += 0.65 * (1 + (charge * 1.4) + (deepProgress * 1.2)) * dt;
                    const radius = aurora.orbitRadius * (1 - (charge * 0.5) - (deepProgress * 0.28));
                    const targetX = (pointerX + (Math.cos(aurora.orbitAngle) * radius)) - aurora.homeX;
                    const targetY = (pointerY + (Math.sin(aurora.orbitAngle) * radius)) - aurora.homeY;
                    const targetScale = 1 - (charge * 0.34) - (deepProgress * 0.22);

                    aurora.vx = (aurora.vx + ((targetX - aurora.x) * auroraStiffness * dt)) * auroraDamping;
                    aurora.vy = (aurora.vy + ((targetY - aurora.y) * auroraStiffness * dt)) * auroraDamping;
                    aurora.x += aurora.vx * dt;
                    aurora.y += aurora.vy * dt;
                    aurora.scale += (targetScale - aurora.scale) * Math.min(1, dt * 6);
                    syncAuroraToDom(aurora);
                });

                if (elapsedMs >= singularityLockMs) {
                    enterSuspendedSingularity();
                }
            } else if (gravityState === 'suspended') {
                const centerX = (window.innerWidth || 1280) * 0.5;
                const centerY = (window.innerHeight || 800) * 0.5;
                const calmStiffness = 10;
                const calmDamping = Math.exp(-5.5 * dt);

                ringOpacity = Math.max(0, ringOpacity - (dt * 2.5));
                syncRingToDom();
                constellation.step(dt, now);

                bodies.forEach((body, index) => {
                    body.orbitAngle += body.orbitSpeed * 0.38 * dt;
                    const radius = 190 + ((index * 23) % 140);
                    const targetX = (centerX + (Math.cos(body.orbitAngle) * radius)) - body.homeX;
                    const targetY = (centerY + (Math.sin(body.orbitAngle) * radius * 0.68)) - body.homeY;

                    body.vx = (body.vx + ((targetX - body.x) * calmStiffness * dt)) * calmDamping;
                    body.vy = (body.vy + ((targetY - body.y) * calmStiffness * dt)) * calmDamping;
                    body.x += body.vx * dt;
                    body.y += body.vy * dt;
                    body.rot += body.orbitSpeed * 12 * dt;
                    body.scale += (0.88 - body.scale) * Math.min(1, dt * 4);
                    syncBodyToDom(body);
                });

                auroraBodies.forEach((aurora) => {
                    aurora.orbitAngle += 0.22 * dt;
                    const targetX = (centerX + (Math.cos(aurora.orbitAngle) * 110)) - aurora.homeX;
                    const targetY = (centerY + (Math.sin(aurora.orbitAngle) * 80)) - aurora.homeY;

                    aurora.vx = (aurora.vx + ((targetX - aurora.x) * 6 * dt)) * calmDamping;
                    aurora.vy = (aurora.vy + ((targetY - aurora.y) * 6 * dt)) * calmDamping;
                    aurora.x += aurora.vx * dt;
                    aurora.y += aurora.vy * dt;
                    aurora.scale += (0.82 - aurora.scale) * Math.min(1, dt * 3);
                    syncAuroraToDom(aurora);
                });
            } else if (gravityState === 'burst' || gravityState === 'returning') {
                const elapsedMs = Math.max(0, now - burstAt);
                const returnRamp = Math.min(1, Math.max(0, (elapsedMs - 220) / 920));
                const smoothReturn = returnRamp * returnRamp * (3 - (2 * returnRamp));
                const burstWeight = 1 - smoothReturn;

                const trinketSpringK = 12.5 * smoothReturn;
                const trinketDamping = Math.exp(-(2.5 + (2.4 * smoothReturn)) * dt);
                const auroraSpringK = 8.2 * smoothReturn;
                const auroraDamping = Math.exp(-(2.1 + (2.0 * smoothReturn)) * dt);
                const targetSpringK = 26;
                const targetDamping = Math.exp(-7.2 * dt);
                const gravityAccel = 190 * burstWeight;
                let allSettled = smoothReturn >= 0.99;

                ringOpacity = Math.max(0, ringOpacity - (dt * 2.2));
                ringScale += dt * 2.6;
                syncRingToDom();

                bodies.forEach((body) => {
                    body.vx = (body.vx + (-body.x * trinketSpringK * dt)) * trinketDamping;
                    body.vy = (body.vy + ((gravityAccel - (body.y * trinketSpringK)) * dt)) * trinketDamping;
                    body.x += body.vx * dt;
                    body.y += body.vy * dt;
                    body.vrot *= Math.exp(-3.4 * dt);
                    body.rot = (body.rot + (body.vrot * dt)) * Math.exp(-(3.2 * smoothReturn) * dt);
                    body.scale += (1 - body.scale) * Math.min(1, dt * (2.5 + (4.5 * smoothReturn)));

                    if (
                        Math.abs(body.x) > 0.65
                        || Math.abs(body.y) > 0.65
                        || Math.abs(body.vx) > 5
                        || Math.abs(body.vy) > 5
                    ) {
                        allSettled = false;
                    }

                    syncBodyToDom(body);
                });

                auroraBodies.forEach((aurora) => {
                    aurora.vx = (aurora.vx + (-aurora.x * auroraSpringK * dt)) * auroraDamping;
                    aurora.vy = (aurora.vy + (-aurora.y * auroraSpringK * dt)) * auroraDamping;
                    aurora.vscale = (aurora.vscale + ((1 - aurora.scale) * auroraSpringK * dt)) * auroraDamping;
                    aurora.x += aurora.vx * dt;
                    aurora.y += aurora.vy * dt;
                    aurora.scale += aurora.vscale * dt;

                    if (
                        Math.abs(aurora.x) > 0.9
                        || Math.abs(aurora.y) > 0.9
                        || Math.abs(aurora.scale - 1) > 0.012
                        || Math.abs(aurora.vx) > 6
                        || Math.abs(aurora.vy) > 6
                    ) {
                        allSettled = false;
                    }

                    syncAuroraToDom(aurora);
                });

                singularityTargets.forEach((target) => {
                    const isDisplaced = Math.abs(target.x) > 0.5
                        || Math.abs(target.y) > 0.5
                        || Math.abs(target.scale - 1) > 0.008
                        || Math.abs(target.rot) > 0.4
                        || target.opacity < 0.992
                        || Math.abs(target.vx) > 5
                        || Math.abs(target.vy) > 5;

                    if (!isDisplaced) {
                        if (target.el.classList?.contains?.('is-singularity-active')) {
                            target.x = 0;
                            target.y = 0;
                            target.vx = 0;
                            target.vy = 0;
                            target.scale = 1;
                            target.vscale = 0;
                            target.rot = 0;
                            target.vrot = 0;
                            target.opacity = 1;
                            syncSingularityTargetToDom(target, false);
                        }
                        return;
                    }

                    allSettled = false;
                    target.vx = (target.vx + (-target.x * targetSpringK * dt)) * targetDamping;
                    target.vy = (target.vy + (-target.y * targetSpringK * dt)) * targetDamping;
                    target.vscale = (target.vscale + ((1 - target.scale) * targetSpringK * dt)) * targetDamping;
                    target.vrot = (target.vrot + (-target.rot * targetSpringK * dt)) * targetDamping;
                    target.x += target.vx * dt;
                    target.y += target.vy * dt;
                    target.scale = Math.max(0.1, target.scale + (target.vscale * dt));
                    target.rot += target.vrot * dt;
                    target.opacity = Math.min(1, target.opacity + ((1 - target.opacity) * Math.min(1, dt * 5.2)));
                    syncSingularityTargetToDom(target, true);
                });

                constellation.step(dt, now);

                if (elapsedMs >= burstDurationMs) {
                    gravityState = 'returning';
                }

                let anySparkAlive = false;
                sparks.forEach((spark) => {
                    if (spark.active) {
                        anySparkAlive = true;
                    }
                });

                if (allSettled && !anySparkAlive && !constellation.isActive() && ringOpacity <= 0.01) {
                    resetAllToIdle();
                    return;
                }
            }

            // Update fireworks mini-sparks independently during burst + return
            const sparkDrag = Math.exp(-2.8 * dt);
            sparks.forEach((spark) => {
                if (!spark.active) {
                    return;
                }

                spark.age += dt;
                if (spark.age >= spark.life) {
                    spark.active = false;
                    spark.el.style.opacity = '0';
                    return;
                }

                const progress = spark.age / spark.life;
                spark.vy += 520 * dt;
                spark.vx *= sparkDrag;
                spark.vy *= sparkDrag;
                spark.x += spark.vx * dt;
                spark.y += spark.vy * dt;
                spark.rot += spark.vrot * dt;

                const fade = progress < 0.12 ? (progress / 0.12) : (1 - ((progress - 0.12) / 0.88));
                const scale = 1.15 - (progress * 0.55);
                spark.el.style.opacity = (Math.max(0, fade) * 0.92).toFixed(3);
                spark.el.style.transform = `translate3d(${spark.x.toFixed(1)}px, ${spark.y.toFixed(1)}px, 0) scale(${scale.toFixed(3)}) rotate(${spark.rot.toFixed(1)}deg)`;
            });

            if (gravityState !== 'idle') {
                gravityRafId = window.requestAnimationFrame(stepGravityLoop);
            }
        };

        const startGravityLoop = () => {
            lastFrameAt = nowMs();
            if (gravityRafId === null) {
                gravityRafId = window.requestAnimationFrame(stepGravityLoop);
            }
        };

        const engageGathering = () => {
            if (!canRunHeroGravity() || pendingPointerId === null || gravityState === 'suspended') {
                return;
            }

            activePointerId = pendingPointerId;
            pendingPointerId = null;
            gravityState = 'gathering';
            engageAt = nowMs();
            deepProgress = 0;
            heroSection.classList?.add?.('is-gravity-holding');
            fgTrinketsContainer?.classList?.add?.('is-gravity-active');
            snapshotRestingHomes();
            startGravityLoop();
        };

        const releaseGathering = () => {
            clearHoldTimer();
            pendingPointerId = null;

            if (gravityState !== 'gathering') {
                return;
            }

            const charge = Math.min(1, Math.max(0.18, (nowMs() - engageAt) / 1400));
            const hadDeepPull = deepProgress > 0.04;
            activePointerId = null;
            fireSupernovaRelease(charge, pointerX, pointerY, hadDeepPull);
        };

        const releaseSingularitySupernova = (originX, originY) => {
            if (gravityState !== 'suspended') {
                return;
            }

            const ox = typeof originX === 'number' && Number.isFinite(originX)
                ? originX
                : ((window.innerWidth || 1280) * 0.5);
            const oy = typeof originY === 'number' && Number.isFinite(originY)
                ? originY
                : ((window.innerHeight || 800) * 0.48);
            fireSupernovaRelease(1, ox, oy, true, true);
        };

        singularityReleaseBtn?.addEventListener?.('click', (event) => {
            event?.stopPropagation?.();
            releaseSingularitySupernova(event?.clientX, event?.clientY);
        });
        singularityNextBtn?.addEventListener?.('click', (event) => {
            event?.stopPropagation?.();
            if (gravityState !== 'suspended') {
                return;
            }
            singularityAudio.playQuoteTick();
            constellation.pulse(event?.clientX, event?.clientY);
            renderSingularityQuote(currentQuoteIndex + 1, true);
        });
        singularitySoundBtn?.addEventListener?.('click', (event) => {
            event?.stopPropagation?.();
            singularityAudio.setMuted(!singularityAudio.isMuted());
            syncSoundButton();
        });
        singularityStage?.addEventListener?.('click', (event) => {
            if (gravityState !== 'suspended') {
                return;
            }
            if ((nowMs() - suspendedAt) < 320) {
                return;
            }
            if (singularityControls && event?.target && singularityControls.contains?.(event.target)) {
                return;
            }
            releaseSingularitySupernova(event?.clientX, event?.clientY);
        });
        singularityVoid?.addEventListener?.('click', (event) => {
            if (gravityState === 'suspended' && (nowMs() - suspendedAt) >= 320) {
                releaseSingularitySupernova(event?.clientX, event?.clientY);
            }
        });
        window.addEventListener('pointermove', (event) => {
            if (gravityState === 'suspended') {
                constellation.setCursor(event.clientX ?? null, event.clientY ?? null);
            }
        }, { passive: true });
        window.addEventListener('resize', () => {
            if (gravityState === 'suspended') {
                constellation.resize();
            }
        }, { passive: true });
        document.addEventListener?.('keydown', (event) => {
            if (gravityState !== 'suspended') {
                return;
            }
            if (event.key === 'Escape' || (event.key === ' ' && !singularityControls?.contains?.(event.target))) {
                event.preventDefault?.();
                releaseSingularitySupernova();
            }
        });

        heroSection.addEventListener?.('pointerdown', (event) => {
            if (!canRunHeroGravity() || gravityState === 'suspended') {
                return;
            }

            if (event.button !== undefined && event.button !== 0) {
                return;
            }

            if (event.target?.closest?.(interactiveSelector)) {
                return;
            }

            clearHoldTimer();
            pendingPointerId = event.pointerId ?? 'mouse';
            downX = event.clientX ?? 0;
            downY = event.clientY ?? 0;
            pointerX = downX;
            pointerY = downY;

            holdStartTimer = window.setTimeout?.(() => {
                holdStartTimer = null;
                engageGathering();
            }, holdThresholdMs) ?? null;
        });

        window.addEventListener('pointermove', (event) => {
            const eventId = event.pointerId ?? 'mouse';

            if (pendingPointerId !== null && eventId === pendingPointerId) {
                const moveDist = Math.hypot((event.clientX ?? 0) - downX, (event.clientY ?? 0) - downY);
                if (moveDist > moveCancelPx) {
                    clearHoldTimer();
                    pendingPointerId = null;
                    return;
                }
                pointerX = event.clientX ?? pointerX;
                pointerY = event.clientY ?? pointerY;
                return;
            }

            if (gravityState === 'gathering' && activePointerId !== null && eventId === activePointerId) {
                pointerX = event.clientX ?? pointerX;
                pointerY = event.clientY ?? pointerY;
            }
        }, { passive: true });

        const handlePointerRelease = (event) => {
            const eventId = event?.pointerId ?? 'mouse';

            if (pendingPointerId !== null && eventId === pendingPointerId) {
                clearHoldTimer();
                pendingPointerId = null;
            }

            if (activePointerId !== null && eventId === activePointerId) {
                releaseGathering();
            }
        };

        window.addEventListener('pointerup', handlePointerRelease);
        window.addEventListener('pointercancel', handlePointerRelease);
        window.addEventListener('blur', () => {
            singularityAudio.stopSwell(0.08);
            if (gravityState !== 'suspended') {
                resetAllToIdle();
            }
        });
        window.addEventListener('scroll', () => {
            if (pendingPointerId !== null) {
                clearHoldTimer();
                pendingPointerId = null;
            }

            if (gravityState !== 'idle' && gravityState !== 'suspended' && (window.scrollY || 0) > (window.innerHeight || 800) * 0.75) {
                resetAllToIdle();
            }
        }, { passive: true });

        reducedMotion.addEventListener?.('change', () => {
            if (reducedMotion.matches) {
                resetAllToIdle();
            }
        });
        forcedColors.addEventListener?.('change', () => {
            if (forcedColors.matches) {
                resetAllToIdle();
            }
        });
    }

    const revealElements = [...document.querySelectorAll('[data-reveal]')];

    if (revealElements.length && !supportsScrollTimeline && allowsMotion && 'IntersectionObserver' in window) {
        document.documentElement?.classList?.add('has-reveal-fallback');

        const revealObserver = new window.IntersectionObserver((entries, observer) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-revealed');
                    observer.unobserve(entry.target);
                }
            });
        }, {
            threshold: 0.08,
            rootMargin: '0px 0px -32px 0px',
        });

        revealElements.forEach((element) => {
            const rect = element.getBoundingClientRect?.();

            if (rect && rect.top < window.innerHeight && rect.bottom > 0) {
                element.classList.add('is-revealed');
            } else {
                revealObserver.observe(element);
            }
        });
    }
};

if (document.readyState && document.readyState !== 'loading') {
    initPublicLanding();
} else {
    document.addEventListener('DOMContentLoaded', initPublicLanding);
}

/* Academic calendar: render only the active month initially and hydrate other months/terms from the compact JSON island on demand (#94 S5). */
const WEEKDAY_LABELS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

const createCalendarMonthElement = (month, today, legendIcons) => {
    const section = document.createElement('section');
    section.className = 'calendar-month';
    section.setAttribute('data-calendar-month', '');
    section.setAttribute('data-month-key', month.key);
    section.setAttribute('data-label', month.label);
    section.setAttribute('data-open', '');
    section.setAttribute('aria-label', month.label);

    const gridWrap = document.createElement('div');
    gridWrap.className = 'calendar-month__grid';

    const title = document.createElement('h4');
    title.className = 'calendar-month__title';
    title.textContent = month.label;
    gridWrap.appendChild(title);

    const visualGrid = document.createElement('div');
    visualGrid.setAttribute('aria-hidden', 'true');

    const weekdays = document.createElement('div');
    weekdays.className = 'calendar-weekdays';
    WEEKDAY_LABELS.forEach((dayName) => {
        const span = document.createElement('span');
        span.textContent = dayName;
        weekdays.appendChild(span);
    });
    visualGrid.appendChild(weekdays);

    (month.weeks ?? []).forEach((week) => {
        const weekEl = document.createElement('div');
        weekEl.className = 'calendar-week';
        weekEl.style.setProperty('--lanes', String(week.lanes ?? 0));

        (week.days ?? []).forEach((day, index) => {
            const dayEl = document.createElement('div');
            const dayClasses = ['calendar-day'];
            if (!day.in_month) {
                dayClasses.push('calendar-day--outside');
            } else if (day.iso === today) {
                dayClasses.push('calendar-day--today');
            }
            dayEl.className = dayClasses.join(' ');
            dayEl.style.gridColumn = String(index + 1);

            if (day.in_month) {
                const num = document.createElement('span');
                num.className = 'calendar-day__number';
                num.textContent = String(day.day);
                dayEl.appendChild(num);
            }
            weekEl.appendChild(dayEl);
        });

        (week.bars ?? []).forEach((bar) => {
            const barEl = document.createElement('div');
            const barClasses = ['calendar-bar', `calendar-kind--${bar.kind}`];
            if (bar.starts) {
                barClasses.push('calendar-bar--starts');
            }
            if (bar.ends) {
                barClasses.push('calendar-bar--ends');
            }
            barEl.className = barClasses.join(' ');
            barEl.style.gridColumn = `${bar.column} / span ${bar.span}`;
            barEl.style.gridRow = String(bar.lane + 1);

            const barLabel = document.createElement('span');
            barLabel.textContent = bar.label;
            barEl.appendChild(barLabel);
            weekEl.appendChild(barEl);
        });

        visualGrid.appendChild(weekEl);
    });

    gridWrap.appendChild(visualGrid);
    section.appendChild(gridWrap);

    const agenda = document.createElement('div');
    agenda.className = 'calendar-agenda';

    const agendaTitle = document.createElement('h4');
    agendaTitle.className = 'calendar-agenda__title';
    agendaTitle.textContent = 'This month';
    agenda.appendChild(agendaTitle);

    const entries = month.entries ?? [];
    if (entries.length === 0) {
        const none = document.createElement('p');
        none.className = 'calendar-agenda__none';
        none.textContent = `No dates recorded for ${month.label}.`;
        agenda.appendChild(none);
    } else {
        const list = document.createElement('ol');
        list.className = 'calendar-list';
        list.setAttribute('role', 'list');

        entries.forEach((entry) => {
            const item = document.createElement('li');
            const itemClasses = ['calendar-entry', `calendar-kind--${entry.kind}`];
            if (entry.status === 'Ended') {
                itemClasses.push('calendar-entry--ended');
            }
            item.className = itemClasses.join(' ');

            const iconWrap = document.createElement('span');
            iconWrap.className = 'calendar-entry__icon';
            iconWrap.setAttribute('aria-hidden', 'true');
            const templateIcon = legendIcons.get(entry.kind);
            if (templateIcon) {
                iconWrap.appendChild(templateIcon.cloneNode(true));
            }
            item.appendChild(iconWrap);

            const copy = document.createElement('div');
            copy.className = 'calendar-entry__copy';

            const entryTitle = document.createElement('p');
            entryTitle.className = 'calendar-entry__title';
            entryTitle.textContent = entry.label;
            copy.appendChild(entryTitle);

            const dateLine = document.createElement('p');
            dateLine.className = 'calendar-entry__date';

            const startTime = document.createElement('time');
            startTime.setAttribute('datetime', entry.starts_on);
            startTime.textContent = entry.starts_label;
            dateLine.appendChild(startTime);

            if (!entry.same_day) {
                dateLine.appendChild(document.createTextNode(' – '));
                const endTime = document.createElement('time');
                endTime.setAttribute('datetime', entry.ends_on);
                endTime.textContent = entry.ends_label;
                dateLine.appendChild(endTime);
            }

            if (entry.no_classes) {
                dateLine.appendChild(document.createTextNode(' · No classes'));
            }

            if (entry.status === 'Ongoing') {
                dateLine.appendChild(document.createTextNode(` · ${entry.same_day ? 'Today' : 'Ongoing'}`));
            }

            copy.appendChild(dateLine);

            if (entry.cutoff_label) {
                const cutoff = document.createElement('p');
                cutoff.className = 'calendar-entry__date';
                cutoff.textContent = `${entry.cutoff_label} on the last day, Philippine time`;
                copy.appendChild(cutoff);
            }

            item.appendChild(copy);
            list.appendChild(item);
        });

        agenda.appendChild(list);
    }

    section.appendChild(agenda);

    return section;
};

const hydratePublicCalendar = (calendar) => {
    if (!calendar || calendar.hasAttribute?.('data-calendar-ready')) {
        return;
    }

    const nav = calendar.querySelector?.('[data-calendar-nav]') ?? null;
    const label = calendar.querySelector?.('[data-calendar-label]') ?? null;
    const stage = calendar.querySelector?.('[data-calendar-stage]') ?? null;
    const dataScript = calendar.querySelector?.('[data-calendar-data]') ?? null;

    if (!nav || !label) {
        return;
    }

    let payload = null;
    if (dataScript?.textContent) {
        try {
            payload = JSON.parse(dataScript.textContent);
        } catch (_) {
            payload = null;
        }
    }

    const steps = [...(nav.querySelectorAll?.('[data-calendar-step]') ?? [])];

    if (payload && Array.isArray(payload.months) && payload.months.length > 0 && stage) {
        const months = payload.months;
        const legendIcons = new Map();
        calendar.querySelectorAll?.('.calendar-legend li').forEach?.((legendItem) => {
            const kindClass = [...(legendItem.classList ?? [])].find((name) => name.startsWith('calendar-kind--'));
            const svg = legendItem.querySelector?.('svg');
            if (kindClass && svg) {
                legendIcons.set(kindClass.replace('calendar-kind--', ''), svg);
            }
        });

        let current = Math.max(0, months.findIndex((month) => month.key === payload.openKey));

        const show = (index) => {
            current = Math.min(months.length - 1, Math.max(0, index));
            const activeMonth = months[current];
            const rendered = stage.querySelector?.('[data-calendar-month]');

            if (!rendered || rendered.dataset?.monthKey !== activeMonth.key) {
                const nextEl = createCalendarMonthElement(activeMonth, payload.today ?? '', legendIcons);
                if (typeof stage.replaceChildren === 'function') {
                    stage.replaceChildren(nextEl);
                } else {
                    stage.textContent = '';
                    stage.appendChild(nextEl);
                }
            }

            label.textContent = activeMonth.label;
            steps.forEach((step) => {
                const target = current + Number(step.dataset.calendarStep);
                step.disabled = target < 0 || target >= months.length;
            });
        };

        steps.forEach((step) => step.addEventListener('click', () => {
            show(current + Number(step.dataset.calendarStep));

            // Keep keyboard focus in the control when the pressed edge button disables itself.
            if (step.disabled) {
                steps.find((other) => !other.disabled)?.focus();
            }

            // Section offsets are cached for the navigation cue; the month height may have changed.
            window.dispatchEvent(new Event('resize'));
        }));

        nav.hidden = false;
        calendar.setAttribute('data-calendar-ready', '');
        show(current);

        return;
    }

    const months = [...(calendar.querySelectorAll?.('[data-calendar-month]') ?? [])];
    let current = Math.max(0, months.findIndex((month) => month.hasAttribute('data-open')));

    if (months.length === 0) {
        return;
    }

    const show = (index) => {
        current = Math.min(months.length - 1, Math.max(0, index));
        months.forEach((month, position) => month.toggleAttribute('data-open', position === current));
        label.textContent = months[current].dataset.label;
        steps.forEach((step) => {
            const target = current + Number(step.dataset.calendarStep);
            step.disabled = target < 0 || target >= months.length;
        });
    };

    steps.forEach((step) => step.addEventListener('click', () => {
        show(current + Number(step.dataset.calendarStep));

        // Keep keyboard focus in the control when the pressed edge button disables itself.
        if (step.disabled) {
            steps.find((other) => !other.disabled)?.focus();
        }

        // Section offsets are cached for the navigation cue; the month height may have changed.
        window.dispatchEvent(new Event('resize'));
    }));

    nav.hidden = false;
    calendar.setAttribute('data-calendar-ready', '');
    show(current);
};

document.querySelectorAll('[data-calendar]').forEach((calendar) => {
    if (!calendar.closest?.('[data-calendar-term-panel][hidden]')) {
        hydratePublicCalendar(calendar);
    }
});

/* Academic calendar term switch (#94): one term at a time; inactive terms hydrate on demand. */
document.querySelectorAll('[data-calendar-terms]').forEach((terms) => {
    const picker = terms.querySelector('[data-calendar-term-switch]');
    const panels = [...terms.querySelectorAll('[data-calendar-term-panel]')];

    if (!picker || panels.length < 2) {
        return;
    }

    const show = (termId) => {
        panels.forEach((panel) => {
            const isTarget = panel.dataset.calendarTermPanel === termId;
            panel.hidden = !isTarget;
            if (isTarget) {
                hydratePublicCalendar(panel.querySelector('[data-calendar]'));
            }
        });
        window.dispatchEvent(new Event('resize'));
    };

    picker.addEventListener('change', (event) => {
        if (event.target.matches('input[name="calendar_term"]')) {
            show(event.target.value);
        }
    });

    picker.hidden = false;
    show(picker.querySelector('input[name="calendar_term"]:checked')?.value ?? panels[0].dataset.calendarTermPanel);
});
