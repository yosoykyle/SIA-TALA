const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function makeClassList(initial = []) {
    const classes = new Set(initial);

    return {
        add: (...names) => names.forEach((name) => classes.add(name)),
        remove: (...names) => names.forEach((name) => classes.delete(name)),
        toggle: (name, force) => {
            const active = force === undefined ? !classes.has(name) : Boolean(force);
            if (active) {
                classes.add(name);
            } else {
                classes.delete(name);
            }
            return active;
        },
        contains: (name) => classes.has(name),
    };
}

function makeDocumentElement({ theme = 'light', properties = new Map() } = {}) {
    const attributes = new Map([['data-bs-theme', theme]]);
    const classList = makeClassList(theme === 'dark' ? ['dark'] : []);

    return {
        dataset: {},
        classList,
        style: {
            colorScheme: theme,
            setProperty: (name, value) => properties.set(name, value),
        },
        getAttribute: (name) => attributes.get(name) ?? null,
        setAttribute: (name, value) => attributes.set(name, value),
    };
}

function landingControlsWith({ mapBounds = null, dark = true, scrollY = 500 } = {}) {
    const windowHandlers = new Map();
    const frames = [];
    const visibleClasses = makeClassList();
    const foreground = new Map();
    const mapFrame = { getBoundingClientRect: () => mapBounds };
    const scrollButton = {
        classList: visibleClasses,
        addEventListener: () => {},
        getBoundingClientRect: () => ({ left: 290, right: 334, height: 44 }),
    };
    const target = {
        getBoundingClientRect: () => ({ left: 100, top: 20, width: 60, height: 30 }),
        setAttribute: (name, value) => { foreground.set(name, value); },
    };
    const themedSurface = {
        matches: () => false,
        getAttribute: () => 'theme',
    };
    const mapSurface = {
        matches: (selector) => selector === 'iframe.institution-map',
        getAttribute: () => null,
    };
    let behindNavbar = { closest: () => themedSurface };
    const navbar = {
        contains: (element) => element === target,
        querySelector: () => null,
        querySelectorAll: () => [target],
        getBoundingClientRect: () => ({ bottom: 80 }),
        addEventListener: () => {},
    };
    const window = {
        location: { hash: '', search: '' },
        scrollY,
        innerWidth: 360,
        innerHeight: 800,
        matchMedia: (query) => ({ matches: query.includes('dark') ? dark : false, addEventListener: () => {} }),
        getComputedStyle: () => ({ bottom: '56px' }),
        requestAnimationFrame: (callback) => { frames.push(callback); return frames.length; },
        addEventListener: (event, listener) => {
            windowHandlers.set(event, [...(windowHandlers.get(event) ?? []), listener]);
        },
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement({ theme: dark ? 'dark' : 'light' }),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => ({
            '.btn-scroll-top': scrollButton,
            '.navbar': navbar,
            'iframe.institution-map': mapBounds ? mapFrame : null,
        }[selector] ?? null),
        querySelectorAll: () => [],
        elementsFromPoint: () => [target, behindNavbar],
        getElementById: () => null,
    };
    const flushFrames = () => { while (frames.length) { frames.shift()(); } };
    const emit = (event) => {
        for (const listener of windowHandlers.get(event) ?? []) { listener(); }
        flushFrames();
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });
    flushFrames();

    return {
        visible: () => visibleClasses.contains('visible'),
        foreground: () => foreground.get('data-navbar-foreground'),
        showMap: () => {
            behindNavbar = {
                closest: (selector) => selector.includes('iframe.institution-map') ? mapSurface : themedSurface,
            };
        },
        showTheme: () => { behindNavbar = { closest: () => themedSurface }; },
        setMapBounds: (bounds) => { mapBounds = bounds; },
        emit,
        window,
    };
}

test('navigation uses dark text over the visible map in dark mode and restores light text over the page', () => {
    const landing = landingControlsWith();
    assert.equal(landing.foreground(), 'white');

    landing.showMap();
    landing.emit('scroll');

    assert.equal(landing.foreground(), 'black');

    landing.showTheme();
    landing.emit('scroll');

    assert.equal(landing.foreground(), 'white');
});

test('navigation retains dark text on ordinary light theme surfaces', () => {
    const landing = landingControlsWith({ dark: false });

    assert.equal(landing.foreground(), 'black');
});

test('return control steps aside while it would cover the embedded map controls', () => {
    const landing = landingControlsWith({ mapBounds: { left: 16, right: 396, top: 300, bottom: 760 } });
    assert.equal(landing.visible(), false);

    landing.setMapBounds({ left: 16, right: 396, top: -400, bottom: 60 });
    landing.emit('scroll');

    assert.equal(landing.visible(), true);
});

function navigationWith({ hash = '', hasNavbarBar = true, innerWidth = 1280 } = {}) {
    const windowHandlers = new Map();
    const navigationHandlers = new Map();
    const navbarHandlers = new Map();
    const navListHandlers = new Map();
    const properties = new Map();
    let navbarHeight = 80;
    const closedBarHeight = 80;
    let topOffset = 0;
    let programsOffset = 700;
    let shown = false;
    const register = (handlers, event, listener) => handlers.set(event, [...(handlers.get(event) ?? []), listener]);
    const emit = (handlers, event, data) => (handlers.get(event) ?? []).forEach((listener) => listener(data));
    const makeLink = (fragment, left = 0, width = 80) => {
        const attributes = new Map();
        return {
            hash: fragment,
            attributes,
            getAttribute: (name) => attributes.get(name) ?? null,
            setAttribute: (name, value) => attributes.set(name, value),
            removeAttribute: (name) => attributes.delete(name),
            getBoundingClientRect: () => ({ left, width }),
            focus() { document.activeElement = this; },
            closest() { return this; },
        };
    };
    const navTrackHandlers = new Map();
    const noticesLink = makeLink('#notices', 96, 110);
    const programsLink = makeLink('#programs', 218, 90);
    const toggle = makeLink('');
    const notices = makeLink('');
    const top = { id: 'top', getBoundingClientRect: () => ({ top: topOffset }) };
    const programs = { id: 'programs', getBoundingClientRect: () => ({ top: programsOffset }) };
    const navbarBar = { getBoundingClientRect: () => ({ height: closedBarHeight }) };
    const navIndicator = { style: { transform: '', width: '', opacity: '0' } };
    const navList = {
        getBoundingClientRect: () => ({ left: 20, width: 320 }),
        querySelector: () => null,
        addEventListener: () => {},
    };
    const navTrack = {
        getBoundingClientRect: () => ({ left: 20, width: 320 }),
        querySelector: (selector) => selector === '[data-nav-indicator]' ? navIndicator : null,
        addEventListener: (event, listener) => register(navTrackHandlers, event, listener),
    };
    const navigation = {
        classList: { contains: (name) => name === 'show' && shown },
        querySelector: (selector) => {
            if (selector === '.landing-nav-track') { return navTrack; }
            if (selector === '.navbar-nav') { return navList; }
            return noticesLink;
        },
        querySelectorAll: () => [noticesLink, programsLink],
        addEventListener: (event, listener) => register(navigationHandlers, event, listener),
        contains: (element) => [noticesLink, programsLink].includes(element),
    };
    const navbar = {
        querySelector: (selector) => {
            if (selector === '.navbar-toggler') { return toggle; }
            if (selector.includes('data-navbar-bar') && hasNavbarBar) { return navbarBar; }
            return null;
        },
        querySelectorAll: () => [],
        getBoundingClientRect: () => ({ bottom: navbarHeight, height: navbarHeight }),
        addEventListener: (event, listener) => register(navbarHandlers, event, listener),
    };
    const document = {
        readyState: 'loading',
        activeElement: null,
        documentElement: makeDocumentElement({ properties }),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => selector === '.navbar' ? navbar : null,
        querySelectorAll: (selector) => selector === 'main section[id]' ? [top, programs] : [],
        getElementById: (id) => ({ navbarNav: navigation, notices, top, programs }[id] ?? null),
    };
    const hide = () => {
        shown = false;
        navbarHeight = 80;
        emit(navigationHandlers, 'hidden.bs.collapse');
    };
    const window = {
        innerWidth,
        location: { hash, search: '' },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        addEventListener: (event, listener) => register(windowHandlers, event, listener),
        bootstrap: { Collapse: { getOrCreateInstance: () => ({ hide }) } },
    };
    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    return {
        current: () => [noticesLink, programsLink].find((link) => link.attributes.has('aria-current'))?.hash,
        goHome: () => { window.location.hash = '#top'; emit(windowHandlers, 'hashchange'); },
        scrollToPrograms: () => { topOffset = -700; programsOffset = 0; emit(windowHandlers, 'scroll'); },
        hoverPrograms: () => emit(navTrackHandlers, 'pointerover', { target: programsLink }),
        leaveNav: () => emit(navTrackHandlers, 'pointerleave'),
        open: () => { shown = true; navbarHeight = 320; emit(navigationHandlers, 'shown.bs.collapse'); },
        resize: (nextWidth) => {
            if (nextWidth !== undefined) {
                window.innerWidth = nextWidth;
            }
            emit(windowHandlers, 'resize');
        },
        followNotices: () => emit(navigationHandlers, 'click', { target: noticesLink }),
        escape: () => emit(navbarHandlers, 'keydown', { key: 'Escape', preventDefault() {} }),
        height: () => properties.get('--tala-navbar-height'),
        indicator: () => ({ ...navIndicator.style }),
        toggleLabel: () => toggle.attributes.get('aria-label'),
        focus: () => document.activeElement,
        firstNavLink: noticesLink,
        toggle,
        notices,
    };
}

test('the nested Announcements destination has the current cue until #top or a later section is reached', () => {
    const navigation = navigationWith({ hash: '#notices' });
    assert.equal(navigation.current(), '#notices');
    navigation.goHome();
    assert.equal(navigation.current(), undefined);

    const announcements = navigationWith({ hash: '#notices' });
    announcements.scrollToPrograms();
    assert.equal(announcements.current(), '#programs');
});

test('sliding nav indicator hides at #top, tracks hovered and active desktop section links, and hides on mobile', () => {
    const navigation = navigationWith({ innerWidth: 1280 });
    assert.equal(navigation.indicator().opacity, '0');

    navigation.hoverPrograms();
    assert.deepEqual(navigation.indicator(), { transform: 'translateX(198px)', width: '90px', opacity: '1' });

    navigation.leaveNav();
    assert.equal(navigation.indicator().opacity, '0');

    navigation.scrollToPrograms();
    assert.deepEqual(navigation.indicator(), { transform: 'translateX(198px)', width: '90px', opacity: '1' });

    navigation.resize(390);
    assert.equal(navigation.indicator().opacity, '0');
});

test('opening and closing mobile navigation keeps masthead height stable and restores toggle focus on Escape', () => {
    for (const hasNavbarBar of [true, false]) {
        const navigation = navigationWith({ hasNavbarBar, innerWidth: 390 });
        assert.equal(navigation.height(), '80px');
        navigation.open();
        navigation.resize();
        assert.equal(navigation.height(), '80px');
        assert.equal(navigation.toggleLabel(), 'Close navigation menu');
        assert.equal(navigation.focus(), navigation.firstNavLink);
        navigation.escape();
        assert.equal(navigation.height(), '80px');
        assert.equal(navigation.toggleLabel(), 'Open navigation menu');
        assert.equal(navigation.focus(), navigation.toggle);
    }
});

test('following an anchor closes mobile navigation and focuses the destination after collapse', () => {
    const navigation = navigationWith({ innerWidth: 390 });
    navigation.open();
    navigation.followNotices();
    assert.equal(navigation.height(), '80px');
    assert.equal(navigation.focus(), navigation.notices);
});

test('automatic OS theme sync updates data-bs-theme, .dark class, colorScheme, and navbar contrast with smooth transitions', () => {
    const runScenario = ({ withViewTransition = false } = {}) => {
        let colorSchemeListener = null;
        const timers = [];
        const frames = [];
        let viewTransitionCalled = 0;
        let finishTransition = null;
        const contrastTarget = {
            attrs: new Map(),
            getBoundingClientRect: () => ({ left: 100, top: 20, width: 60, height: 30 }),
            setAttribute: (name, value) => contrastTarget.attrs.set(name, value),
        };
        const themedSurface = { matches: () => false, getAttribute: () => 'theme' };
        const navbar = {
            contains: (element) => element === contrastTarget,
            querySelector: () => null,
            querySelectorAll: (selector) => selector === '[data-navbar-contrast-target]' ? [contrastTarget] : [],
            getBoundingClientRect: () => ({ bottom: 80, height: 80 }),
            addEventListener: () => {},
        };
        const documentElement = makeDocumentElement({ theme: 'light' });
        const window = {
            location: { hash: '', search: '' },
            innerWidth: 1280,
            innerHeight: 800,
            matchMedia: (query) => ({
                matches: false,
                addEventListener: (event, listener) => {
                    if (query.includes('dark') && event === 'change') {
                        colorSchemeListener = listener;
                    }
                },
            }),
            setTimeout: (fn) => { timers.push(fn); return timers.length; },
            clearTimeout: () => {},
            requestAnimationFrame: (callback) => { frames.push(callback); return frames.length; },
            addEventListener: () => {},
        };
        const document = {
            readyState: 'loading',
            documentElement,
            startViewTransition: withViewTransition
                ? (cb) => {
                    viewTransitionCalled += 1;
                    cb();
                    return {
                        finished: {
                            then: (onFulfilled) => { finishTransition = onFulfilled; },
                        },
                    };
                }
                : undefined,
            addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
            querySelector: (selector) => selector === '.navbar' ? navbar : null,
            querySelectorAll: () => [],
            elementsFromPoint: () => [contrastTarget, { closest: () => themedSurface }],
            getElementById: () => null,
        };
        const flushFrames = () => { while (frames.length) { frames.shift()(); } };

        vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });
        flushFrames();

        assert.equal(documentElement.getAttribute('data-bs-theme'), 'light');
        assert.equal(documentElement.classList.contains('dark'), false);
        assert.equal(documentElement.style.colorScheme, 'light');
        assert.equal(contrastTarget.attrs.get('data-navbar-foreground'), 'black');

        colorSchemeListener({ matches: true });
        assert.equal(documentElement.getAttribute('data-bs-theme'), 'dark');
        assert.equal(documentElement.classList.contains('dark'), true);
        assert.equal(documentElement.style.colorScheme, 'dark');
        flushFrames();
        assert.equal(contrastTarget.attrs.get('data-navbar-foreground'), 'white');

        if (withViewTransition) {
            assert.equal(viewTransitionCalled, 1);
            assert.equal(documentElement.classList.contains('is-theme-view-transition'), true);
            finishTransition();
            assert.equal(documentElement.classList.contains('is-theme-view-transition'), false);
        } else {
            assert.equal(documentElement.classList.contains('is-theme-transitioning'), true);
            assert.equal(timers.length, 1);
            timers.shift()();
            assert.equal(documentElement.classList.contains('is-theme-transitioning'), false);
        }
    };

    runScenario({ withViewTransition: false });
    runScenario({ withViewTransition: true });
});

test('cursor spotlight updates --mouse-x and --mouse-y percentages on hover-capable motion-enabled devices', () => {
    const cardHandlers = new Map();
    const cardProps = new Map();
    let rect = { left: 100, top: 200, width: 200, height: 100 };
    const card = {
        getBoundingClientRect: () => rect,
        style: { setProperty: (name, value) => cardProps.set(name, value) },
        addEventListener: (event, listener) => cardHandlers.set(event, listener),
    };
    const window = {
        location: { hash: '', search: '' },
        matchMedia: (query) => ({
            matches: query.includes('hover: hover') || query.includes('no-preference'),
            addEventListener: () => {},
        }),
        ResizeObserver: class {
            observe() {}
        },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: () => null,
        querySelectorAll: (selector) => selector === '[data-spotlight]' ? [card] : [],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    cardHandlers.get('pointerenter')();
    cardHandlers.get('pointermove')({ clientX: 200, clientY: 250 });
    assert.equal(cardProps.get('--mouse-x'), '50.0%');
    assert.equal(cardProps.get('--mouse-y'), '50.0%');
});

test('copy campus address works via CommandEvent and click fallback with live feedback and 2s reset', async () => {
    for (const hasCommandEvent of [true, false]) {
        const docHandlers = new Map();
        const commandCaptures = [];
        const timers = [];
        const buttonClasses = makeClassList();
        const feedback = { textContent: '' };
        const wrapper = {
            querySelector: (selector) => selector.includes('data-copy-feedback') ? feedback : null,
        };
        const button = {
            classList: buttonClasses,
            getAttribute: (name) => name === 'commandfor' ? 'campus-address' : null,
            closest: (selector) => selector === '.copy-control'
                ? wrapper
                : selector.includes('command="--copy"')
                    ? button
                    : null,
        };
        const address = { textContent: '  123 Servitech Ave, San Pedro  ' };
        let copiedText = null;
        const window = {
            location: { hash: '', search: '' },
            matchMedia: () => ({ matches: false, addEventListener: () => {} }),
            navigator: {
                clipboard: {
                    writeText: async (text) => { copiedText = text; },
                },
            },
            setTimeout: (fn) => { timers.push(fn); return timers.length; },
            clearTimeout: () => {},
            addEventListener: () => {},
        };
        if (hasCommandEvent) {
            window.CommandEvent = function CommandEvent() {};
        }
        const document = {
            readyState: 'loading',
            documentElement: makeDocumentElement(),
            addEventListener: (event, listener, options) => {
                if (event === 'DOMContentLoaded') {
                    listener();
                } else {
                    if (event === 'command') {
                        commandCaptures.push(options === true || options?.capture === true);
                    }
                    docHandlers.set(event, [...(docHandlers.get(event) ?? []), listener]);
                }
            },
            querySelector: () => null,
            querySelectorAll: () => [],
            getElementById: (id) => id === 'campus-address' ? address : null,
        };

        vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

        if (hasCommandEvent) {
            assert.deepEqual(commandCaptures, [true]);
            docHandlers.get('command').forEach((fn) => fn({ command: '--copy', source: button, target: address }));
        } else {
            docHandlers.get('click').forEach((fn) => fn({ target: button }));
        }

        await new Promise((resolve) => setImmediate(resolve));
        assert.equal(copiedText, '123 Servitech Ave, San Pedro');
        assert.equal(buttonClasses.contains('is-copied'), true);
        assert.equal(feedback.textContent, 'Copied');

        timers[0]();
        assert.equal(buttonClasses.contains('is-copied'), false);
        assert.equal(feedback.textContent, '');
    }
});

function revealWith({ supportsScrollTimeline = false, noPreference = true, hasObserver = true } = {}) {
    let observerCallback = null;
    const observed = [];
    const unobserved = [];
    const makeRevealElement = (top, bottom) => {
        const classList = makeClassList();
        return {
            classList,
            getBoundingClientRect: () => ({ top, bottom }),
        };
    };
    const aboveFold = makeRevealElement(120, 320);
    const belowFold = makeRevealElement(1100, 1400);
    const documentElement = makeDocumentElement();
    const window = {
        innerHeight: 800,
        location: { hash: '', search: '' },
        matchMedia: (query) => ({
            matches: query.includes('no-preference') ? noPreference : false,
            addEventListener: () => {},
        }),
        addEventListener: () => {},
    };

    if (hasObserver) {
        window.IntersectionObserver = class {
            constructor(callback) { observerCallback = callback; }
            observe(element) { observed.push(element); }
            unobserve(element) { unobserved.push(element); }
        };
    }

    const document = {
        readyState: 'loading',
        documentElement,
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: () => null,
        querySelectorAll: (selector) => selector === '[data-reveal]' ? [aboveFold, belowFold] : [],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), {
        window,
        document,
        URLSearchParams,
        CSS: { supports: () => supportsScrollTimeline },
    });

    return {
        hasFallbackClass: () => documentElement.classList.contains('has-reveal-fallback'),
        isAboveFoldRevealed: () => aboveFold.classList.contains('is-revealed'),
        isBelowFoldRevealed: () => belowFold.classList.contains('is-revealed'),
        observed,
        unobserved,
        aboveFold,
        belowFold,
        intersectBelowFold: () => observerCallback?.(
            [{ target: belowFold, isIntersecting: true }],
            { unobserve: (element) => unobserved.push(element) }
        ),
    };
}

test('scroll reveal fallback observes offscreen elements only when scroll-driven animations are unsupported', () => {
    const landing = revealWith({ supportsScrollTimeline: false, noPreference: true, hasObserver: true });
    assert.equal(landing.hasFallbackClass(), true);
    assert.equal(landing.isAboveFoldRevealed(), true);
    assert.equal(landing.isBelowFoldRevealed(), false);
    assert.deepEqual(landing.observed, [landing.belowFold]);

    landing.intersectBelowFold();
    assert.equal(landing.isBelowFoldRevealed(), true);
    assert.deepEqual(landing.unobserved, [landing.belowFold]);
});

test('scroll reveal fallback stays inactive when scroll-timeline is supported, reduced motion is requested, or IntersectionObserver is missing', () => {
    for (const options of [
        { supportsScrollTimeline: true },
        { noPreference: false },
        { hasObserver: false },
    ]) {
        const landing = revealWith(options);
        assert.equal(landing.hasFallbackClass(), false);
        assert.deepEqual(landing.observed, []);
    }
});

function modalLinkWith({ href = 'https://tala.test/', bootstrap = true, modalPresent = true } = {}) {
    const windowHandlers = new Map();
    const modalHandlers = new Map();
    const opened = [];
    let ready;
    const modalElement = {
        addEventListener: (event, listener) => modalHandlers.set(event, listener),
    };
    const window = {
        location: new URL(href),
        matchMedia: () => ({ matches: false, addEventListener() {} }),
        addEventListener: (event, listener) => {
            windowHandlers.set(event, [...(windowHandlers.get(event) ?? []), listener]);
        },
        history: {
            replaceState: (state, title, url) => { window.location = new URL(url, window.location); },
        },
    };

    if (bootstrap) {
        window.bootstrap = {
            Modal: { getOrCreateInstance: (element) => ({ show: () => opened.push(element) }) },
        };
    }

    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => { ready = listener; },
        querySelector: () => null,
        querySelectorAll: () => [],
        getElementById: (id) => modalPresent && ['supportModal', 'privacyModal', 'accessibilityModal'].includes(id)
            ? modalElement : null,
    };
    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URL, URLSearchParams });
    ready();

    return {
        opened,
        modalElement,
        location: () => window.location,
        close: () => modalHandlers.get('hidden.bs.modal')?.(),
        follow: (hash) => {
            window.location.hash = hash;
            windowHandlers.get('hashchange').forEach((listener) => listener());
        },
    };
}

test('the Support deep link opens the existing modal on arrival and can reopen after dismissal', () => {
    const landing = modalLinkWith({ href: 'https://tala.test/?duration=4#support' });
    assert.deepEqual(landing.opened, [landing.modalElement]);

    landing.close();
    assert.equal(landing.location().hash, '');
    assert.equal(landing.location().search, '?duration=4');

    landing.follow('#support');
    assert.equal(landing.opened.length, 2);
});

test('Programs and Announcements anchors keep their navigation without opening Support', () => {
    const landing = modalLinkWith();

    landing.follow('#programs');
    landing.follow('#notices');

    assert.deepEqual(landing.opened, []);
    assert.equal(landing.location().hash, '#notices');
});

test('legacy informational modal query links preserve filters and section navigation on dismissal', () => {
    for (const modal of ['support', 'privacy', 'accessibility']) {
        const landing = modalLinkWith({ href: `https://tala.test/?duration=4&modal=${modal}#programs` });
        assert.deepEqual(landing.opened, [landing.modalElement]);

        landing.close();

        assert.equal(landing.location().search, '?duration=4');
        assert.equal(landing.location().hash, '#programs');
    }
});

test('a Support fragment degrades safely if Bootstrap or its modal element is unavailable', () => {
    assert.deepEqual(modalLinkWith({ href: 'https://tala.test/#support', bootstrap: false }).opened, []);
    assert.deepEqual(modalLinkWith({ href: 'https://tala.test/#support', modalPresent: false }).opened, []);
});

test('program detail modal syncs ?program= query parameter and restores focus on dismissal', () => {
    const modalHandlers = new Map();
    const opened = [];
    const readMoreButton = {
        focused: false,
        focus() { this.focused = true; },
    };
    const programModal = {
        dataset: { programDetailModal: '42' },
        addEventListener: (event, listener) => modalHandlers.set(event, listener),
    };
    const window = {
        location: new URL('https://tala.test/?program=42#programs'),
        matchMedia: () => ({ matches: false, addEventListener() {} }),
        addEventListener: () => {},
        history: {
            replaceState: (state, title, url) => { window.location = new URL(url, window.location); },
        },
        bootstrap: {
            Modal: { getOrCreateInstance: (element) => ({ show: () => opened.push(element) }) },
        },
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => selector === '[data-program-read-more="42"]' ? readMoreButton : null,
        querySelectorAll: (selector) => selector === '[data-program-detail-modal]' ? [programModal] : [],
        getElementById: (id) => id === 'programDetailModal-42' ? programModal : null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URL, URLSearchParams });

    assert.deepEqual(opened, [programModal]);
    modalHandlers.get('shown.bs.modal')?.();
    assert.equal(window.location.search, '?program=42');

    modalHandlers.get('hidden.bs.modal')?.();
    assert.equal(window.location.search, '');
    assert.equal(window.location.hash, '#programs');
    assert.equal(readMoreButton.focused, true);
});

function physicsWith({ finePointer = true, hoverPointer = true, noPreference = true, modalOpen = false } = {}) {
    const windowHandlers = new Map();
    const docHandlers = new Map();
    const properties = new Map();
    const frames = [];
    const scrollCalls = [];
    const scrollBehaviors = [];
    const documentElement = makeDocumentElement({ properties });
    documentElement.scrollHeight = 2400;
    let fakeTime = 1000;

    const window = {
        scrollY: 0,
        innerWidth: 1200,
        innerHeight: 800,
        location: { hash: '', search: '' },
        matchMedia: (query) => ({
            matches: query.includes('pointer: fine')
                ? finePointer
                : query.includes('hover: hover')
                    ? hoverPointer
                    : query.includes('no-preference')
                        ? noPreference
                        : false,
            addEventListener: () => {},
        }),
        scrollTo: (optionsOrX, maybeY) => {
            const y = typeof optionsOrX === 'object' && optionsOrX !== null ? optionsOrX.top : maybeY;
            const behavior = typeof optionsOrX === 'object' && optionsOrX !== null ? optionsOrX.behavior : undefined;
            window.scrollY = y;
            scrollCalls.push(y);
            scrollBehaviors.push(behavior);
        },
        requestAnimationFrame: (callback) => {
            frames.push(callback);
            return frames.length;
        },
        cancelAnimationFrame: () => {},
        addEventListener: (event, listener) => {
            windowHandlers.set(event, [...(windowHandlers.get(event) ?? []), listener]);
        },
    };
    const document = {
        readyState: 'loading',
        documentElement,
        addEventListener: (event, listener) => {
            if (event === 'DOMContentLoaded') {
                listener();
            } else {
                docHandlers.set(event, [...(docHandlers.get(event) ?? []), listener]);
            }
        },
        querySelector: (selector) => selector === '.modal.show' && modalOpen ? {} : null,
        querySelectorAll: () => [],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), {
        window,
        document,
        URLSearchParams,
        CSS: { supports: () => false },
    });

    return {
        dispatchWheel: (overrides = {}) => {
            let prevented = false;
            const event = {
                deltaX: 0,
                deltaY: 120,
                deltaMode: 0,
                ctrlKey: false,
                metaKey: false,
                target: null,
                preventDefault: () => { prevented = true; },
                ...overrides,
            };
            (windowHandlers.get('wheel') ?? []).forEach((fn) => fn(event));
            return prevented;
        },
        dispatchPointerMove: (clientX, clientY) => {
            (windowHandlers.get('pointermove') ?? []).forEach((fn) => fn({ clientX, clientY }));
        },
        dispatchAsyncScroll: () => {
            (windowHandlers.get('scroll') ?? []).forEach((fn) => fn());
        },
        flushFrames: (limit = 200, { emitAsyncScroll = false } = {}) => {
            let count = 0;
            while (frames.length && count < limit) {
                fakeTime += 16.667;
                frames.shift()(fakeTime);
                if (emitAsyncScroll) {
                    (windowHandlers.get('scroll') ?? []).forEach((fn) => fn());
                }
                count += 1;
            }
        },
        scrollCalls,
        scrollBehaviors,
        window,
        prop: (name) => properties.get(name),
    };
}

test('native compositor scroll is never hijacked by JS wheel listeners', () => {
    for (const options of [{}, { noPreference: false }, { modalOpen: true }]) {
        const active = physicsWith(options);
        assert.equal(active.dispatchWheel({ deltaY: 400 }), false);
        assert.equal(active.dispatchWheel({ deltaY: 200, ctrlKey: true }), false);
        active.flushFrames(20);
        assert.deepEqual(active.scrollCalls, []);
    }
});

test('pointer parallax lerps --px and --py and native scroll updates --scroll-progress, --hero-progress, and --bottom-blur-opacity', () => {
    const landing = physicsWith();
    assert.equal(landing.prop('--scroll-progress'), '0.0000');
    assert.equal(landing.prop('--hero-progress'), '0.0000');
    assert.equal(landing.prop('--bottom-blur-opacity'), '0.0000');

    landing.dispatchPointerMove(1200, 0);
    landing.flushFrames();
    assert.equal(landing.prop('--px'), '1.0000');
    assert.equal(landing.prop('--py'), '-1.0000');

    landing.window.scrollY = 168; // (168 - 96) / 144 -> 0.5000 opacity
    landing.dispatchAsyncScroll();
    landing.flushFrames();
    assert.equal(landing.prop('--bottom-blur-opacity'), '0.5000');
    assert.equal(landing.prop('--scroll-progress'), '0.1050');
    assert.equal(landing.prop('--hero-progress'), '0.2100');

    landing.window.scrollY = 318; // >= 240 -> 1.0000 opacity
    landing.dispatchAsyncScroll();
    landing.flushFrames();
    assert.equal(landing.prop('--bottom-blur-opacity'), '1.0000');
});

test('clicking a[href="#top"] scrolls to top 0 even when scrolled down on a sticky hero', () => {
    const docHandlers = new Map();
    const scrollCalls = [];
    const replacedUrls = [];
    const topLink = {
        closest: (selector) => selector === 'a[href="#top"]' ? topLink : null,
    };
    const window = {
        scrollY: 1200,
        innerWidth: 1200,
        innerHeight: 800,
        location: { pathname: '/', search: '', hash: '#programs' },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        scrollTo: (options) => {
            scrollCalls.push({ top: options.top, left: options.left, behavior: options.behavior });
            window.scrollY = options.top;
        },
        history: {
            state: null,
            replaceState: (state, title, url) => replacedUrls.push(url),
        },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => {
            if (event === 'DOMContentLoaded') {
                listener();
            } else {
                docHandlers.set(event, [...(docHandlers.get(event) ?? []), listener]);
            }
        },
        querySelector: () => null,
        querySelectorAll: () => [],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), {
        window,
        document,
        URLSearchParams,
        CSS: { supports: () => false },
    });

    let prevented = false;
    (docHandlers.get('click') ?? []).forEach((fn) => fn({
        target: topLink,
        preventDefault: () => { prevented = true; },
    }));

    assert.equal(prevented, true);
    assert.deepEqual(scrollCalls, [{ top: 0, left: 0, behavior: 'smooth' }]);
    assert.deepEqual(replacedUrls, ['/#top']);
});

test('clicking crest a[data-landing-home-link] on / smoothly scrolls to top, clears hash, and hides nav indicator', () => {
    const docHandlers = new Map();
    const scrollCalls = [];
    const replacedUrls = [];
    let collapseHideCount = 0;
    const programsLink = {
        hash: '#programs',
        attributes: new Map([['aria-current', 'location']]),
        getAttribute: (name) => name === 'aria-current' ? 'location' : null,
        setAttribute(name, value) { this.attributes.set(name, value); },
        removeAttribute(name) { this.attributes.delete(name); },
        getBoundingClientRect: () => ({ left: 200, width: 80 }),
    };
    const navIndicator = { style: { transform: 'translateX(180px)', width: '80px', opacity: '1' } };
    const navTrack = {
        getBoundingClientRect: () => ({ left: 20, width: 320 }),
        querySelector: (selector) => selector === '[data-nav-indicator]' ? navIndicator : null,
        addEventListener: () => {},
    };
    const navigation = {
        classList: { contains: (name) => name === 'show' },
        querySelector: (selector) => selector === '.landing-nav-track' ? navTrack : null,
        querySelectorAll: () => [programsLink],
        addEventListener: () => {},
    };
    const topSection = { id: 'top', offsetTop: 0, getBoundingClientRect: () => ({ top: -window.scrollY }) };
    const programsSection = { id: 'programs', offsetTop: 500, getBoundingClientRect: () => ({ top: 500 - window.scrollY }) };
    const crestLink = {
        pathname: '/',
        closest: (selector) => selector === 'a[data-landing-home-link]' ? crestLink : null,
    };
    const window = {
        scrollY: 1200,
        innerWidth: 1200,
        innerHeight: 800,
        location: { pathname: '/', search: '', hash: '#programs' },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        scrollTo: (options) => {
            scrollCalls.push({ top: options.top, left: options.left, behavior: options.behavior });
            window.scrollY = options.top;
            window.location.hash = '';
        },
        history: {
            state: null,
            replaceState: (state, title, url) => replacedUrls.push(url),
        },
        bootstrap: {
            Collapse: {
                getOrCreateInstance: () => ({ hide: () => { collapseHideCount += 1; } }),
            },
        },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => {
            if (event === 'DOMContentLoaded') {
                listener();
            } else {
                docHandlers.set(event, [...(docHandlers.get(event) ?? []), listener]);
            }
        },
        querySelector: () => null,
        querySelectorAll: (selector) => selector === 'main section[id]' ? [topSection, programsSection] : [],
        getElementById: (id) => id === 'navbarNav' ? navigation : null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), {
        window,
        document,
        URLSearchParams,
        CSS: { supports: () => false },
    });

    let modifiedPrevented = false;
    (docHandlers.get('click') ?? []).forEach((fn) => fn({
        target: crestLink,
        button: 0,
        metaKey: true,
        preventDefault: () => { modifiedPrevented = true; },
    }));
    assert.equal(modifiedPrevented, false);

    let prevented = false;
    (docHandlers.get('click') ?? []).forEach((fn) => fn({
        target: crestLink,
        button: 0,
        preventDefault: () => { prevented = true; },
    }));

    assert.equal(prevented, true);
    assert.equal(collapseHideCount, 1);
    assert.deepEqual(scrollCalls, [{ top: 0, left: 0, behavior: 'smooth' }]);
    assert.deepEqual(replacedUrls, ['/']);
    assert.equal(programsLink.attributes.has('aria-current'), false);
    assert.equal(navIndicator.style.opacity, '0');
});

test('navbar contrast updates skip .landing-nav-track pill links over Google Maps while updating bare targets', () => {
    const frames = [];
    const bareAttrs = new Map();
    const pillAttrs = new Map();
    const bareTarget = {
        closest: () => null,
        getBoundingClientRect: () => ({ left: 40, top: 20, width: 80, height: 24 }),
        setAttribute: (name, value) => bareAttrs.set(name, value),
    };
    const pillLink = {
        closest: (selector) => selector === '.landing-nav-track' ? {} : null,
        getBoundingClientRect: () => ({ left: 200, top: 20, width: 60, height: 24 }),
        setAttribute: (name, value) => pillAttrs.set(name, value),
    };
    const mapSurface = {
        matches: (selector) => selector === 'iframe.institution-map',
        getAttribute: () => null,
    };
    const navbar = {
        contains: (el) => el === bareTarget || el === pillLink,
        querySelector: () => null,
        querySelectorAll: (selector) => selector === '[data-navbar-contrast-target]' ? [bareTarget, pillLink] : [],
        getBoundingClientRect: () => ({ bottom: 80 }),
        addEventListener: () => {},
    };
    const window = {
        location: { hash: '', search: '' },
        innerWidth: 1280,
        innerHeight: 800,
        matchMedia: (query) => ({ matches: query.includes('dark'), addEventListener: () => {} }),
        requestAnimationFrame: (callback) => { frames.push(callback); return frames.length; },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement({ theme: 'dark' }),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => selector === '.navbar' ? navbar : null,
        querySelectorAll: () => [],
        elementsFromPoint: () => [bareTarget, { closest: () => mapSurface }],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });
    while (frames.length) { frames.shift()(); }

    assert.equal(bareAttrs.get('data-navbar-foreground'), 'black');
    assert.equal(pillAttrs.has('data-navbar-foreground'), false);
});

function campusDeckWith({ cardCount = 3, reduced = false } = {}) {
    const deckHandlers = new Map();
    const buttonHandlers = new Map();
    const timers = [];
    let intervalCallback = null;
    let intervalCleared = false;
    const counter = { textContent: '' };
    const prevBtn = { addEventListener: (e, fn) => buttonHandlers.set(`prev:${e}`, fn) };
    const nextBtn = { addEventListener: (e, fn) => buttonHandlers.set(`next:${e}`, fn) };
    const cards = Array.from({ length: cardCount }, () => {
        const classList = makeClassList();
        const attrs = new Map();
        const card = {
            classList,
            attrs,
            setAttribute: (name, value) => attrs.set(name, value),
            getAttribute: (name) => attrs.get(name) ?? null,
            closest: (selector) => selector.includes('[data-deck-card]') ? card : null,
        };
        return card;
    });
    const deck = {
        contains: () => false,
        addEventListener: (e, fn) => deckHandlers.set(e, fn),
        querySelector: (selector) => ({
            '[data-deck-prev]': prevBtn,
            '[data-deck-next]': nextBtn,
            '[data-deck-counter]': counter,
        }[selector] ?? null),
        querySelectorAll: (selector) => selector === '[data-deck-card]' ? cards : [],
    };
    const window = {
        location: { hash: '', search: '' },
        matchMedia: (query) => ({
            matches: query.includes('reduce') ? reduced : false,
            addEventListener: () => {},
        }),
        setInterval: (fn) => { intervalCallback = fn; return 1; },
        clearInterval: () => { intervalCleared = true; intervalCallback = null; },
        setTimeout: (fn) => { timers.push(fn); return timers.length; },
        clearTimeout: () => {},
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        hidden: false,
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => selector === '[data-campus-deck]' ? deck : null,
        querySelectorAll: () => [],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    return {
        activeIndex: () => cards.findIndex((c) => c.classList.contains('is-active')),
        nextIndex: () => cards.findIndex((c) => c.classList.contains('is-next')),
        hiddenFlags: () => cards.map((c) => c.getAttribute('aria-hidden')),
        counter: () => counter.textContent,
        isExiting: (i) => cards[i].classList.contains('is-exiting'),
        clickNext: () => buttonHandlers.get('next:click')?.(),
        clickPrev: () => buttonHandlers.get('prev:click')?.(),
        clickFrontCard: () => deckHandlers.get('click')?.({ target: cards.find((c) => c.classList.contains('is-active')) }),
        hover: () => deckHandlers.get('pointerenter')?.(),
        leave: () => deckHandlers.get('pointerleave')?.(),
        tick: () => intervalCallback?.(),
        hasInterval: () => intervalCallback !== null,
        intervalCleared: () => intervalCleared,
        flushTimers: () => { while (timers.length) { timers.shift()(); } },
    };
}

test('stacked campus photo deck cycles slides, updates counter and aria-hidden, and pauses on hover', () => {
    const deck = campusDeckWith({ cardCount: 3 });
    assert.equal(deck.activeIndex(), 0);
    assert.equal(deck.nextIndex(), 1);
    assert.deepEqual(deck.hiddenFlags(), ['false', 'true', 'true']);
    assert.equal(deck.counter(), '1 / 3');
    assert.equal(deck.hasInterval(), true);

    deck.tick();
    assert.equal(deck.activeIndex(), 1);
    assert.equal(deck.isExiting(0), true);
    assert.equal(deck.counter(), '2 / 3');
    deck.flushTimers();
    assert.equal(deck.isExiting(0), false);

    deck.clickFrontCard();
    assert.equal(deck.activeIndex(), 2);
    assert.equal(deck.counter(), '3 / 3');

    deck.clickPrev();
    assert.equal(deck.activeIndex(), 1);

    deck.hover();
    assert.equal(deck.intervalCleared(), true);
    assert.equal(deck.hasInterval(), false);
    deck.leave();
    assert.equal(deck.hasInterval(), true);
});

test('stacked campus photo deck disables auto-cycling under prefers-reduced-motion while keeping manual controls', () => {
    const deck = campusDeckWith({ cardCount: 3, reduced: true });
    assert.equal(deck.hasInterval(), false);
    assert.equal(deck.activeIndex(), 0);

    deck.clickNext();
    assert.equal(deck.activeIndex(), 1);
    assert.equal(deck.counter(), '2 / 3');
});

test('interactive sheet handle supports RAF-coalesced 1:1 pointer drag up/down with cached bounds and click toggle between hero and sheet', () => {
    const handleHandlers = new Map();
    const handleClasses = makeClassList();
    const sheetClasses = makeClassList();
    const scrollCalls = [];
    let domRectReads = 0;
    const sheet = {
        classList: sheetClasses,
        getBoundingClientRect: () => {
            domRectReads += 1;
            return { top: 700 - window.scrollY };
        },
    };
    const handle = {
        classList: handleClasses,
        closest: (selector) => selector === '.landing-content-sheet' ? sheet : null,
        addEventListener: (event, listener) => handleHandlers.set(event, listener),
        setPointerCapture: () => {},
        releasePointerCapture: () => {},
    };
    const notices = {
        getBoundingClientRect: () => {
            domRectReads += 1;
            return { top: 760 - window.scrollY };
        },
    };
    const navbar = {
        querySelector: () => null,
        querySelectorAll: () => [],
        getBoundingClientRect: () => {
            domRectReads += 1;
            return { bottom: 76, height: 76 };
        },
        addEventListener: () => {},
    };
    const documentElement = makeDocumentElement();
    documentElement.scrollHeight = 2400;
    let now = 1000;
    const frames = new Map();
    let nextFrameId = 1;

    const window = {
        scrollY: 0,
        innerWidth: 1280,
        innerHeight: 800,
        location: { hash: '', search: '' },
        performance: { now: () => now },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        scrollTo: (options) => {
            window.scrollY = options.top;
            scrollCalls.push({ top: options.top, behavior: options.behavior });
        },
        requestAnimationFrame: (callback) => {
            const id = nextFrameId;
            nextFrameId += 1;
            frames.set(id, callback);
            return id;
        },
        cancelAnimationFrame: (id) => {
            frames.delete(id);
        },
        addEventListener: () => {},
    };
    const flushOneFrame = () => {
        const entry = frames.entries().next();
        if (!entry.done) {
            const [id, callback] = entry.value;
            frames.delete(id);
            now += 16;
            callback(now);
        }
    };
    const flushSnap = () => {
        let guard = 0;
        while (frames.size && guard < 100) {
            const [id, callback] = frames.entries().next().value;
            frames.delete(id);
            now += 34;
            callback(now);
            guard += 1;
        }
    };
    const document = {
        readyState: 'loading',
        documentElement,
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => ({
            '.navbar': navbar,
            '[data-sheet-handle]': handle,
            '.landing-content-sheet': sheet,
        }[selector] ?? null),
        querySelectorAll: () => [],
        getElementById: (id) => id === 'notices' ? notices : null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    // 1. Multiple pointermoves coalesce into 1 RAF per frame with 1:1 tracking and zero DOM reads during drag
    handleHandlers.get('pointerdown')({ pointerId: 1, button: 0, clientY: 600 });
    assert.equal(documentElement.classList.contains('is-dragging'), true);
    assert.equal(handleClasses.contains('is-dragging'), true);
    assert.equal(sheetClasses.contains('is-dragging'), true);

    const readsAfterDown = domRectReads;
    const callsBeforeMove = scrollCalls.length;
    now += 100;
    handleHandlers.get('pointermove')({ pointerId: 1, clientY: 450 });
    now += 4;
    handleHandlers.get('pointermove')({ pointerId: 1, clientY: 280 });
    assert.equal(scrollCalls.length, callsBeforeMove); // coalesced until RAF
    assert.equal(domRectReads, readsAfterDown);

    flushOneFrame();
    assert.equal(scrollCalls.length, callsBeforeMove + 1);
    assert.equal(window.scrollY, 320); // 1:1 tracking: 0 - (280 - 600) = 320
    assert.equal(domRectReads, readsAfterDown);

    now += 200;
    handleHandlers.get('pointerup')({ pointerId: 1, clientY: 280 });
    assert.equal(documentElement.classList.contains('is-dragging'), false);
    assert.equal(handleClasses.contains('is-dragging'), false);
    flushSnap();
    assert.equal(window.scrollY, 616); // sheet top (700) - navBottom (76) - 8px clearance = 616
    assert.ok(sheet.getBoundingClientRect().top > navbar.getBoundingClientRect().bottom);

    // 2. Drag downward toward top -> returns to 0
    handleHandlers.get('pointerdown')({ pointerId: 2, button: 0, clientY: 200 });
    now += 200;
    handleHandlers.get('pointermove')({ pointerId: 2, clientY: 650 });
    flushOneFrame();
    assert.equal(window.scrollY, 166); // 616 - (650 - 200) = 166

    now += 200;
    handleHandlers.get('pointerup')({ pointerId: 2, clientY: 650 });
    flushSnap();
    assert.equal(window.scrollY, 0);
    handleHandlers.get('click')(); // suppressed after drag
    assert.equal(window.scrollY, 0);

    // 3. Click toggle opens sheet from 0, then closes back to 0
    handleHandlers.get('click')();
    flushSnap();
    assert.equal(window.scrollY, 616);
    handleHandlers.get('click')();
    flushSnap();
    assert.equal(window.scrollY, 0);
});

test('program catalog filters update cards, summary, status announcement, clear action, and URL without page reload', () => {
    const formHandlers = new Map();
    const clearHandlers = new Map();
    const replacedUrls = [];
    let viewTransitionCalls = 0;
    let formSubmitCount = 0;

    const makeRadio = (name, value, checked = false) => ({
        name,
        value,
        checked,
        matches: (selector) => selector === 'input[type="radio"]',
    });

    const durationRadios = [
        makeRadio('duration', '', true),
        makeRadio('duration', '2', false),
        makeRadio('duration', '3', false),
    ];
    const availabilityRadios = [
        makeRadio('availability', '', true),
        makeRadio('availability', 'open', false),
        makeRadio('availability', 'enquire', false),
    ];

    const makeCard = (id, duration, availability) => {
        const readMoreAttrs = new Map();
        const readMore = {
            setAttribute: (name, value) => readMoreAttrs.set(name, value),
            getAttribute: (name) => readMoreAttrs.get(name),
        };
        return {
            hidden: false,
            dataset: { programId: String(id), duration: String(duration), availability },
            querySelector: (selector) => (selector === '[data-program-read-more]' ? readMore : null),
            readMoreHref: () => readMoreAttrs.get('href'),
        };
    };

    const cards = [
        makeCard(10, 2, 'open'),
        makeCard(11, 3, 'open'),
        makeCard(12, 3, 'enquire'),
    ];

    const summary = { textContent: '' };
    const statusRegion = { textContent: '' };
    const emptyItem = { hidden: true };
    const filterClearButton = {
        hidden: true,
        closest: (selector) => (selector === '[data-program-filters]' ? filterForm : null),
        addEventListener: (event, listener) => clearHandlers.set(`toolbar:${event}`, listener),
    };
    const emptyClearButton = {
        hidden: false,
        closest: () => null,
        addEventListener: (event, listener) => clearHandlers.set(`empty:${event}`, listener),
    };
    const modalBackLinkAttrs = new Map();
    const modalBackLink = {
        setAttribute: (name, value) => modalBackLinkAttrs.set(name, value),
    };

    const filterForm = {
        addEventListener: (event, listener) => formHandlers.set(event, listener),
        submit: () => { formSubmitCount += 1; },
        querySelector: (selector) => {
            if (selector === 'input[name="duration"]:checked') {
                return durationRadios.find((r) => r.checked) ?? null;
            }
            if (selector === 'input[name="availability"]:checked') {
                return availabilityRadios.find((r) => r.checked) ?? null;
            }
            if (selector === 'input[name="duration"][value=""]') {
                return durationRadios[0];
            }
            if (selector === 'input[name="availability"][value=""]') {
                return availabilityRadios[0];
            }
            return null;
        },
    };

    const programList = {
        querySelector: (selector) => (selector === '[data-program-empty]' ? emptyItem : null),
        querySelectorAll: (selector) => (selector === '[data-program-card]' ? cards : []),
    };

    const catalog = {
        dataset: {
            catalogComplete: 'true',
            catalogTotal: '3',
            catalogOpenTotal: '2',
            catalogBaseUrl: '/',
        },
        querySelector: (selector) => ({
            '[data-program-filters]': filterForm,
            '[data-program-list]': programList,
            '[data-program-summary]': summary,
            '[data-program-filter-status]': statusRegion,
        }[selector] ?? null),
        querySelectorAll: (selector) => (selector === '[data-program-filter-clear]' ? [filterClearButton, emptyClearButton] : []),
    };

    const documentElement = makeDocumentElement();
    const window = {
        location: { href: 'http://127.0.0.1:8194/#programs', pathname: '/', search: '', hash: '#programs' },
        history: {
            state: null,
            replaceState: (_state, _title, url) => {
                replacedUrls.push(url);
                const parsed = new URL(url, 'http://127.0.0.1:8194');
                window.location.href = parsed.href;
                window.location.search = parsed.search;
                window.location.hash = parsed.hash;
            },
        },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        documentElement,
        startViewTransition: (cb) => {
            viewTransitionCalls += 1;
            cb();
        },
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => (selector === '[data-program-catalog]' ? catalog : null),
        querySelectorAll: (selector) => (selector === '[data-program-modal-back]' ? [modalBackLink] : []),
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URL, URLSearchParams });

    assert.equal(documentElement.classList.contains('has-program-filter-js'), true);

    // 1. Select "Not currently open" (availability=enquire) -> only card 12 visible
    availabilityRadios[0].checked = false;
    availabilityRadios[2].checked = true;
    formHandlers.get('change')({ target: availabilityRadios[2] });

    assert.equal(viewTransitionCalls, 1);
    assert.equal(formSubmitCount, 0);
    assert.deepEqual(cards.map((c) => c.hidden), [true, true, false]);
    assert.equal(emptyItem.hidden, true);
    assert.equal(filterClearButton.hidden, false);
    assert.equal(summary.textContent, 'Showing 1 of 3 programs');
    assert.equal(statusRegion.textContent, 'Showing 1 of 3 programs.');
    assert.equal(replacedUrls.at(-1), '/?availability=enquire#programs');
    assert.equal(cards[2].readMoreHref(), '/?availability=enquire&program=12#programs');
    assert.equal(modalBackLinkAttrs.get('href'), '/?availability=enquire#programs');

    // 2. Also select "2 years" -> 0 matches, empty state appears
    durationRadios[0].checked = false;
    durationRadios[1].checked = true;
    formHandlers.get('change')({ target: durationRadios[1] });

    assert.deepEqual(cards.map((c) => c.hidden), [true, true, true]);
    assert.equal(emptyItem.hidden, false);
    assert.equal(summary.textContent, 'Showing 0 of 3 programs');
    assert.equal(statusRegion.textContent, 'No programs match the selected filters.');
    assert.equal(replacedUrls.at(-1), '/?duration=2&availability=enquire#programs');

    // 3. Click "Clear filters" -> resets both groups without page reload
    let prevented = false;
    clearHandlers.get('empty:click')({ preventDefault: () => { prevented = true; } });

    assert.equal(prevented, true);
    assert.equal(durationRadios[0].checked, true);
    assert.equal(availabilityRadios[0].checked, true);
    assert.deepEqual(cards.map((c) => c.hidden), [false, false, false]);
    assert.equal(emptyItem.hidden, true);
    assert.equal(filterClearButton.hidden, true);
    assert.equal(summary.textContent, '3 programs · 2 accepting applications');
    assert.equal(replacedUrls.at(-1), '/#programs');
});

test('choreographed ambient trinket regeneration morphs shapes calmly in wave order and disables under reduced motion', () => {
    const runScenario = ({ reduced = false } = {}) => {
        let intervalFn = null;
        const timers = [];
        const makeTrinket = (shape) => {
            const classList = makeClassList();
            const styles = new Map();
            const glyph = { innerHTML: `<svg>${shape}</svg>` };
            return {
                dataset: { shape },
                classList,
                styles,
                glyph,
                style: { setProperty: (name, value) => styles.set(name, value) },
                querySelector: (selector) => (selector === '[data-trinket-glyph]' ? glyph : null),
            };
        };

        const trinkets = [makeTrinket('spark'), makeTrinket('ring'), makeTrinket('plus'), makeTrinket('arc')];
        const container = {
            querySelectorAll: (selector) => (selector === '.landing-fg-trinket' ? trinkets : []),
        };
        const window = {
            location: { hash: '', search: '' },
            matchMedia: (query) => ({ matches: query.includes('reduce') ? reduced : false, addEventListener: () => {} }),
            setInterval: (fn) => { intervalFn = fn; return 1; },
            clearInterval: () => { intervalFn = null; },
            setTimeout: (fn) => { timers.push(fn); return timers.length; },
            clearTimeout: () => {},
            addEventListener: () => {},
        };
        const document = {
            readyState: 'loading',
            hidden: false,
            documentElement: makeDocumentElement(),
            addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
            querySelector: (selector) => (selector === '[data-trinkets-fg]' ? container : null),
            querySelectorAll: () => [],
            getElementById: () => null,
        };

        vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

        return {
            hasInterval: () => intervalFn !== null,
            tick: () => {
                intervalFn?.();
                while (timers.length) { timers.shift()(); }
            },
            trinkets,
        };
    };

    const reduced = runScenario({ reduced: true });
    assert.equal(reduced.hasInterval(), false);

    const active = runScenario({ reduced: false });
    assert.equal(active.hasInterval(), true);

    // Wave order alternates left (0) then right (2)
    active.tick();
    assert.equal(active.trinkets[0].dataset.shape, 'star');
    assert.equal(active.trinkets[0].classList.contains('is-morphing'), false);
    assert.ok(active.trinkets[0].styles.has('--fmorph-scale'));

    active.tick();
    assert.equal(active.trinkets[2].dataset.shape, 'arc');
});

test('footer rising trinket stream recycles shape, tone, size, and lane on animationiteration and pauses off-screen', () => {
    const streamHandlers = new Map();
    const streamClasses = makeClassList();
    let observerCallback = null;

    const styles = new Map();
    const trinket = {
        dataset: { shape: 'spark', tone: 'green' },
        innerHTML: '',
        style: { setProperty: (name, value) => styles.set(name, value) },
        closest: (selector) => (selector === '[data-footer-trinket]' ? trinket : null),
    };
    const stream = {
        classList: streamClasses,
        closest: () => null,
        addEventListener: (event, listener) => streamHandlers.set(event, listener),
    };

    const window = {
        location: { hash: '', search: '' },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        IntersectionObserver: class {
            constructor(cb) { observerCallback = cb; }
            observe() {}
        },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        hidden: false,
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => (selector === '[data-footer-trinket-stream]' ? stream : null),
        querySelectorAll: () => [],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    assert.equal(streamClasses.contains('is-paused'), false);
    observerCallback([{ isIntersecting: false }]);
    assert.equal(streamClasses.contains('is-paused'), true);
    observerCallback([{ isIntersecting: true }]);
    assert.equal(streamClasses.contains('is-paused'), false);

    streamHandlers.get('animationiteration')({ target: trinket });
    assert.equal(trinket.dataset.shape, 'star');
    assert.equal(trinket.dataset.tone, 'gold');
    assert.ok(trinket.innerHTML.includes('<svg'));
    assert.ok(styles.has('--fx'));
    assert.ok(styles.has('--fsize'));
    assert.ok(styles.has('--fdrift'));
});

test('hero press-and-hold gravity gathers trinkets, fires fireworks burst on release, springs back home, and ignores buttons or reduced motion', () => {
    const runHeroGravity = ({ reduced = false } = {}) => {
        const heroHandlers = new Map();
        const windowHandlers = new Map();
        const heroClasses = makeClassList();
        const fgClasses = makeClassList();
        const timers = [];
        const frames = [];
        let now = 1000;

        const makeTrinket = (left, top) => {
            const props = new Map();
            return {
                props,
                getBoundingClientRect: () => ({ left, top, width: 20, height: 20 }),
                style: {
                    setProperty: (k, v) => props.set(k, v),
                    removeProperty: (k) => props.delete(k),
                },
                querySelector: () => null,
            };
        };

        const trinketA = makeTrinket(80, 120);
        const trinketB = makeTrinket(920, 480);
        const auroraBlob = makeTrinket(100, 80);
        const ring = { style: { opacity: '0', transform: '' } };
        const spark = { style: { opacity: '0', transform: '' } };
        const fgContainer = {
            classList: fgClasses,
            querySelectorAll: (selector) => (selector === '.landing-fg-trinket' ? [trinketA, trinketB] : []),
        };
        const heroSection = {
            classList: heroClasses,
            addEventListener: (e, fn) => heroHandlers.set(e, fn),
        };

        const window = {
            scrollY: 0,
            innerWidth: 1280,
            innerHeight: 800,
            location: { hash: '', search: '' },
            performance: { now: () => now },
            matchMedia: (query) => ({ matches: query.includes('reduce') ? reduced : false, addEventListener: () => {} }),
            setTimeout: (fn) => { timers.push(fn); return timers.length; },
            clearTimeout: () => { timers.length = 0; },
            requestAnimationFrame: (fn) => { frames.push(fn); return frames.length; },
            cancelAnimationFrame: () => { frames.length = 0; },
            addEventListener: (e, fn) => {
                if (!windowHandlers.has(e)) { windowHandlers.set(e, []); }
                windowHandlers.get(e).push(fn);
            },
        };
        const document = {
            readyState: 'loading',
            hidden: false,
            documentElement: makeDocumentElement(),
            addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
            querySelector: (selector) => ({
                '.hero-section': heroSection,
                '[data-trinkets-fg]': fgContainer,
                '[data-hero-gravity-ring]': ring,
            }[selector] ?? null),
            querySelectorAll: (selector) => ({
                '[data-hero-burst-spark]': [spark],
                '.landing-ambient .tala-ambient-glow, .landing-aurora-blob': [auroraBlob],
            }[selector] ?? []),
            getElementById: () => null,
        };

        vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

        const stepFrames = (count, stepMs = 32) => {
            for (let i = 0; i < count; i += 1) {
                const fn = frames.shift();
                if (!fn) { break; }
                now += stepMs;
                fn(now);
            }
        };

        return {
            heroHandlers,
            windowHandlers,
            heroClasses,
            fgClasses,
            timers,
            trinketA,
            trinketB,
            auroraBlob,
            ring,
            spark,
            stepFrames,
            flushHoldTimer: () => { while (timers.length) { timers.shift()(); } },
            advanceNow: (ms) => { now += ms; },
        };
    };

    // 1. Reduced motion: press-and-hold never engages
    const reducedCtx = runHeroGravity({ reduced: true });
    reducedCtx.heroHandlers.get('pointerdown')({ pointerId: 1, button: 0, clientX: 640, clientY: 360, target: { closest: () => null } });
    assert.equal(reducedCtx.timers.length, 0);

    // 2. Interactive button target inside hero: ignored
    const ctx = runHeroGravity({ reduced: false });
    ctx.heroHandlers.get('pointerdown')({ pointerId: 1, button: 0, clientX: 640, clientY: 360, target: { closest: () => ({}) } });
    assert.equal(ctx.timers.length, 0);

    // 3. Press-and-hold on empty hero space engages gathering, pulls trinkets + aurora glow toward pointer, bursts + sparks on release, and settles home
    ctx.heroHandlers.get('pointerdown')({ pointerId: 2, button: 0, clientX: 640, clientY: 360, target: { closest: () => null } });
    assert.equal(ctx.timers.length, 1);
    ctx.advanceNow(160);
    ctx.flushHoldTimer();
    assert.equal(ctx.heroClasses.contains('is-gravity-holding'), true);
    assert.equal(ctx.fgClasses.contains('is-gravity-active'), true);

    ctx.stepFrames(12, 40);
    const gatheredGx = parseFloat(ctx.trinketA.props.get('--gx'));
    const auroraGx = parseFloat(ctx.auroraBlob.props.get('--gx'));
    const auroraScale = parseFloat(ctx.auroraBlob.props.get('--gscale'));
    assert.ok(Number.isFinite(gatheredGx) && gatheredGx > 40); // pulled rightward from x=80 toward 640
    assert.ok(Number.isFinite(auroraGx) && auroraGx > 25); // aurora glow also pulled toward pointer
    assert.ok(Number.isFinite(auroraScale) && auroraScale < 0.99); // aurora condenses while charging
    assert.ok(parseFloat(ctx.ring.style.opacity) > 0.2);

    // Release -> fireworks burst + mini-sparks + aurora expansion
    ctx.windowHandlers.get('pointerup').forEach((fn) => fn({ pointerId: 2 }));
    assert.equal(ctx.heroClasses.contains('is-gravity-holding'), false);
    ctx.stepFrames(6, 32);
    assert.ok(parseFloat(ctx.spark.style.opacity) > 0);
    assert.ok(parseFloat(ctx.auroraBlob.props.get('--gscale')) > auroraScale);

    // Continue stepping through smooth burst -> gentle glide return -> clean idle reset
    ctx.stepFrames(260, 32);
    assert.equal(ctx.fgClasses.contains('is-gravity-active'), false);
    assert.equal(ctx.trinketA.props.has('--gx'), false);
    assert.equal(ctx.auroraBlob.props.has('--gx'), false);
    assert.equal(ctx.auroraBlob.props.has('--gscale'), false);
    assert.equal(ctx.ring.style.opacity, '0');
});

test('hero deep-hold singularity collapses hero targets, stays suspended on release with rotating quotes and mute toggle, and springs home on release or Escape', () => {
    const heroHandlers = new Map();
    const windowHandlers = new Map();
    const docHandlers = new Map();
    const heroClasses = makeClassList();
    const fgClasses = makeClassList();
    const bodyClasses = makeClassList();
    const voidClasses = makeClassList();
    const stageClasses = makeClassList();
    const quoteClasses = makeClassList();
    const storage = new Map();
    const timers = new Map();
    let nextTimerId = 1;
    const frames = [];
    let now = 2000;
    let releaseFocused = false;

    const makePullElement = (left, top, width = 200, height = 60) => {
        const props = new Map();
        const classList = makeClassList();
        return {
            props,
            classList,
            getBoundingClientRect: () => ({ left, top, width, height }),
            style: {
                opacity: '1',
                setProperty: (k, v) => props.set(k, v),
                removeProperty: (k) => props.delete(k),
            },
            querySelector: () => null,
        };
    };

    const trinket = makePullElement(90, 140, 20, 20);
    const aurora = makePullElement(120, 100, 120, 120);
    const crestTarget = makePullElement(540, 100, 200, 200);
    const headlineTarget = makePullElement(440, 320, 400, 90);
    const ringProps = new Map();
    const ring = {
        style: {
            opacity: '0',
            transform: '',
            setProperty: (k, v) => ringProps.set(k, v),
        },
    };
    const arc = { style: { strokeDashoffset: '339.292' } };
    const core = { style: { opacity: '0' } };
    const voidProps = new Map();
    const voidEl = {
        classList: voidClasses,
        offsetWidth: 0,
        style: {
            opacity: '0',
            setProperty: (k, v) => voidProps.set(k, v),
        },
        addEventListener: (e, fn) => voidEl.handlers.set(e, fn),
        handlers: new Map(),
    };
    const spark = { style: { opacity: '0', transform: '' } };
    const quoteEl = { textContent: '', classList: quoteClasses };
    const authorEl = { textContent: '' };
    const counterEl = { textContent: '' };
    const soundLabelEl = { textContent: 'Sound on' };
    const buttonHandlers = new Map();
    const soundAttrs = new Map([['aria-pressed', 'true']]);
    const releaseBtn = {
        focus: () => { releaseFocused = true; },
        addEventListener: (e, fn) => buttonHandlers.set(`release:${e}`, fn),
    };
    const nextBtn = {
        addEventListener: (e, fn) => buttonHandlers.set(`next:${e}`, fn),
    };
    const soundBtn = {
        setAttribute: (k, v) => soundAttrs.set(k, v),
        getAttribute: (k) => soundAttrs.get(k),
        addEventListener: (e, fn) => buttonHandlers.set(`sound:${e}`, fn),
    };
    const flashProps = new Map();
    const flashClasses = makeClassList();
    const flashEl = {
        classList: flashClasses,
        offsetWidth: 0,
        style: { setProperty: (k, v) => flashProps.set(k, v) },
    };
    const shockwaveProps = new Map();
    const shockwaveClasses = makeClassList();
    const shockwaveEl = {
        classList: shockwaveClasses,
        offsetWidth: 0,
        style: { setProperty: (k, v) => shockwaveProps.set(k, v) },
    };
    const controlsEl = { contains: (node) => node === releaseBtn || node === nextBtn || node === soundBtn };
    const stageEl = {
        hidden: true,
        classList: stageClasses,
        addEventListener: (e, fn) => buttonHandlers.set(`stage:${e}`, fn),
    };
    const ambientStageEl = { classList: makeClassList() };
    const fgContainer = {
        classList: fgClasses,
        querySelectorAll: (selector) => (selector === '.landing-fg-trinket' ? [trinket] : []),
    };
    const heroSection = {
        offsetWidth: 1280,
        classList: heroClasses,
        addEventListener: (e, fn) => heroHandlers.set(e, fn),
    };

    const window = {
        scrollY: 0,
        innerWidth: 1280,
        innerHeight: 800,
        location: { hash: '', search: '', protocol: 'file:' },
        localStorage: {
            getItem: (k) => storage.get(k) ?? null,
            setItem: (k, v) => storage.set(k, String(v)),
        },
        performance: { now: () => now },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        setTimeout: (fn) => {
            const id = nextTimerId;
            nextTimerId += 1;
            timers.set(id, fn);
            return id;
        },
        clearTimeout: (id) => { timers.delete(id); },
        requestAnimationFrame: (fn) => { frames.push(fn); return frames.length; },
        cancelAnimationFrame: () => { frames.length = 0; },
        addEventListener: (e, fn) => {
            if (!windowHandlers.has(e)) { windowHandlers.set(e, []); }
            windowHandlers.get(e).push(fn);
        },
    };
    const document = {
        readyState: 'loading',
        hidden: false,
        body: { classList: bodyClasses },
        documentElement: makeDocumentElement(),
        addEventListener: (event, listener) => {
            if (event === 'DOMContentLoaded') {
                listener();
                return;
            }
            if (!docHandlers.has(event)) { docHandlers.set(event, []); }
            docHandlers.get(event).push(listener);
        },
        querySelector: (selector) => ({
            '.hero-section': heroSection,
            '.landing-ambient-stage': ambientStageEl,
            '[data-trinkets-fg]': fgContainer,
            '[data-hero-gravity-ring]': ring,
            '[data-hero-singularity-arc]': arc,
            '[data-hero-singularity-core]': core,
            '[data-hero-singularity-void]': voidEl,
            '[data-hero-singularity-flash]': flashEl,
            '[data-hero-singularity-shockwave]': shockwaveEl,
            '[data-hero-singularity-stage]': stageEl,
            '[data-hero-singularity-controls]': controlsEl,
            '[data-singularity-quote]': quoteEl,
            '[data-singularity-author]': authorEl,
            '[data-singularity-counter]': counterEl,
            '[data-singularity-release]': releaseBtn,
            '[data-singularity-next]': nextBtn,
            '[data-singularity-sound]': soundBtn,
            '[data-singularity-sound-label]': soundLabelEl,
        }[selector] ?? null),
        querySelectorAll: (selector) => ({
            '[data-hero-burst-spark]': [spark],
            '[data-singularity-target]': [crestTarget, headlineTarget],
            '.landing-ambient .tala-ambient-glow, .landing-aurora-blob': [aurora],
        }[selector] ?? []),
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    const stepFrames = (count, stepMs = 40) => {
        for (let i = 0; i < count; i += 1) {
            const fn = frames.shift();
            if (!fn) { break; }
            now += stepMs;
            fn(now);
        }
    };

    const flushTimers = () => {
        while (timers.size > 0) {
            const [id, fn] = timers.entries().next().value;
            timers.delete(id);
            fn();
        }
    };

    // Start holding at pointer (300, 400)
    heroHandlers.get('pointerdown')({ pointerId: 9, button: 0, clientX: 300, clientY: 400, target: { closest: () => null } });
    now += 160;
    flushTimers();

    // Mid deep-pull (~2100ms elapsed since engageAt): targets actively bend/pull inward with no premature backdrop bleed-in
    stepFrames(52, 40);
    assert.equal(crestTarget.classList.contains('is-singularity-active'), true);
    assert.ok(parseFloat(crestTarget.props.get('--sgscale')) < 0.85);
    assert.ok(parseFloat(arc.style.strokeDashoffset) < 339.292);
    assert.equal(voidEl.style.opacity, '0');
    assert.equal(stageEl.hidden, true);

    // Continue past 2850ms (~3.0s total) -> Big Bang ignition explosion locks suspended singularity
    stepFrames(24, 40);
    assert.equal(stageEl.hidden, false);
    assert.equal(stageClasses.contains('is-visible'), true);
    assert.equal(bodyClasses.contains('is-singularity-suspended'), true);
    assert.equal(voidClasses.contains('is-active'), true);
    assert.equal(voidClasses.contains('is-igniting'), true);
    assert.equal(shockwaveClasses.contains('is-firing'), true);
    assert.equal(shockwaveClasses.contains('is-ignition'), true);
    assert.equal(flashClasses.contains('is-firing'), true);
    assert.equal(flashClasses.contains('is-ignition'), true);
    assert.equal(releaseFocused, true);
    assert.match(quoteEl.textContent, /Nothing in life is to be feared/);
    assert.equal(authorEl.textContent, '— Marie Curie');
    assert.equal(counterEl.textContent, '1 / 7');

    // Releasing pointer does NOT auto-release suspended singularity
    windowHandlers.get('pointerup').forEach((fn) => fn({ pointerId: 9 }));
    assert.equal(stageEl.hidden, false);
    assert.equal(stageClasses.contains('is-visible'), true);

    // Cycle to next quote
    buttonHandlers.get('next:click')();
    flushTimers();
    assert.match(quoteEl.textContent, /All human beings by nature desire to know/);
    assert.equal(authorEl.textContent, '— Aristotle');
    assert.equal(counterEl.textContent, '2 / 7');

    // Toggle sound mute -> persists to localStorage
    buttonHandlers.get('sound:click')();
    assert.equal(soundAttrs.get('aria-pressed'), 'false');
    assert.equal(soundLabelEl.textContent, 'Muted');
    assert.equal(storage.get('tala-landing-sound'), 'muted');

    // Click anywhere in open space after 320ms grace window -> Supernova release shockwave + flash + zero-jitter CSS blur-in return + afterglow
    now += 400;
    buttonHandlers.get('stage:click')({ target: stageEl, clientX: 520, clientY: 310 });
    assert.equal(stageEl.hidden, true);
    assert.equal(bodyClasses.contains('is-singularity-suspended'), false);
    assert.equal(voidClasses.contains('is-igniting'), false);
    assert.equal(shockwaveClasses.contains('is-firing'), true);
    assert.equal(shockwaveClasses.contains('is-ignition'), false);
    assert.equal(flashClasses.contains('is-firing'), true);
    assert.equal(flashClasses.contains('is-ignition'), false);
    assert.equal(heroClasses.contains('is-singularity-afterglow'), true);
    assert.equal(ambientStageEl.classList.contains('is-singularity-afterglow'), true);
    assert.equal(crestTarget.classList.contains('is-singularity-active'), false);
    assert.equal(crestTarget.classList.contains('is-singularity-pre-return'), true);
    assert.equal(crestTarget.props.has('--sg-delay'), true);

    stepFrames(2, 16);
    assert.equal(crestTarget.classList.contains('is-singularity-pre-return'), false);
    assert.equal(crestTarget.classList.contains('is-singularity-returning'), true);

    stepFrames(6, 32);
    assert.ok(parseFloat(spark.style.opacity) > 0);
    stepFrames(260, 32);
    flushTimers();
    assert.equal(crestTarget.classList.contains('is-singularity-active'), false);
    assert.equal(crestTarget.classList.contains('is-singularity-returning'), false);
    assert.equal(crestTarget.props.has('--sg-delay'), false);
    assert.equal(crestTarget.props.has('--sgx'), false);
    assert.equal(headlineTarget.props.has('--sgscale'), false);
    assert.equal(heroClasses.contains('is-singularity-afterglow'), false);
    assert.equal(ambientStageEl.classList.contains('is-singularity-afterglow'), false);
    assert.equal(voidClasses.contains('is-igniting'), false);
    assert.equal(shockwaveClasses.contains('is-firing'), false);
    assert.equal(shockwaveClasses.contains('is-ignition'), false);
    assert.equal(flashClasses.contains('is-firing'), false);
    assert.equal(flashClasses.contains('is-ignition'), false);
    assert.equal(voidEl.style.opacity, '0');

    // Trigger again and verify Escape dismisses cleanly
    heroHandlers.get('pointerdown')({ pointerId: 10, button: 0, clientX: 640, clientY: 360, target: { closest: () => null } });
    now += 160;
    flushTimers();
    stepFrames(76, 40);
    assert.equal(stageEl.hidden, false);
    assert.equal(counterEl.textContent, '3 / 7');

    let escaped = false;
    docHandlers.get('keydown').forEach((fn) => fn({ key: 'Escape', preventDefault: () => { escaped = true; } }));
    assert.equal(escaped, true);
    assert.equal(stageEl.hidden, true);
});

test('landing theme honors Filament localStorage theme preference, storage sync, and system fallback', () => {
    let colorSchemeListener = null;
    const windowHandlers = new Map();
    const storage = new Map([['theme', 'dark']]);
    const timers = new Map();
    let nextTimerId = 1;
    const documentElement = makeDocumentElement();

    const window = {
        location: { hash: '', search: '' },
        localStorage: {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, String(value)),
        },
        matchMedia: (query) => ({
            matches: false,
            addEventListener: (_event, listener) => {
                if (query.includes('prefers-color-scheme')) {
                    colorSchemeListener = listener;
                }
            },
        }),
        setTimeout: (fn) => {
            const id = nextTimerId;
            nextTimerId += 1;
            timers.set(id, fn);
            return id;
        },
        clearTimeout: (id) => { timers.delete(id); },
        addEventListener: (event, fn) => {
            if (!windowHandlers.has(event)) { windowHandlers.set(event, []); }
            windowHandlers.get(event).push(fn);
        },
    };
    const document = {
        readyState: 'loading',
        documentElement,
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: () => null,
        querySelectorAll: () => [],
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    // Explicit Filament 'dark' in localStorage overrides light OS preference
    assert.equal(documentElement.getAttribute('data-bs-theme'), 'dark');
    assert.equal(documentElement.classList.contains('dark'), true);
    assert.equal(documentElement.style.colorScheme, 'dark');

    // OS change does not override explicit stored theme
    colorSchemeListener({ matches: false });
    assert.equal(documentElement.getAttribute('data-bs-theme'), 'dark');
    assert.equal(documentElement.classList.contains('dark'), true);

    // Cross-tab storage event switching to 'light' triggers smooth transition
    storage.set('theme', 'light');
    windowHandlers.get('storage').forEach((fn) => fn({ key: 'theme' }));
    assert.equal(documentElement.classList.contains('is-theme-transitioning'), true);
    assert.equal(documentElement.getAttribute('data-bs-theme'), 'light');
    assert.equal(documentElement.classList.contains('dark'), false);
    assert.equal(documentElement.style.colorScheme, 'light');
    timers.forEach((fn) => fn());
    timers.clear();
    assert.equal(documentElement.classList.contains('is-theme-transitioning'), false);

    // Switching back to 'system' restores OS fallback on subsequent OS theme change
    storage.set('theme', 'system');
    windowHandlers.get('storage').forEach((fn) => fn({ key: 'theme' }));
    assert.equal(documentElement.getAttribute('data-bs-theme'), 'light');
    colorSchemeListener({ matches: true });
    assert.equal(documentElement.getAttribute('data-bs-theme'), 'dark');
    assert.equal(documentElement.classList.contains('dark'), true);
    assert.equal(documentElement.style.colorScheme, 'dark');
});

test('hero crest 3D tilt, 5-tap coin spin, and Established 2017 tenure toggle behave cleanly', () => {
    const timers = new Map();
    let nextTimerId = 1;
    let now = 500;

    const makeInteractiveEl = (rect = { left: 100, top: 100, width: 120, height: 120 }) => {
        const props = new Map();
        const attrs = new Map();
        const handlers = new Map();
        const classList = makeClassList();
        const children = [];
        const node = {
            props,
            attrs,
            handlers,
            classList,
            children,
            hidden: false,
            offsetWidth: 0,
            textContent: '',
            innerHTML: '',
            dataset: {},
            getBoundingClientRect: () => rect,
            setAttribute: (k, v) => attrs.set(k, v),
            getAttribute: (k) => attrs.get(k),
            addEventListener: (e, fn) => handlers.set(e, fn),
            appendChild: (child) => {
                children.push(child);
                child.remove = () => {
                    const idx = children.indexOf(child);
                    if (idx >= 0) { children.splice(idx, 1); }
                };
            },
            removeChild: (child) => {
                const idx = children.indexOf(child);
                if (idx >= 0) { children.splice(idx, 1); }
            },
            style: {
                setProperty: (k, v) => props.set(k, v),
                removeProperty: (k) => props.delete(k),
            },
        };
        return node;
    };

    const crestWrap = makeInteractiveEl({ left: 500, top: 120, width: 120, height: 120 });
    const crestImg = makeInteractiveEl({ left: 500, top: 120, width: 120, height: 120 });
    const crestWhisper = makeInteractiveEl();
    crestWhisper.hidden = true;

    const estFact = makeInteractiveEl({ left: 400, top: 420, width: 140, height: 48 });
    estFact.dataset.estYear = '2017';
    const estValue = makeInteractiveEl();
    estValue.textContent = '2017';
    estFact.querySelector = (sel) => (sel === '[data-hero-est-value]' ? estValue : null);

    const window = {
        location: { hash: '', search: '', protocol: 'file:' },
        performance: { now: () => now },
        matchMedia: (query) => ({
            matches: query.includes('hover: hover') || query.includes('no-preference'),
            addEventListener: () => {},
        }),
        setTimeout: (fn) => {
            const id = nextTimerId;
            nextTimerId += 1;
            timers.set(id, fn);
            return id;
        },
        clearTimeout: (id) => { timers.delete(id); },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement(),
        createElement: () => makeInteractiveEl(),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => ({
            '[data-hero-crest-wrap]': crestWrap,
            '[data-hero-crest]': crestImg,
            '[data-hero-crest-whisper]': crestWhisper,
            '[data-hero-est-fact]': estFact,
            '[data-hero-est-value]': estValue,
        }[selector] ?? null),
        querySelectorAll: () => [],
        getElementById: () => null,
    };

    const flushTimers = () => {
        while (timers.size > 0) {
            const [id, fn] = timers.entries().next().value;
            timers.delete(id);
            fn();
        }
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    // 3D tilt updates CSS custom properties and resets on leave
    crestWrap.handlers.get('pointermove')({ clientX: 605, clientY: 135 });
    assert.equal(crestImg.classList.contains('is-tilting'), true);
    assert.notEqual(crestImg.props.get('--crest-ry'), '0deg');
    crestWrap.handlers.get('pointerleave')();
    assert.equal(crestImg.classList.contains('is-tilting'), false);
    assert.equal(crestImg.props.get('--crest-ry'), '0deg');

    // 5 rapid clicks trigger coin spin, spark bursts, and Est. 2017 whisper
    for (let i = 0; i < 5; i += 1) {
        now += 150;
        crestImg.handlers.get('click')();
    }
    assert.equal(crestImg.classList.contains('is-spinning'), true);
    assert.equal(crestWhisper.hidden, false);
    assert.equal(crestWhisper.textContent, 'Est. 2017 · San Pedro, Laguna');
    assert.equal(crestWrap.children.length, 8);
    flushTimers();
    assert.equal(crestImg.classList.contains('is-spinning'), false);
    assert.equal(crestWhisper.hidden, true);
    assert.equal(crestWrap.children.length, 0);

    // Established 2017 fact toggles between year and computed tenure
    const expectedYears = Math.max(1, new Date().getFullYear() - 2017);
    const expectedTenure = `${expectedYears} ${expectedYears === 1 ? 'year' : 'years'}`;
    estFact.handlers.get('click')();
    flushTimers();
    assert.equal(estValue.textContent, expectedTenure);
    estFact.handlers.get('click')();
    flushTimers();
    assert.equal(estValue.textContent, '2017');
});

test('footer spam surge shoots glowing trinkets, detonates mid-air explosions, and shockwaves footer elements cleanly', () => {
    const timers = new Map();
    let nextTimerId = 1;
    let now = 1000;

    const makeMockNode = (rect = { left: 0, top: 0, width: 24, height: 24 }) => {
        const props = new Map();
        const attrs = new Map();
        const handlers = new Map();
        const classList = makeClassList();
        const children = [];
        return {
            props,
            attrs,
            handlers,
            classList,
            children,
            hidden: false,
            offsetWidth: 0,
            textContent: '',
            innerHTML: '',
            dataset: {},
            getBoundingClientRect: () => rect,
            setAttribute: (k, v) => attrs.set(k, v),
            getAttribute: (k) => attrs.get(k),
            addEventListener: (e, fn) => handlers.set(e, fn),
            closest: () => null,
            appendChild: (child) => {
                children.push(child);
                child.remove = () => {
                    const idx = children.indexOf(child);
                    if (idx >= 0) { children.splice(idx, 1); }
                };
            },
            removeChild: (child) => {
                const idx = children.indexOf(child);
                if (idx >= 0) { children.splice(idx, 1); }
            },
            style: {
                setProperty: (k, v) => props.set(k, v),
                removeProperty: (k) => props.delete(k),
            },
        };
    };

    const footerShell = makeMockNode({ left: 0, top: 0, width: 1000, height: 480 });
    const footerFxLayer = makeMockNode();
    const nearbyTrinkets = [
        makeMockNode({ left: 240, top: 220, width: 18, height: 18 }),
        makeMockNode({ left: 500, top: 220, width: 18, height: 18 }),
        makeMockNode({ left: 760, top: 220, width: 18, height: 18 }),
    ];
    footerShell.querySelectorAll = (sel) => (sel.includes('[data-footer-trinket]') ? nearbyTrinkets : []);
    const shockTargetA = makeMockNode({ left: 80, top: 60, width: 320, height: 80 });
    const shockTargetB = makeMockNode({ left: 100, top: 360, width: 800, height: 90 });

    const window = {
        location: { hash: '', search: '', protocol: 'file:' },
        performance: { now: () => now },
        matchMedia: (query) => ({
            matches: query.includes('hover: hover') || query.includes('no-preference'),
            addEventListener: () => {},
        }),
        setTimeout: (fn, delay = 0) => {
            const id = nextTimerId;
            nextTimerId += 1;
            timers.set(id, { fn, delay });
            return id;
        },
        clearTimeout: (id) => { timers.delete(id); },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        documentElement: makeDocumentElement(),
        createElement: () => makeMockNode(),
        addEventListener: (event, listener) => { if (event === 'DOMContentLoaded') { listener(); } },
        querySelector: (selector) => ({
            '.footer-shell': footerShell,
            '[data-footer-fx-layer]': footerFxLayer,
        }[selector] ?? null),
        querySelectorAll: (selector) => ({
            '[data-footer-shock-target]': [shockTargetA, shockTargetB],
        }[selector] ?? []),
        getElementById: () => null,
    };

    const runTimerWave = (maxDelay = Infinity) => {
        const snapshot = [...timers.entries()].filter(([, entry]) => entry.delay <= maxDelay);
        snapshot.forEach(([id, entry]) => {
            timers.delete(id);
            entry.fn();
        });
    };

    const flushTimers = () => {
        while (timers.size > 0) {
            const [id, entry] = timers.entries().next().value;
            timers.delete(id);
            entry.fn();
        }
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

    // Clicking a link/button inside the footer is ignored cleanly
    footerShell.handlers.get('click')({ clientX: 120, clientY: 80, target: { closest: () => ({}) } });
    assert.equal(footerFxLayer.children.length, 0);

    // 1st click spawns additional bottom-to-top rising trinkets in brand tones and heats up Servitech aura without explosion yet
    footerShell.handlers.get('click')({ clientX: 480, clientY: 280, target: { closest: () => null } });
    assert.equal(footerFxLayer.children.length, 3);
    assert.equal(footerFxLayer.children.every((n) => n.className === 'footer-shot-trinket'), true);
    assert.equal(footerFxLayer.children.every((n) => ['green', 'gold', 'crimson'].includes(n.dataset.tone)), true);
    assert.equal(footerShell.classList.contains('is-surging'), true);
    assert.ok(parseFloat(footerShell.props.get('--footer-heat')) > 0);
    assert.equal(shockTargetA.classList.contains('is-shocked'), false);

    // Spam clicks 2..6: clicks 3 & 4 hit the concurrent explosion cap (2), clicks 5 & 6 MUST NOT spawn extra exploders
    for (let click = 2; click <= 6; click += 1) {
        now += 110;
        footerShell.handlers.get('click')({ clientX: 480 + click * 5, clientY: 270, target: { closest: () => null } });
    }

    assert.equal(footerShell.props.get('--footer-heat'), '1.00');
    const armedExploders = footerFxLayer.children.filter((n) => n.className === 'footer-shot-trinket is-exploder');
    assert.equal(armedExploders.length, 2);

    // Advance mid-air detonation timer (<= 700ms) -> Hero-style flash glow + sparks + toned shockwave ring + blasted trinkets & element ripple
    runTimerWave(700);
    assert.equal(footerShell.classList.contains('is-exploding'), true);
    assert.ok(footerFxLayer.children.some((n) => n.className === 'footer-explosion-flash' && ['green', 'gold', 'crimson'].includes(n.dataset.tone)));
    const sparks = footerFxLayer.children.filter((n) => n.className === 'footer-explosion-spark');
    assert.ok(sparks.length >= 12);
    assert.equal(sparks.every((n) => ['green', 'gold', 'crimson'].includes(n.dataset.tone)), true);
    assert.equal(sparks.every((n) => n.innerHTML.length > 0 && n.props.has('--ex-size')), true);
    assert.ok(footerFxLayer.children.some((n) => n.className === 'footer-shockwave-ring' && ['green', 'gold', 'crimson'].includes(n.dataset.tone)));
    assert.ok(nearbyTrinkets.some((n) => n.classList.contains('is-blasted') && n.props.has('--fpush-x')));
    assert.equal(shockTargetA.classList.contains('is-shocked'), true);
    assert.equal(shockTargetB.classList.contains('is-shocked'), true);
    assert.equal(shockTargetA.props.get('--fshock-scale'), '1.012');

    // While active explosion animations are still running (< 1150ms), another spam click STILL spawns 0 new exploders
    const explodersBeforeMidClick = footerFxLayer.children.filter((n) => n.className === 'footer-shot-trinket is-exploder').length;
    now += 100;
    footerShell.handlers.get('click')({ clientX: 520, clientY: 260, target: { closest: () => null } });
    const explodersAfterMidClick = footerFxLayer.children.filter((n) => n.className === 'footer-shot-trinket is-exploder').length;
    assert.equal(explodersAfterMidClick, explodersBeforeMidClick);

    flushTimers();
    assert.equal(footerFxLayer.children.length, 0);
    assert.equal(footerShell.classList.contains('is-surging'), false);
    assert.equal(footerShell.classList.contains('is-exploding'), false);
    assert.equal(footerShell.props.get('--footer-heat'), '0');
    assert.equal(nearbyTrinkets.some((n) => n.classList.contains('is-blasted')), false);
    assert.equal(shockTargetA.classList.contains('is-shocked'), false);
    assert.equal(shockTargetB.classList.contains('is-shocked'), false);
    assert.equal(shockTargetA.props.get('--fshock-x'), '0px');
    assert.equal(shockTargetA.props.get('--fshock-scale'), '1');

    // Once all explosion animations finish, a fresh 3-click spam burst can arm an exploder again
    now += 2000;
    for (let click = 1; click <= 3; click += 1) {
        now += 100;
        footerShell.handlers.get('click')({ clientX: 460, clientY: 270, target: { closest: () => null } });
    }
    assert.equal(footerFxLayer.children.filter((n) => n.className === 'footer-shot-trinket is-exploder').length, 1);
    flushTimers();
});

test('global typed secret "tala" launches grandiose bottom-to-top shooting-star wave outside inputs and respects reduced motion', () => {
    const runScenario = ({ reduced = false, insideInput = false } = {}) => {
        const docHandlers = new Map();
        const timers = new Map();
        let nextTimerId = 1;
        const squadronChildren = [];
        const squadronLayer = {
            offsetWidth: 0,
            classList: makeClassList(),
            appendChild: (child) => {
                squadronChildren.push(child);
                child.remove = () => {
                    const idx = squadronChildren.indexOf(child);
                    if (idx >= 0) { squadronChildren.splice(idx, 1); }
                };
            },
        };
        const squadronWhisper = {
            hidden: true,
            textContent: '',
            classList: makeClassList(),
        };
        const makeTargetNode = (rect) => {
            const props = new Map();
            return {
                props,
                classList: makeClassList(),
                getBoundingClientRect: () => rect,
                style: {
                    setProperty: (k, v) => props.set(k, v),
                    removeProperty: (k) => props.delete(k),
                },
            };
        };
        const fgTrinket = makeTargetNode({ left: 680, top: 640, width: 22, height: 22 });
        const heroTarget = makeTargetNode({ left: 480, top: 220, width: 480, height: 120 });
        const midCard = makeTargetNode({ left: 220, top: 640, width: 420, height: 180 });
        const offscreenCard = makeTargetNode({ left: 220, top: 1500, width: 420, height: 180 });

        const window = {
            innerWidth: 1440,
            innerHeight: 900,
            location: { hash: '', search: '', protocol: 'file:' },
            performance: { now: () => 5000 },
            matchMedia: (query) => ({
                matches: query.includes('reduce') ? reduced : false,
                addEventListener: () => {},
            }),
            setTimeout: (fn) => {
                const id = nextTimerId;
                nextTimerId += 1;
                timers.set(id, fn);
                return id;
            },
            clearTimeout: (id) => { timers.delete(id); },
            addEventListener: () => {},
        };
        const document = {
            readyState: 'loading',
            body: { classList: makeClassList() },
            documentElement: makeDocumentElement(),
            createElement: () => {
                const props = new Map();
                return {
                    className: '',
                    dataset: {},
                    innerHTML: '',
                    props,
                    setAttribute: () => {},
                    style: { setProperty: (k, v) => props.set(k, v) },
                };
            },
            addEventListener: (event, listener) => {
                if (event === 'DOMContentLoaded') { listener(); return; }
                if (!docHandlers.has(event)) { docHandlers.set(event, []); }
                docHandlers.get(event).push(listener);
            },
            querySelector: (selector) => ({
                '[data-tala-squadron-layer]': squadronLayer,
                '[data-tala-squadron-whisper]': squadronWhisper,
            }[selector] ?? null),
            querySelectorAll: (selector) => {
                if (selector === '.landing-fg-trinket') {
                    return [fgTrinket];
                }
                if (selector.includes('.bento-card')) {
                    return [heroTarget, midCard, offscreenCard];
                }
                return [];
            },
            getElementById: () => null,
        };

        vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams });

        const target = { closest: () => (insideInput ? {} : null) };
        for (const ch of ['t', 'a', 'l', 'a']) {
            docHandlers.get('keydown').forEach((fn) => fn({ key: ch, target }));
        }

        if (reduced || insideInput) {
            assert.equal(squadronChildren.length, 0);
            assert.equal(squadronLayer.classList.contains('is-active'), false);
            assert.equal(squadronWhisper.hidden, true);
            assert.equal(fgTrinket.classList.contains('is-squadron-blasted'), false);
            assert.equal(heroTarget.classList.contains('is-squadron-shocked'), false);
            assert.equal(midCard.classList.contains('is-squadron-shocked'), false);
            return;
        }

        assert.equal(squadronLayer.classList.contains('is-active'), true);
        assert.equal(squadronChildren.filter((node) => node.className === 'tala-squadron-flash').length, 1);
        assert.equal(squadronChildren.filter((node) => node.className === 'tala-squadron-shock-ring').length, 1);
        const sparks = squadronChildren.filter((node) => node.className === 'tala-squadron-spark');
        assert.equal(sparks.length, 18);
        assert.equal(sparks.every((node) => node.innerHTML.length > 0 && node.props.has('--ex-size')), true);

        const stars = squadronChildren.filter((node) => node.className === 'tala-squadron-item');
        assert.equal(stars.length, 32);
        assert.equal(stars.every((node) => parseInt(node.props.get('--sq-dur'), 10) <= 1500 && node.props.has('--sq-tilt')), true);
        assert.ok(new Set(stars.map((node) => node.props.get('--sq-size'))).size >= 5);
        assert.ok(stars.some((node) => node.dataset.kind === 'plane'));
        assert.ok(stars.some((node) => node.dataset.kind === 'star'));
        assert.equal(fgTrinket.classList.contains('is-squadron-blasted'), true);
        assert.ok(fgTrinket.props.has('--gx'));
        assert.equal(heroTarget.classList.contains('is-squadron-shocked'), true);
        assert.equal(midCard.classList.contains('is-squadron-shocked'), true);
        assert.equal(offscreenCard.classList.contains('is-squadron-shocked'), false);
        assert.ok(parseInt(midCard.props.get('--sq-shock-delay'), 10) < parseInt(heroTarget.props.get('--sq-shock-delay'), 10));
        assert.ok(parseFloat(heroTarget.props.get('--sq-shock-scale')) > 1.01);
        assert.equal(squadronWhisper.hidden, false);
        assert.equal(squadronWhisper.textContent, 'TALA · Shooting stars in flight');

        while (timers.size > 0) {
            const [id, fn] = timers.entries().next().value;
            timers.delete(id);
            fn();
        }
        assert.equal(squadronChildren.length, 0);
        assert.equal(squadronLayer.classList.contains('is-active'), false);
        assert.equal(squadronWhisper.hidden, true);
        assert.equal(fgTrinket.classList.contains('is-squadron-blasted'), false);
        assert.equal(fgTrinket.classList.contains('is-squadron-blast-settling'), false);
        assert.equal(fgTrinket.props.has('--gx'), false);
        assert.equal(heroTarget.classList.contains('is-squadron-shocked'), false);
        assert.equal(heroTarget.classList.contains('is-squadron-shock-settling'), false);
        assert.equal(midCard.classList.contains('is-squadron-shocked'), false);
        assert.equal(midCard.classList.contains('is-squadron-shock-settling'), false);
        assert.equal(heroTarget.props.has('--sq-shock-scale'), false);
    };

    runScenario({ reduced: false, insideInput: false });
    runScenario({ reduced: false, insideInput: true });
    runScenario({ reduced: true, insideInput: false });
});

test('DevTools console scavenger hunt guides through all 5 Easter eggs one by one, ignores repeats, and congratulates on 5/5', () => {
    const storage = new Map();
    const logs = [];
    const docHandlers = new Map();
    const heroHandlers = new Map();
    const timers = new Map();
    const frames = [];
    let nextTimerId = 1;
    let now = 1000;

    const makeMockNode = (rect = { left: 100, top: 100, width: 120, height: 120 }) => {
        const props = new Map();
        const attrs = new Map();
        const handlers = new Map();
        const classList = makeClassList();
        const children = [];
        return {
            props,
            attrs,
            handlers,
            classList,
            children,
            hidden: false,
            offsetWidth: 0,
            textContent: '',
            innerHTML: '',
            dataset: {},
            getBoundingClientRect: () => rect,
            setAttribute: (k, v) => attrs.set(k, v),
            getAttribute: (k) => attrs.get(k),
            addEventListener: (e, fn) => handlers.set(e, fn),
            closest: () => null,
            contains: () => false,
            appendChild: (child) => {
                children.push(child);
                child.remove = () => {
                    const idx = children.indexOf(child);
                    if (idx >= 0) { children.splice(idx, 1); }
                };
            },
            removeChild: (child) => {
                const idx = children.indexOf(child);
                if (idx >= 0) { children.splice(idx, 1); }
            },
            style: {
                setProperty: (k, v) => props.set(k, v),
                removeProperty: (k) => props.delete(k),
            },
        };
    };

    const crestWrap = makeMockNode({ left: 500, top: 120, width: 120, height: 120 });
    const crestImg = makeMockNode({ left: 500, top: 120, width: 120, height: 120 });
    const estFact = makeMockNode({ left: 400, top: 420, width: 140, height: 48 });
    estFact.dataset.estYear = '2017';
    const estValue = makeMockNode();
    estValue.textContent = '2017';
    estFact.querySelector = (sel) => (sel === '[data-hero-est-value]' ? estValue : null);
    const footerShell = makeMockNode({ left: 0, top: 0, width: 1000, height: 480 });
    footerShell.querySelectorAll = () => [];
    const footerFxLayer = makeMockNode();
    const squadronLayer = makeMockNode();
    const gravityAurora = makeMockNode({ left: 100, top: 100, width: 200, height: 200 });
    const heroSection = {
        offsetWidth: 1280,
        classList: makeClassList(),
        addEventListener: (e, fn) => heroHandlers.set(e, fn),
    };
    const bodyClasses = makeClassList();

    const window = {
        scrollY: 0,
        innerWidth: 1280,
        innerHeight: 800,
        location: { hash: '', search: '', protocol: 'http:' },
        localStorage: {
            getItem: (k) => storage.get(k) ?? null,
            setItem: (k, v) => storage.set(k, String(v)),
        },
        performance: { now: () => now },
        matchMedia: (query) => ({
            matches: query.includes('no-preference'),
            addEventListener: () => {},
        }),
        setTimeout: (fn, delay = 0) => {
            const id = nextTimerId;
            nextTimerId += 1;
            timers.set(id, { fn, delay });
            return id;
        },
        clearTimeout: (id) => { timers.delete(id); },
        requestAnimationFrame: (fn) => { frames.push(fn); return frames.length; },
        cancelAnimationFrame: () => { frames.length = 0; },
        addEventListener: () => {},
    };
    const document = {
        readyState: 'loading',
        hidden: false,
        body: { classList: bodyClasses },
        documentElement: makeDocumentElement(),
        createElement: () => makeMockNode(),
        addEventListener: (event, listener) => {
            if (event === 'DOMContentLoaded') { listener(); return; }
            if (!docHandlers.has(event)) { docHandlers.set(event, []); }
            docHandlers.get(event).push(listener);
        },
        querySelector: (selector) => ({
            '.hero-section': heroSection,
            '[data-hero-crest-wrap]': crestWrap,
            '[data-hero-crest]': crestImg,
            '[data-hero-est-fact]': estFact,
            '[data-hero-est-value]': estValue,
            '.footer-shell': footerShell,
            '[data-footer-fx-layer]': footerFxLayer,
            '[data-tala-squadron-layer]': squadronLayer,
            '[data-hero-singularity-stage]': makeMockNode(),
            '[data-hero-singularity-void]': makeMockNode(),
        }[selector] ?? null),
        querySelectorAll: (selector) => ({
            '.landing-ambient .tala-ambient-glow, .landing-aurora-blob': [gravityAurora],
        }[selector] ?? []),
        getElementById: () => null,
    };

    const runTimerWave = (maxDelay = Infinity) => {
        const snapshot = [...timers.entries()].filter(([, entry]) => entry.delay <= maxDelay);
        snapshot.forEach(([id, entry]) => {
            timers.delete(id);
            entry.fn();
        });
    };

    const mockConsole = { log: (...args) => logs.push(String(args[0] ?? '')) };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams, console: mockConsole });

    // 0/5 initial greeting mentions 5 secrets and gives Clue 1/5
    assert.equal(logs.length, 1);
    assert.ok(logs[0].includes('5 hidden Easter eggs') && logs[0].includes('Clue (1/5)'));

    // 1. Discover 'crest' (5 taps) -> 1/5 Found + Next clue (1/5: Hero Singularity)
    for (let i = 0; i < 5; i += 1) {
        now += 150;
        crestImg.handlers.get('click')();
    }
    assert.equal(logs.length, 2);
    assert.ok(logs[1].includes('Secret 1/5 Found') && logs[1].includes('Spinning Crest') && logs[1].includes('Next clue (1/5)'));

    // Repeating 'crest' logs nothing extra
    for (let i = 0; i < 5; i += 1) {
        now += 150;
        crestImg.handlers.get('click')();
    }
    assert.equal(logs.length, 2);

    // 2. Discover 'established' -> 2/5 Found
    estFact.handlers.get('click')();
    assert.equal(logs.length, 3);
    assert.ok(logs[2].includes('Secret 2/5 Found') && logs[2].includes('Living History') && logs[2].includes('Next clue (1/5)'));

    // 3. Discover 'footer_explosion' (3 rapid clicks + rise timer) -> 3/5 Found
    for (let i = 0; i < 3; i += 1) {
        now += 120;
        footerShell.handlers.get('click')({ clientX: 480, clientY: 260, target: { closest: () => null } });
    }
    runTimerWave(700);
    assert.equal(logs.length, 4);
    assert.ok(logs[3].includes('Secret 3/5 Found') && logs[3].includes('Footer Overdrive'));

    // 4. Discover 'tala_stars' -> 4/5 Found
    const target = { closest: () => null };
    for (const ch of ['t', 'a', 'l', 'a']) {
        docHandlers.get('keydown').forEach((fn) => fn({ key: ch, target }));
    }
    assert.equal(logs.length, 5);
    assert.ok(logs[4].includes('Secret 4/5 Found') && logs[4].includes('TALA Shooting Stars') && logs[4].includes('Next clue (1/5)'));

    // 5. Discover 'singularity' (deep hold) -> 5/5 Found + Master Explorer congratulation banner
    heroHandlers.get('pointerdown')({ pointerId: 3, button: 0, clientX: 300, clientY: 400, target: { closest: () => null } });
    now += 160;
    runTimerWave(200);
    for (let i = 0; i < 95; i += 1) {
        const fn = frames.shift();
        if (!fn) { break; }
        now += 40;
        fn(now);
        if (bodyClasses.contains('is-singularity-suspended')) {
            break;
        }
    }
    assert.equal(bodyClasses.contains('is-singularity-suspended'), true);
    assert.equal(logs.length, 7);
    assert.ok(logs[5].includes('Secret 5/5 Found') && logs[5].includes('Hero Singularity'));
    assert.ok(logs[6].includes('5/5 Master Explorer') && logs[6].includes('Congratulations'));

    const persisted = JSON.parse(storage.get('tala-landing-secrets'));
    assert.equal(persisted.length, 5);
    assert.deepEqual(new Set(persisted), new Set(['crest', 'established', 'footer_explosion', 'tala_stars', 'singularity']));

    // Returning visitor after 5/5 receives Master Explorer welcome back
    const returnLogs = [];
    const secondConsole = { log: (...args) => returnLogs.push(String(args[0] ?? '')) };
    document.documentElement = makeDocumentElement();
    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams, console: secondConsole });
    assert.equal(returnLogs.length, 1);
    assert.ok(returnLogs[0].includes('5/5 Master Explorer') && returnLogs[0].includes('Welcome back'));
});

test('public academic calendar hydrates months on demand from JSON data island and lazily hydrates inactive term panels', () => {
    const makeDomNode = (tagName = 'div') => {
        const attrs = new Map();
        const handlers = new Map();
        const children = [];
        const node = {
            tagName: tagName.toUpperCase(),
            className: '',
            textContent: '',
            hidden: false,
            disabled: false,
            dataset: {},
            children,
            style: { setProperty: () => {} },
            classList: makeClassList(),
            setAttribute(name, value) {
                attrs.set(name, String(value));
                if (name.startsWith('data-')) {
                    const key = name.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                    this.dataset[key] = String(value);
                }
            },
            getAttribute: (name) => attrs.get(name) ?? null,
            hasAttribute: (name) => attrs.has(name),
            addEventListener: (event, listener) => {
                handlers.set(event, [...(handlers.get(event) ?? []), listener]);
            },
            appendChild(child) {
                children.push(child);
                return child;
            },
            replaceChildren(...nextChildren) {
                children.length = 0;
                children.push(...nextChildren);
            },
            cloneNode() {
                return makeDomNode(tagName);
            },
            focus() { this.focused = true; },
            handlers,
            querySelector(selector) {
                if (selector === '[data-calendar-month]') {
                    return children.find((child) => child.hasAttribute?.('data-calendar-month')) ?? null;
                }
                return null;
            },
            querySelectorAll: () => [],
            closest: () => null,
        };
        return node;
    };

    const buildCalendarFixture = (termId, payload, { hidden = false } = {}) => {
        const prevBtn = makeDomNode('button');
        prevBtn.dataset.calendarStep = '-1';
        const nextBtn = makeDomNode('button');
        nextBtn.dataset.calendarStep = '1';
        const nav = makeDomNode('div');
        nav.hidden = true;
        nav.querySelectorAll = (sel) => (sel === '[data-calendar-step]' ? [prevBtn, nextBtn] : []);
        const label = makeDomNode('p');
        const stage = makeDomNode('div');
        const dataScript = makeDomNode('script');
        dataScript.textContent = JSON.stringify(payload);

        const calendar = makeDomNode('article');
        calendar.closest = (sel) => (sel === '[data-calendar-term-panel][hidden]' && panel.hidden ? panel : null);
        calendar.querySelector = (sel) => ({
            '[data-calendar-nav]': nav,
            '[data-calendar-label]': label,
            '[data-calendar-stage]': stage,
            '[data-calendar-data]': dataScript,
        }[sel] ?? null);
        calendar.querySelectorAll = () => [];

        const panel = makeDomNode('div');
        panel.hidden = hidden;
        panel.dataset.calendarTermPanel = String(termId);
        panel.querySelector = (sel) => (sel === '[data-calendar]' ? calendar : null);

        return { panel, calendar, nav, label, stage, prevBtn, nextBtn };
    };

    const term1 = buildCalendarFixture(101, {
        today: '2026-09-10',
        openKey: '2026-09',
        months: [
            {
                key: '2026-08',
                label: 'August 2026',
                weeks: [{ lanes: 0, days: [{ iso: '2026-08-03', day: 3, in_month: true }], bars: [] }],
                entries: [{ label: 'Classes begin', kind: 'classes', starts_on: '2026-08-03', ends_on: '2026-08-03', starts_label: 'Aug 3', ends_label: 'Aug 3', same_day: true, status: 'Ended', no_classes: false, cutoff_label: null }],
            },
            {
                key: '2026-09',
                label: 'September 2026',
                weeks: [{ lanes: 1, days: [{ iso: '2026-09-10', day: 10, in_month: true }], bars: [{ label: 'Regional holiday', kind: 'no-class', column: 1, span: 1, lane: 1, starts: true, ends: true }] }],
                entries: [{ label: 'Regional holiday', kind: 'no-class', starts_on: '2026-09-18', ends_on: '2026-09-18', starts_label: 'Sep 18', ends_label: 'Sep 18', same_day: true, status: 'Upcoming', no_classes: true, cutoff_label: null }],
            },
        ],
    }, { hidden: false });

    const term2 = buildCalendarFixture(102, {
        today: '2026-09-10',
        openKey: '2027-01',
        months: [
            {
                key: '2027-01',
                label: 'January 2027',
                weeks: [{ lanes: 0, days: [{ iso: '2027-01-11', day: 11, in_month: true }], bars: [] }],
                entries: [],
            },
        ],
    }, { hidden: true });

    const picker = makeDomNode('fieldset');
    picker.hidden = true;
    picker.querySelector = (sel) => (sel === 'input[name="calendar_term"]:checked' ? { value: '101' } : null);

    const terms = makeDomNode('div');
    terms.querySelector = (sel) => (sel === '[data-calendar-term-switch]' ? picker : null);
    terms.querySelectorAll = (sel) => (sel === '[data-calendar-term-panel]' ? [term1.panel, term2.panel] : []);

    let resizeEvents = 0;
    const window = {
        location: { hash: '', search: '' },
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        addEventListener: () => {},
        dispatchEvent: () => { resizeEvents += 1; },
    };
    const document = {
        readyState: 'complete',
        documentElement: makeDocumentElement(),
        createElement: (tag) => makeDomNode(tag),
        createTextNode: (text) => ({ nodeType: 3, textContent: text }),
        addEventListener: () => {},
        querySelector: () => null,
        querySelectorAll: (sel) => ({
            '[data-calendar]': [term1.calendar, term2.calendar],
            '[data-calendar-terms]': [terms],
        }[sel] ?? []),
        getElementById: () => null,
    };

    vm.runInNewContext(fs.readFileSync('public/landing/js/main.js', 'utf8'), { window, document, URLSearchParams, Event: function Event(name) { this.type = name; } });

    // Active term hydrates its active month; inactive term stays unhydrated (zero month DOM nodes)
    assert.equal(term1.calendar.hasAttribute('data-calendar-ready'), true);
    assert.equal(term1.label.textContent, 'September 2026');
    assert.equal(term1.stage.children.length, 1);
    assert.equal(term1.prevBtn.disabled, false);
    assert.equal(term1.nextBtn.disabled, true);
    assert.equal(term2.calendar.hasAttribute('data-calendar-ready'), false);
    assert.equal(term2.stage.children.length, 0);

    // Stepping to previous month replaces the single rendered month and keeps focus off disabled button
    term1.prevBtn.handlers.get('click').forEach((fn) => fn());
    assert.equal(term1.label.textContent, 'August 2026');
    assert.equal(term1.stage.children.length, 1);
    assert.equal(term1.stage.children[0].dataset.monthKey, '2026-08');
    assert.equal(term1.prevBtn.disabled, true);
    assert.equal(term1.nextBtn.focused, true);

    // Switching term lazily hydrates term 2 on demand
    picker.handlers.get('change').forEach((fn) => fn({
        target: { matches: (sel) => sel === 'input[name="calendar_term"]', value: '102' },
    }));
    assert.equal(term1.panel.hidden, true);
    assert.equal(term2.panel.hidden, false);
    assert.equal(term2.calendar.hasAttribute('data-calendar-ready'), true);
    assert.equal(term2.label.textContent, 'January 2027');
    assert.equal(term2.stage.children.length, 1);
    assert.ok(resizeEvents >= 2);
});
