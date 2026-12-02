const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { runInNewContext } = require('node:vm');

function recovery({ reduced = false, initialTime = 100, admission = true, dark = false, storedTheme = null } = {}) {
    const listeners = new Map();
    const windowListeners = new Map();
    const ready = [];
    const timers = [];
    const styles = new Map();
    const rootClasses = new Set();
    const storageMap = new Map(storedTheme !== null ? [['theme', storedTheme]] : []);
    let now = initialTime;
    let preferenceChange;
    let colorSchemeChange;
    let intersection;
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
        querySelector: selector => selector === '.error-card' ? {} : null,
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
        HTMLButtonElement: class {},
        HTMLDialogElement: class {},
    });
    ready.forEach(handler => handler());
    return {
        document, styles, windowListeners,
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
            } else if (event.key === 'theme') {
                if (event.newValue === null || event.newValue === undefined) {
                    storageMap.delete('theme');
                } else {
                    storageMap.set('theme', String(event.newValue));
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
