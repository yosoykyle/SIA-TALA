import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const solverScriptPath = path.resolve(process.cwd(), 'public/js/tala-solver-stage.js');
const solverSource = fs.readFileSync(solverScriptPath, 'utf8');

function createClassList(el) {
    const tokens = new Set();
    return {
        add(...names) {
            names.filter(Boolean).forEach((name) => tokens.add(name));
        },
        remove(...names) {
            names.filter(Boolean).forEach((name) => tokens.delete(name));
        },
        toggle(name, force) {
            if (force === undefined) {
                if (tokens.has(name)) {
                    tokens.delete(name);
                    return false;
                }
                tokens.add(name);
                return true;
            }
            if (force) {
                tokens.add(name);
                return true;
            }
            tokens.delete(name);
            return false;
        },
        contains(name) {
            return tokens.has(name);
        },
        toArray() {
            return [...tokens];
        },
    };
}

function createFakeElement(tagName = 'div', attrs = {}) {
    const el = {
        tagName: tagName.toUpperCase(),
        dataset: { ...(attrs.dataset || {}) },
        attributes: new Map(),
        children: [],
        parentElement: null,
        isConnected: true,
        textContent: attrs.textContent || '',
        innerHTML: '',
        listeners: new Map(),
        classList: null,
        selectors: attrs.selectors || {},
        allSelectors: attrs.allSelectors || {},
        animateCalls: [],
        setAttribute(name, value) {
            this.attributes.set(name, String(value));
            if (name.startsWith('data-')) {
                const camel = name
                    .slice(5)
                    .replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                this.dataset[camel] = String(value);
            }
        },
        getAttribute(name) {
            if (name === 'style') {
                return attrs.style || '';
            }
            return this.attributes.has(name) ? this.attributes.get(name) : null;
        },
        hasAttribute(name) {
            if (name.startsWith('data-')) {
                const camel = name
                    .slice(5)
                    .replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                if (camel in this.dataset) {
                    return true;
                }
            }
            return this.attributes.has(name);
        },
        removeAttribute(name) {
            this.attributes.delete(name);
        },
        addEventListener(type, fn) {
            const list = this.listeners.get(type) || [];
            list.push(fn);
            this.listeners.set(type, list);
        },
        dispatchEvent(event) {
            const list = this.listeners.get(event.type) || [];
            list.forEach((fn) => fn(event));
            return true;
        },
        animate(keyframes, options) {
            const anim = { keyframes, options, playbackRate: 1, cancelled: false, cancel() { this.cancelled = true; } };
            this.animateCalls.push(anim);
            return anim;
        },
        closest(selector) {
            if (attrs.closestMap) {
                for (const [key, target] of Object.entries(attrs.closestMap)) {
                    if (selector.includes(key)) {
                        return target;
                    }
                }
            }
            if (selector.includes('tala-operation-status-shell') || selector.includes('tala-studio-stage')) {
                return attrs.closestContainer || null;
            }
            return null;
        },
        querySelector(selector) {
            if (this.selectors[selector]) {
                return this.selectors[selector];
            }
            return null;
        },
        querySelectorAll(selector) {
            if (this.allSelectors[selector]) {
                return this.allSelectors[selector];
            }
            return [];
        },
    };
    el.classList = createClassList(el);
    return el;
}

function loadSolverHarness({ reducedMotion = false } = {}) {
    const timers = new Map();
    let nextTimerId = 1;
    let nowMs = 1_700_000_000_000;
    const docListeners = new Map();
    const hooks = {};
    const queriedAll = new Map();
    const queriedOne = new Map();

    const fakeWindow = {
        matchMedia(query) {
            return {
                media: query,
                matches: query.includes('prefers-reduced-motion') ? reducedMotion : false,
                addEventListener() {},
            };
        },
        setTimeout(fn, delay = 0) {
            const id = nextTimerId++;
            timers.set(id, { type: 'timeout', fn, delay, runAt: nowMs + delay });
            return id;
        },
        clearTimeout(id) {
            timers.delete(id);
        },
        setInterval(fn, delay = 1000) {
            const id = nextTimerId++;
            timers.set(id, { type: 'interval', fn, delay, runAt: nowMs + delay });
            return id;
        },
        clearInterval(id) {
            timers.delete(id);
        },
        requestAnimationFrame(fn) {
            fn();
            return 1;
        },
        Livewire: {
            hook(name, callback) {
                hooks[name] = callback;
            },
        },
    };

    const fakeDocument = {
        readyState: 'complete',
        addEventListener(type, fn) {
            const list = docListeners.get(type) || [];
            list.push(fn);
            docListeners.set(type, list);
        },
        dispatchEvent(event) {
            const list = docListeners.get(event.type) || [];
            list.forEach((fn) => fn(event));
            return true;
        },
        querySelector(selector) {
            return queriedOne.get(selector) || null;
        },
        querySelectorAll(selector) {
            return queriedAll.get(selector) || [];
        },
    };

    class FakeMutationObserver {
        constructor(callback) {
            this.callback = callback;
        }
        observe() {}
        disconnect() {}
    }

    class FakeCustomEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.bubbles = Boolean(init.bubbles);
            this.detail = init.detail;
        }
    }

    const RealDate = Date;
    class FakeDate extends RealDate {
        constructor(...args) {
            if (args.length === 0) {
                super(nowMs);
            } else {
                super(...args);
            }
        }
        static now() {
            return nowMs;
        }
    }

    const context = {
        window: fakeWindow,
        document: fakeDocument,
        MutationObserver: FakeMutationObserver,
        CustomEvent: FakeCustomEvent,
        Date: FakeDate,
        JSON,
        Math,
        Number,
        String,
        Boolean,
        Array,
        Set,
        Map,
        RegExp,
        Object,
        console,
        setTimeout: fakeWindow.setTimeout,
        clearTimeout: fakeWindow.clearTimeout,
        setInterval: fakeWindow.setInterval,
        clearInterval: fakeWindow.clearInterval,
    };
    fakeWindow.window = fakeWindow;

    vm.runInNewContext(solverSource, context);

    function advanceTime(ms) {
        const target = nowMs + ms;
        let safety = 0;
        while (safety < 200) {
            safety += 1;
            const due = [...timers.entries()]
                .filter(([, t]) => t.runAt <= target)
                .sort((a, b) => a[1].runAt - b[1].runAt);
            if (due.length === 0) {
                break;
            }
            const [id, item] = due[0];
            nowMs = item.runAt;
            if (item.type === 'timeout') {
                timers.delete(id);
                item.fn();
            } else {
                item.runAt += item.delay;
                item.fn();
            }
        }
        nowMs = target;
    }

    return {
        window: fakeWindow,
        document: fakeDocument,
        hooks,
        queriedAll,
        queriedOne,
        advanceTime,
    };
}

function buildStageFixture(harness, { runId = '42', serverStage = 'queued', serverHealth = 'normal' } = {}) {
    const minsEl = createFakeElement('span', { textContent: '00' });
    const secsEl = createFakeElement('span', { textContent: '00' });
    const kickerEl = createFakeElement('span', { textContent: 'Waiting in line' });
    const headingEl = createFakeElement('h2', { textContent: 'Preparing your timetable' });
    const summaryEl = createFakeElement('p', { textContent: 'Initial summary' });
    const moodEl = createFakeElement('p', { textContent: 'Waiting...' });
    const barFillEl = createFakeElement('div');
    const progressbarEl = createFakeElement('div');
    const errorRefWrapEl = createFakeElement('p');
    const errorRefCodeEl = createFakeElement('code');

    const glowA = createFakeElement('div');
    const glowB = createFakeElement('div');
    const edge = createFakeElement('div');
    const trinketInner = createFakeElement('span');
    const trinketHolder = createFakeElement('span', {
        dataset: { motion: 'bob' },
        style: '--x: 40%; --y: 50%; --trinket-duration: 6s; --trinket-delay: -1s;',
    });
    trinketHolder.firstElementChild = trinketInner;
    const field = createFakeElement('div');
    field.children = [trinketHolder];

    const backdrop = createFakeElement('div', {
        selectors: {
            '.tala-ambient-glow--a': glowA,
            '.tala-ambient-glow--b': glowB,
            '.tala-ambient-edge': edge,
            '.tala-ambient-field': field,
        },
    });

    const matrixBlocks = [
        createFakeElement('span', { dataset: { matrixBlock: '0', matrixCol: '0' } }),
        createFakeElement('span', { dataset: { matrixBlock: '1', matrixCol: '1' } }),
    ];

    const stageSteps = ['saved', 'queued', 'optimizing', 'validating'].map((stepKey, idx) => {
        const nodeEl = createFakeElement('span', { textContent: String(idx + 1) });
        nodeEl.querySelector = () => null;
        return createFakeElement('li', {
            dataset: { stageStep: stepKey },
            selectors: { '.tala-operation-status__step-node': nodeEl },
        });
    });

    const statusLayerEl = createFakeElement('div');
    statusLayerEl.classList.add('tala-studio-stage__layer', 'is-status');

    const stageEl = createFakeElement('div', {
        closestMap: {
            'tala-studio-stage__layer.is-status': statusLayerEl,
            'is-status': statusLayerEl,
        },
        dataset: {
            runId,
            startedAt: new Date(1_700_000_000_000 - 5000).toISOString(),
            solverPhase: 'queued',
            solverStage: serverStage,
            serverStage,
            solverHealth: serverHealth,
            serverHealth,
            stageMood: serverStage,
            hasRetryableFailure: '0',
        },
        selectors: {
            '.tala-ambient--stage': backdrop,
            '[data-solver-mins]': minsEl,
            '[data-solver-secs]': secsEl,
            '[data-solver-kicker-label]': kickerEl,
            '[data-solver-heading]': headingEl,
            '[data-solver-summary]': summaryEl,
            '[data-solver-mood]': moodEl,
            '[data-solver-bar-fill]': barFillEl,
            '[data-solver-progressbar]': progressbarEl,
            '[data-solver-error-ref-wrap]': errorRefWrapEl,
            '[data-solver-error-ref]': errorRefCodeEl,
        },
        allSelectors: {
            '[data-matrix-block]': matrixBlocks,
            '[data-stage-step]': stageSteps,
        },
    });

    const shellContainer = {
        querySelector(selector) {
            if (selector === '[data-tala-solver-stage]') {
                return stageEl;
            }
            return null;
        },
    };

    const bridgeEl = createFakeElement('div', {
        closestContainer: shellContainer,
        dataset: {
            solverPollBridgeFor: runId,
            solverPollBridge: JSON.stringify({
                runId: Number(runId),
                serverStage,
                serverHealth,
                phase: 'queued',
                hasRetryableFailure: false,
                meetingCount: 0,
            }),
        },
    });

    harness.queriedAll.set('[data-tala-solver-stage]', [stageEl]);
    harness.queriedAll.set('[data-solver-poll-bridge]', [bridgeEl]);
    harness.queriedAll.set('[data-tala-ambient-stage]', []);

    return {
        statusLayerEl,
        stageEl,
        bridgeEl,
        kickerEl,
        headingEl,
        summaryEl,
        barFillEl,
        progressbarEl,
        errorRefWrapEl,
        errorRefCodeEl,
        matrixBlocks,
        glowA,
        glowB,
        edge,
        trinketInner,
    };
}

test('poll bridge keeps data-solver-waa="active" intact and patches state across Livewire morph.updated', () => {
    const harness = loadSolverHarness({ reducedMotion: false });
    const fixture = buildStageFixture(harness, { runId: '77', serverStage: 'queued', serverHealth: 'normal' });

    harness.window.talaSolverStageScan();

    assert.equal(fixture.stageEl.dataset.solverWaa, 'active');
    assert.equal(fixture.glowA.animateCalls.length, 1);
    assert.equal(fixture.glowB.animateCalls.length, 1);
    assert.equal(fixture.trinketInner.animateCalls.length, 1);

    // Trigger livewire:init + poll #1 where serverStage advances cleanly without remounting WAAPI
    harness.document.dispatchEvent({ type: 'livewire:init' });
    fixture.bridgeEl.dataset.solverPollBridge = JSON.stringify({
        runId: 77,
        serverStage: 'optimizing',
        serverHealth: 'normal',
        phase: 'solving',
        hasRetryableFailure: false,
        meetingCount: 0,
    });
    // Simulate unexpected attribute loss prior to scan; syncVisualState must restore data-solver-waa
    delete fixture.stageEl.dataset.solverWaa;
    harness.hooks['morph.updated']();

    assert.equal(fixture.stageEl.dataset.solverWaa, 'active');
    assert.equal(fixture.stageEl.dataset.solverStage, 'optimizing');
    assert.equal(fixture.headingEl.textContent, 'Building your whole-term timetable');
    assert.equal(fixture.glowA.animateCalls.length, 1, 'WAAPI glow loop must continue without double-starting');
});

test('completion triggers ~600ms Verified settle beat then 250ms fade cross-fade before dismissal', () => {
    const harness = loadSolverHarness({ reducedMotion: false });
    const fixture = buildStageFixture(harness, { runId: '88', serverStage: 'validating' });

    let settledEvents = 0;
    fixture.stageEl.addEventListener('tala:solver-settled', () => {
        settledEvents += 1;
    });

    harness.window.talaSolverStageScan();

    fixture.bridgeEl.dataset.solverPollBridge = JSON.stringify({
        runId: 88,
        serverStage: 'complete',
        serverHealth: 'normal',
        phase: 'complete',
        hasRetryableFailure: false,
        meetingCount: 14,
    });
    harness.window.talaSolverStageScan();

    assert.equal(fixture.stageEl.dataset.solverPhase, 'complete');
    assert.equal(fixture.stageEl.dataset.stageMood, 'complete');
    assert.equal(fixture.headingEl.textContent, 'Verified · 14 meetings placed');
    assert.equal(fixture.barFillEl.classList.contains('is-complete'), true);
    assert.equal(fixture.matrixBlocks[0].classList.contains('is-verified'), true);
    assert.equal(fixture.matrixBlocks[0].classList.contains('is-locked'), true);
    assert.equal(fixture.stageEl.classList.contains('is-exiting'), false);

    // At 550ms still holding the ~600ms Verified settle beat
    harness.advanceTime(550);
    assert.equal(fixture.stageEl.classList.contains('is-exiting'), false);

    // At 620ms begins 250ms exit cross-fade
    harness.advanceTime(70);
    assert.equal(fixture.stageEl.classList.contains('is-exiting'), true);
    assert.equal(fixture.stageEl.classList.contains('is-dismissed'), false);

    // After 250ms cross-fade, stage is cleanly dismissed and event emitted
    harness.advanceTime(250);
    assert.equal(fixture.stageEl.classList.contains('is-dismissed'), true);
    assert.equal(fixture.stageEl.getAttribute('aria-hidden'), 'true');
    assert.equal(settledEvents, 1);
});

test('prefers-reduced-motion skips ambient WAAPI and dismisses settled stage immediately', () => {
    const harness = loadSolverHarness({ reducedMotion: true });
    const fixture = buildStageFixture(harness, { runId: '90', serverStage: 'validating' });

    let settledEvents = 0;
    fixture.stageEl.addEventListener('tala:solver-settled', () => {
        settledEvents += 1;
    });

    harness.window.talaSolverStageScan();
    assert.equal(fixture.stageEl.dataset.solverWaa, undefined);
    assert.equal(fixture.glowA.animateCalls.length, 0);

    fixture.bridgeEl.dataset.solverPollBridge = JSON.stringify({
        runId: 90,
        serverStage: 'complete',
        serverHealth: 'normal',
        phase: 'complete',
        meetingCount: 5,
    });
    harness.window.talaSolverStageScan();

    assert.equal(fixture.headingEl.textContent, 'Verified · 5 meetings placed');
    assert.equal(fixture.stageEl.classList.contains('is-dismissed'), true);
    assert.equal(settledEvents, 1);
});

test('error payload transitions stage to error mood in-place without unmounting', () => {
    const harness = loadSolverHarness({ reducedMotion: false });
    const fixture = buildStageFixture(harness, { runId: '95', serverStage: 'optimizing' });

    harness.window.talaSolverStageScan();

    fixture.bridgeEl.dataset.solverPollBridge = JSON.stringify({
        runId: 95,
        serverStage: 'optimizing',
        serverHealth: 'error',
        phase: 'error',
        hasRetryableFailure: false,
        meetingCount: 0,
        failureTitle: 'Scheduling service unavailable',
        failureHeading: 'No timetable was created',
        failureMessage: 'Synthetic transport failure while contacting solver.',
        errorRef: 'ERR-CONN-503',
    });
    harness.window.talaSolverStageScan();

    assert.equal(fixture.stageEl.dataset.solverHealth, 'error');
    assert.equal(fixture.stageEl.dataset.stageMood, 'error');
    assert.equal(fixture.stageEl.dataset.solverPhase, 'error');
    assert.equal(fixture.kickerEl.textContent, 'Scheduling service unavailable');
    assert.equal(fixture.headingEl.textContent, 'No timetable was created');
    assert.equal(fixture.summaryEl.textContent, 'Synthetic transport failure while contacting solver.');
    assert.equal(fixture.errorRefCodeEl.textContent, 'ERR-CONN-503');
    assert.equal(fixture.barFillEl.classList.contains('is-error'), true);
    assert.equal(fixture.stageEl.classList.contains('is-dismissed'), false);
});

test('Livewire poll morph settles and hides .is-status overlay layer even when script loads after livewire:init', () => {
    const harness = loadSolverHarness({ reducedMotion: false });
    const fixture = buildStageFixture(harness, { runId: '101', serverStage: 'optimizing' });

    // Notice: NO livewire:init event dispatched — simulates SPA navigation or late script load
    assert.equal(typeof harness.hooks['morph.updated'], 'function');
    assert.equal(typeof harness.hooks.morphed, 'function');

    harness.window.talaSolverStageScan();
    assert.equal(fixture.statusLayerEl.classList.contains('is-settled'), false);

    fixture.bridgeEl.dataset.solverPollBridge = JSON.stringify({
        runId: 101,
        serverStage: 'complete',
        serverHealth: 'normal',
        phase: 'complete',
        hasRetryableFailure: false,
        meetingCount: 12,
    });

    harness.hooks['morph.updated']();

    assert.equal(fixture.stageEl.dataset.solverStage, 'complete');
    assert.equal(fixture.statusLayerEl.classList.contains('is-settling'), true);
    assert.equal(fixture.statusLayerEl.classList.contains('is-settled'), false);

    harness.advanceTime(620);
    assert.equal(fixture.stageEl.classList.contains('is-exiting'), true);
    assert.equal(fixture.statusLayerEl.classList.contains('is-exiting'), true);

    harness.advanceTime(250);
    assert.equal(fixture.stageEl.classList.contains('is-dismissed'), true);
    assert.equal(fixture.stageEl.getAttribute('hidden'), 'hidden');
    assert.equal(fixture.statusLayerEl.classList.contains('is-settled'), true);
    assert.equal(fixture.statusLayerEl.getAttribute('hidden'), 'hidden');
    assert.equal(fixture.statusLayerEl.getAttribute('aria-hidden'), 'true');
});
