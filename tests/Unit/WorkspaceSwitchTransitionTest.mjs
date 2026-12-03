import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/tala-workspace-switch.js', import.meta.url), 'utf8');

function createHarness({
    reducedMotion = false,
    readyState = 'complete',
    arrivingTarget = null,
    arrivingTargetContext = '',
    arrivingFrom = '',
    arrivingFromContext = '',
    arrivingPerson = '',
    fontsReady = Promise.resolve(),
    navigationType = 'navigate',
} = {}) {
    let now = 1_000_000;
    let nextTimerId = 1;
    const timers = new Map();
    const sessionData = new Map();
    const submittedForms = [];
    const windowListeners = new Map();
    const documentListeners = new Map();
    const waapiLog = [];

    const makeAnim = (tag) => {
        const anim = {
            tag,
            playbackRate: 1,
            cancelled: false,
            cancel() {
                this.cancelled = true;
            },
        };
        waapiLog.push(anim);
        return anim;
    };

    const documentElement = {
        dataset: arrivingTarget
            ? {
                talaRoleSwitching: 'arriving',
                talaRoleTarget: arrivingTarget,
                ...(arrivingTargetContext ? { talaRoleTargetContext: arrivingTargetContext } : {}),
                ...(arrivingFrom ? { talaRoleFrom: arrivingFrom } : {}),
                ...(arrivingFromContext ? { talaRoleFromContext: arrivingFromContext } : {}),
                ...(arrivingPerson ? { talaRolePerson: arrivingPerson } : {}),
            }
            : {},
    };

    const labelEl = { textContent: '' };
    const personEl = { textContent: '' };
    const sepEl = { hidden: true };
    const statusEl = { textContent: '' };

    const reelEl = {
        children: [],
        get firstElementChild() {
            return this.children[0] ?? null;
        },
        set textContent(val) {
            if (val === '') {
                this.children = [];
            }
        },
        appendChild(child) {
            this.children.push(child);
        },
        style: { transform: '' },
        animate(keyframes, opts) {
            const anim = makeAnim('reel');
            anim.keyframes = keyframes;
            anim.opts = opts;
            return anim;
        },
    };

    const glowA = { animate: () => makeAnim('glow-a') };
    const glowB = { animate: () => makeAnim('glow-b') };
    const glowC = { animate: () => makeAnim('glow-c') };
    const edgeEl = { animate: () => makeAnim('edge') };
    const trinketHolders = [
        { x: 10, y: 20, motion: 'twinkle' },
        { x: 85, y: 75, motion: 'bob' },
    ].map(({ x, y, motion }, idx) => ({
        isConnected: true,
        dataset: { x: String(x), y: String(y), motion },
        firstElementChild: { animate: () => makeAnim(`trinket-${idx}`) },
        animate: () => makeAnim(`beat-${idx}`),
    }));
    const fieldEl = { children: trinketHolders };

    const overlayEl = {
        hidden: true,
        dataset: { phase: 'idle', state: 'idle', settled: 'false' },
        attributes: new Map([['aria-hidden', 'true']]),
        setAttribute(name, value) {
            this.attributes.set(name, String(value));
        },
        removeAttribute(name) {
            this.attributes.delete(name);
        },
        getAttribute(name) {
            return this.attributes.has(name) ? this.attributes.get(name) : null;
        },
        querySelector(selector) {
            const map = {
                '[data-tala-role-switch-label]': labelEl,
                '[data-tala-role-switch-person]': personEl,
                '[data-tala-role-switch-sep]': sepEl,
                '[data-tala-role-switch-status]': statusEl,
                '[data-tala-role-switch-reel]': reelEl,
                '.tala-role-switch-glow--a': glowA,
                '.tala-role-switch-glow--b': glowB,
                '.tala-role-switch-glow--c': glowC,
                '.tala-role-switch-edge': edgeEl,
                '.tala-role-switch-field': fieldEl,
            };
            return map[selector] ?? null;
        },
    };

    class MockHTMLFormElement {
        constructor({
            personName = 'Rafael Mendoza',
            targetLabel = 'Accounting',
            targetContext = 'accounting',
            fromLabel = 'Faculty',
            fromContext = 'faculty',
            reelLabels = ['Faculty', 'Registrar', 'Academic Head', 'System Administrator', 'Accounting'],
        } = {}) {
            this.dataset = {
                personName,
                targetLabel,
                targetContext,
                fromLabel,
                fromContext,
                reelLabels: JSON.stringify(reelLabels),
            };
        }
        matches(selector) {
            return selector === '[data-tala-workspace-switch-form]';
        }
        closest(selector) {
            return this.matches(selector) ? this : null;
        }
        getAttribute(name) {
            const attrMap = {
                'data-person-name': this.dataset.personName,
                'data-target-label': this.dataset.targetLabel,
                'data-target-context': this.dataset.targetContext,
                'data-from-label': this.dataset.fromLabel,
                'data-from-context': this.dataset.fromContext,
                'data-reel-labels': this.dataset.reelLabels,
            };
            return attrMap[name] ?? null;
        }
        submit() {
            submittedForms.push(this);
        }
    }

    const sessionStorage = {
        getItem: (key) => (sessionData.has(key) ? sessionData.get(key) : null),
        setItem: (key, value) => sessionData.set(key, String(value)),
        removeItem: (key) => sessionData.delete(key),
    };

    const document = {
        readyState,
        documentElement,
        fonts: fontsReady ? { ready: fontsReady } : undefined,
        createElement() {
            return {
                className: '',
                textContent: '',
                getBoundingClientRect: () => ({ height: 72 }),
            };
        },
        querySelector(selector) {
            return selector === '[data-tala-role-switch-overlay]' ? overlayEl : null;
        },
        addEventListener(type, handler, options) {
            if (! documentListeners.has(type)) {
                documentListeners.set(type, new Set());
            }
            const entry = { handler, once: Boolean(options && options.once) };
            documentListeners.get(type).add(entry);
        },
        dispatchEvent(event) {
            const set = documentListeners.get(event.type);
            if (! set) {
                return;
            }
            for (const entry of Array.from(set)) {
                if (entry.once) {
                    set.delete(entry);
                }
                entry.handler(event);
            }
        },
    };

    const window = {
        sessionStorage,
        matchMedia: () => ({ matches: reducedMotion }),
        performance: {
            getEntriesByType: () => [{ type: navigationType }],
        },
        requestAnimationFrame: (cb) => {
            cb();
            return 1;
        },
        setTimeout(handler, delay = 0) {
            const id = nextTimerId++;
            timers.set(id, { handler, at: now + delay, interval: null });
            return id;
        },
        clearTimeout(id) {
            timers.delete(id);
        },
        setInterval(handler, delay = 0) {
            const id = nextTimerId++;
            timers.set(id, { handler, at: now + delay, interval: delay });
            return id;
        },
        clearInterval(id) {
            timers.delete(id);
        },
        addEventListener(type, handler, options) {
            if (! windowListeners.has(type)) {
                windowListeners.set(type, new Set());
            }
            const entry = { handler, once: Boolean(options && options.once) };
            windowListeners.get(type).add(entry);
        },
        removeEventListener(type, handler) {
            const set = windowListeners.get(type);
            if (! set) {
                return;
            }
            for (const entry of Array.from(set)) {
                if (entry.handler === handler) {
                    set.delete(entry);
                }
            }
        },
        dispatchEvent(event) {
            const set = windowListeners.get(event.type);
            if (! set) {
                return;
            }
            for (const entry of Array.from(set)) {
                if (entry.once) {
                    set.delete(entry);
                }
                entry.handler(event);
            }
        },
    };

    runInNewContext(source, {
        window,
        document,
        HTMLFormElement: MockHTMLFormElement,
        Date: { now: () => now },
        Promise,
    });

    const advance = async (ms) => {
        now += ms;
        let ran = true;
        while (ran) {
            ran = false;
            for (const [id, timer] of Array.from(timers.entries())) {
                if (timer.at <= now) {
                    if (timer.interval !== null) {
                        timer.at += timer.interval;
                    } else {
                        timers.delete(id);
                    }
                    timer.handler();
                    ran = true;
                }
            }
            await new Promise(setImmediate);
        }
    };

    const submitForm = (options = {}) => {
        const normalized = typeof options === 'string' ? { targetLabel: options } : options;
        const form = new MockHTMLFormElement(normalized);
        const event = {
            type: 'submit',
            target: form,
            defaultPrevented: false,
            preventDefault() {
                this.defaultPrevented = true;
            },
        };
        document.dispatchEvent(event);
        return { form, event };
    };

    return {
        window,
        document,
        documentElement,
        overlayEl,
        labelEl,
        personEl,
        statusEl,
        reelEl,
        waapiLog,
        sessionData,
        submittedForms,
        advance,
        submitForm,
    };
}

test('Phase 1 rolls calmly across real roles (~1.05s), lands on target with pulsing glow, then submits at 1160ms', async () => {
    const h = createHarness();
    const { form, event } = h.submitForm({
        personName: 'Rafael Mendoza',
        fromContext: 'faculty',
        fromLabel: 'Faculty',
        targetContext: 'accounting',
        targetLabel: 'Accounting',
    });

    assert.equal(event.defaultPrevented, true);
    assert.equal(h.overlayEl.hidden, false);
    assert.equal(h.overlayEl.dataset.phase, 'departing');
    assert.equal(h.overlayEl.dataset.state, 'rolling');
    assert.equal(h.reelEl.children.map((c) => c.textContent).join(' -> '), 'Faculty -> Registrar -> Academic Head -> Accounting');
    assert.equal(h.waapiLog.find((a) => a.tag === 'glow-a').playbackRate, 1.75);
    assert.equal(h.waapiLog.some((a) => a.tag === 'glow-c'), true);

    const reelAnim = h.waapiLog.find((a) => a.tag === 'reel');
    assert.equal(reelAnim.keyframes[1].transform, 'translateY(-216px)');
    assert.equal(h.submittedForms.length, 0);

    // At 1000ms (ROLL_DURATION_MS - 50), target lands and enters calm shimmer-loading state before submit.
    await h.advance(1000);
    assert.equal(h.overlayEl.dataset.state, 'loading-glow');
    assert.equal(h.statusEl.textContent, 'Loading workspace');
    assert.equal(h.waapiLog.find((a) => a.tag === 'glow-a').playbackRate, 1.15);
    assert.equal(h.submittedForms.length, 0);

    // At 1160ms, form submits natively while shimmer glow stays alive.
    await h.advance(160);
    assert.equal(h.submittedForms.length, 1);
    assert.equal(h.submittedForms[0], form);
});

test('Phase 1 never cancels early on window focus or slow 4s server navigation, and only resets after 15s safety fallback', async () => {
    const h = createHarness();
    h.submitForm({ targetLabel: 'Registrar', targetContext: 'registrar' });
    await h.advance(1160);
    assert.equal(h.overlayEl.hidden, false);

    h.window.dispatchEvent({ type: 'focus' });
    await h.advance(4000);
    assert.equal(h.overlayEl.hidden, false);
    assert.equal(h.sessionData.has('talaRoleSwitchTransition'), true);

    await h.advance(11000);
    assert.equal(h.overlayEl.hidden, true);
    assert.equal(h.overlayEl.dataset.phase, 'idle');
    assert.equal(h.documentElement.dataset.talaRoleSwitching, undefined);
    assert.equal(h.sessionData.has('talaRoleSwitchTransition'), false);
});

test('Phase 2 arrives already landed & pulsing slowly, settles cleanly once page loads, then blurs out', async () => {
    const neverResolvingFonts = new Promise(() => {});
    const h = createHarness({
        readyState: 'loading',
        arrivingTarget: 'Accounting',
        arrivingTargetContext: 'accounting',
        arrivingFrom: 'Faculty',
        arrivingFromContext: 'faculty',
        arrivingPerson: 'Rafael Mendoza',
        fontsReady: neverResolvingFonts,
    });
    h.sessionData.set('talaRoleSwitchTransition', JSON.stringify({
        personName: 'Rafael Mendoza',
        fromLabel: 'Faculty',
        targetLabel: 'Accounting',
        ts: 1_000_000,
    }));

    assert.equal(h.overlayEl.hidden, false);
    assert.equal(h.overlayEl.dataset.phase, 'arriving');
    assert.equal(h.overlayEl.dataset.state, 'loading-glow');
    assert.equal(h.reelEl.children.length, 1);
    assert.equal(h.reelEl.children[0].textContent, 'Accounting');
    assert.equal(h.waapiLog.find((a) => a.tag === 'glow-a').playbackRate, 1.15);

    await h.advance(400);
    assert.equal(h.overlayEl.dataset.phase, 'arriving');

    // Window finishes loading -> settles cleanly (steady emerald glow + outward starburst trinket ripple + 0.85x ambient).
    h.document.readyState = 'complete';
    h.window.dispatchEvent({ type: 'load' });
    await h.advance(0);
    assert.equal(h.overlayEl.dataset.phase, 'revealing');
    assert.equal(h.overlayEl.dataset.state, 'settled');
    assert.equal(h.overlayEl.dataset.settled, 'true');
    assert.equal(h.statusEl.textContent, 'Workspace ready');
    assert.equal(h.waapiLog.find((a) => a.tag === 'glow-a').playbackRate, 0.85);
    assert.equal(h.waapiLog.some((a) => a.tag === 'beat-0'), true);

    // After 560ms settle beat -> clears storage and blurs out for 480ms.
    await h.advance(560);
    assert.equal(h.overlayEl.dataset.phase, 'leaving');
    assert.equal(h.sessionData.has('talaRoleSwitchTransition'), false);

    await h.advance(480);
    assert.equal(h.overlayEl.hidden, true);
    assert.equal(h.overlayEl.dataset.phase, 'idle');
    assert.equal(h.overlayEl.dataset.state, 'idle');
    assert.equal(h.overlayEl.dataset.settled, 'false');
    assert.equal(h.documentElement.dataset.talaRoleSwitching, undefined);
});

test('prefers-reduced-motion bypasses departure animation and submits immediately', () => {
    const h = createHarness({ reducedMotion: true });
    h.sessionData.set('talaRoleSwitchTransition', JSON.stringify({ targetLabel: 'Old', ts: 999_000 }));

    const { event } = h.submitForm('Accounting');

    assert.equal(event.defaultPrevented, false);
    assert.equal(h.overlayEl.hidden, true);
    assert.equal(h.documentElement.dataset.talaRoleSwitching, undefined);
    assert.equal(h.sessionData.has('talaRoleSwitchTransition'), false);
});

test('pageshow bfcache restore clears any leftover overlay and sessionStorage', async () => {
    const h = createHarness();
    h.submitForm({ targetLabel: 'Faculty', targetContext: 'faculty' });
    assert.equal(h.overlayEl.hidden, false);
    assert.equal(h.sessionData.has('talaRoleSwitchTransition'), true);

    h.window.dispatchEvent({ type: 'pageshow', persisted: true });

    assert.equal(h.overlayEl.hidden, true);
    assert.equal(h.overlayEl.dataset.phase, 'idle');
    assert.equal(h.documentElement.dataset.talaRoleSwitching, undefined);
    assert.equal(h.sessionData.has('talaRoleSwitchTransition'), false);
});
