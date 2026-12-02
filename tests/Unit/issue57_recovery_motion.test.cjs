const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { runInNewContext } = require('node:vm');

function recovery({
    reduced = false,
    initialTime = 100,
    admission = true,
    dark = false,
    storedTheme = null,
    storedMotionPaused = null,
    withMotionToggle = true,
} = {}) {
    const listeners = new Map();
    const windowListeners = new Map();
    const ready = [];
    const timers = [];
    const styles = new Map();
    const rootClasses = new Set();
    const initialStorage = [];
    if (storedTheme !== null) initialStorage.push(['theme', storedTheme]);
    if (storedMotionPaused !== null) initialStorage.push(['talaErrorMotionPaused', storedMotionPaused]);
    const storageMap = new Map(initialStorage);
    let now = initialTime;
    let preferenceChange;
    let colorSchemeChange;
    let intersection;

    class MockButtonElement {
        constructor(labelText = 'Pause background motion') {
            this.disabled = false;
            this.attributes = new Map([['type', 'button'], ['aria-pressed', 'false']]);
            this.clickListeners = [];
            this.labelEl = { textContent: labelText };
        }
        setAttribute(name, value) { this.attributes.set(name, String(value)); }
        getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
        addEventListener(event, handler) {
            if (event === 'click') this.clickListeners.push(handler);
        }
        querySelector(selector) {
            return selector === '[data-error-motion-label]' ? this.labelEl : null;
        }
        click() {
            if (this.disabled) return;
            this.clickListeners.forEach(handler => handler());
        }
    }

    const motionToggle = withMotionToggle ? new MockButtonElement() : null;

    const documentElement = {
        dataset: {},
        classList: {
            toggle(name, force) {
                const active = force === undefined ? !rootClasses.has(name) : Boolean(force);
                if (active) rootClasses.add(name);
                else rootClasses.delete(name);
                return active;
            },
            contains: name => rootClasses.has(name),
        },
    };
    const document = {
        hidden: false,
        documentElement,
        body: {
            dataset: {},
            classList: { contains: () => admission },
            style: { setProperty: (name, value) => styles.set(name, value) },
        },
        querySelector(selector) {
            if (selector === '.error-card') return {};
            if (selector === '[data-error-motion-toggle]') return motionToggle;
            return null;
        },
        addEventListener(event, handler) {
            if (event === 'DOMContentLoaded') ready.push(handler);
            else listeners.set(event, handler);
        },
    };
    const colorSchemePreference = {
        matches: dark,
        addEventListener(event, handler) {
            if (event === 'change') colorSchemeChange = handler;
        },
    };
    const preference = {
        matches: reduced,
        addEventListener(event, handler) {
            if (event === 'change') preferenceChange = handler;
        },
    };
    const localStorage = {
        getItem: key => storageMap.has(key) ? storageMap.get(key) : null,
        setItem: (key, value) => storageMap.set(key, String(value)),
        removeItem: key => storageMap.delete(key),
        clear: () => storageMap.clear(),
    };
    const window = {
        localStorage,
        matchMedia: query => query === '(prefers-color-scheme: dark)' ? colorSchemePreference : preference,
        IntersectionObserver: null,
        addEventListener(event, handler) {
            if (!windowListeners.has(event)) windowListeners.set(event, new Set());
            windowListeners.get(event).add(handler);
        },
        removeEventListener(event, handler) {
            windowListeners.get(event)?.delete(handler);
        },
    };
    class Observer {
        constructor(handler) { intersection = handler; }
        observe() {}
    }
    window.IntersectionObserver = Observer;
    runInNewContext(readFileSync(resolve(__dirname, '../../public/js/tala-error.js'), 'utf8'), {
        document,
        window,
        localStorage,
        performance: { now: () => now },
        setTimeout: (handler, delay) => timers.push({ handler, at: now + delay }),
        IntersectionObserver: Observer,
        HTMLButtonElement: MockButtonElement,
        HTMLDialogElement: class {},
    });
    ready.forEach(handler => handler());
    return {
        document, styles, windowListeners, motionToggle, storageMap,
        advance(time, deliverTimers = true) {
            now = time;
            if (deliverTimers) timers.filter(timer => timer.at <= now).forEach(timer => timer.handler());
        },
        visibility(hidden) { document.hidden = hidden; listeners.get('visibilitychange')(); },
        onscreen(value) { intersection([{ isIntersecting: value }]); },
        reduced(value) { preference.matches = value; preferenceChange(); },
        colorScheme(value) { colorSchemePreference.matches = value; colorSchemeChange?.(); },
        storage(event = { key: 'theme', newValue: null }) {
            if (event.key === null) {
                storageMap.clear();
            } else if (event.key === 'theme' || event.key === 'talaErrorMotionPaused') {
                if (event.newValue === null || event.newValue === undefined) {
                    storageMap.delete(event.key);
                } else {
                    storageMap.set(event.key, String(event.newValue));
                }
            }
            windowListeners.get('storage')?.forEach(handler => handler(event));
        },
    };
}

test('the background settles within five seconds of navigation and never restarts', () => {
    const page = recovery();
    assert.equal(page.document.body.dataset.motion, 'running');
    assert.equal(page.styles.get('--recovery-duration'), '4900ms');
    page.advance(4999);
    assert.equal(page.document.body.dataset.motion, 'running');
    page.advance(5000);
    assert.equal(page.document.body.dataset.motion, 'settled');
    page.visibility(true);
    page.visibility(false);
    assert.equal(page.document.body.dataset.motion, 'settled');
});

test('hidden pages pause and returning after the deadline settles even with delayed timers', () => {
    const page = recovery();
    page.visibility(true);
    assert.equal(page.document.body.dataset.motion, 'paused');
    page.advance(10000, false);
    page.visibility(false);
    assert.equal(page.document.body.dataset.motion, 'settled');
});

test('offscreen content pauses and can resume only before the original deadline', () => {
    const page = recovery();
    page.onscreen(false);
    assert.equal(page.document.body.dataset.motion, 'paused');
    page.advance(2000);
    page.onscreen(true);
    assert.equal(page.document.body.dataset.motion, 'running');
    page.onscreen(false);
    page.advance(6000, false);
    page.onscreen(true);
    assert.equal(page.document.body.dataset.motion, 'settled');
});

test('reduced motion remains static across later preference changes', () => {
    const page = recovery({ reduced: true });
    assert.equal(page.document.body.dataset.motion, 'settled');
    page.reduced(false);
    assert.equal(page.document.body.dataset.motion, 'settled');
    const running = recovery();
    running.reduced(true);
    running.reduced(false);
    assert.equal(running.document.body.dataset.motion, 'settled');
});

test('late initialization starts static and other recovery pages remain unaffected', () => {
    assert.equal(recovery({ initialTime: 6000 }).document.body.dataset.motion, 'settled');
    assert.equal(recovery({ admission: false }).document.body.dataset.motion, undefined);
});

test('cross-tab storage theme sync updates appearance and falls back to OS preference when cleared', () => {
    const page = recovery({ dark: true, storedTheme: 'light' });

    page.storage({ key: 'theme', newValue: 'dark' });
    assert.equal(page.document.documentElement.dataset.talaAppearance, 'dark');
    assert.equal(page.document.documentElement.classList.contains('dark'), true);

    page.storage({ key: 'theme', newValue: 'light' });
    assert.equal(page.document.documentElement.dataset.talaAppearance, 'light');
    assert.equal(page.document.documentElement.classList.contains('dark'), false);

    page.storage({ key: 'unrelated', newValue: 'dark' });
    assert.equal(page.document.documentElement.dataset.talaAppearance, 'light');
    assert.equal(page.document.documentElement.classList.contains('dark'), false);

    page.storage({ key: null });
    assert.equal(page.document.documentElement.dataset.talaAppearance, 'dark');
    assert.equal(page.document.documentElement.classList.contains('dark'), true);

    page.colorScheme(false);
    assert.equal(page.document.documentElement.dataset.talaAppearance, 'light');
    assert.equal(page.document.documentElement.classList.contains('dark'), false);
});

test('WCAG 2.2.2 motion pause toggle pauses, resumes, and persists decorative motion state across reloads', () => {
    const page = recovery();

    assert.equal(page.motionToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(page.motionToggle.disabled, false);
    assert.equal(page.motionToggle.labelEl.textContent, 'Pause background motion');
    assert.equal(page.document.documentElement.dataset.motionPaused, undefined);
    assert.equal(page.document.documentElement.classList.contains('tala-motion-paused'), false);
    assert.equal(page.document.body.dataset.motion, 'running');

    page.motionToggle.click();

    assert.equal(page.motionToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(page.motionToggle.labelEl.textContent, 'Resume background motion');
    assert.equal(page.document.documentElement.dataset.motionPaused, 'true');
    assert.equal(page.document.documentElement.classList.contains('tala-motion-paused'), true);
    assert.equal(page.document.body.dataset.motion, 'paused');
    assert.equal(page.storageMap.get('talaErrorMotionPaused'), 'true');

    const reloaded = recovery({ storedMotionPaused: page.storageMap.get('talaErrorMotionPaused') });
    assert.equal(reloaded.motionToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(reloaded.motionToggle.labelEl.textContent, 'Resume background motion');
    assert.equal(reloaded.document.documentElement.dataset.motionPaused, 'true');
    assert.equal(reloaded.document.documentElement.classList.contains('tala-motion-paused'), true);
    assert.equal(reloaded.document.body.dataset.motion, 'paused');

    reloaded.motionToggle.click();
    assert.equal(reloaded.motionToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(reloaded.motionToggle.labelEl.textContent, 'Pause background motion');
    assert.equal(reloaded.document.documentElement.dataset.motionPaused, undefined);
    assert.equal(reloaded.document.documentElement.classList.contains('tala-motion-paused'), false);
    assert.equal(reloaded.document.body.dataset.motion, 'running');
    assert.equal(reloaded.storageMap.get('talaErrorMotionPaused'), 'false');

    reloaded.storage({ key: 'talaErrorMotionPaused', newValue: 'true' });
    assert.equal(reloaded.motionToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(reloaded.document.documentElement.dataset.motionPaused, 'true');
    assert.equal(reloaded.document.documentElement.classList.contains('tala-motion-paused'), true);
});

test('WCAG 2.2.2 motion pause toggle respects prefers-reduced-motion and handles absent button safely', () => {
    const reducedPage = recovery({ reduced: true });
    assert.equal(reducedPage.motionToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(reducedPage.motionToggle.disabled, true);
    assert.equal(reducedPage.motionToggle.labelEl.textContent, 'Background motion paused (reduced motion)');
    assert.equal(reducedPage.document.documentElement.dataset.motionPaused, 'true');
    assert.equal(reducedPage.document.documentElement.classList.contains('tala-motion-paused'), true);

    reducedPage.motionToggle.clickListeners.forEach(handler => handler());
    assert.equal(reducedPage.document.documentElement.dataset.motionPaused, 'true');
    assert.equal(reducedPage.storageMap.has('talaErrorMotionPaused'), false);

    const dynamicPage = recovery({ reduced: false });
    dynamicPage.reduced(true);
    assert.equal(dynamicPage.motionToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(dynamicPage.motionToggle.disabled, true);
    assert.equal(dynamicPage.document.documentElement.dataset.motionPaused, 'true');
    dynamicPage.reduced(false);
    assert.equal(dynamicPage.motionToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(dynamicPage.motionToggle.disabled, false);
    assert.equal(dynamicPage.document.documentElement.dataset.motionPaused, undefined);
    assert.equal(dynamicPage.document.body.dataset.motion, 'settled');

    const withoutButton = recovery({ withMotionToggle: false, storedMotionPaused: 'true' });
    assert.equal(withoutButton.document.documentElement.dataset.motionPaused, 'true');
    assert.equal(withoutButton.document.documentElement.classList.contains('tala-motion-paused'), true);
});
