import { test } from 'node:test';
import assert from 'node:assert/strict';

import { ROLE_STEP_DEFINITIONS, buildSteps } from '../../resources/js/tala-quick-tour.js';

function createVisibleElement(selectors) {
    return {
        closest() {
            return null;
        },
        getBoundingClientRect() {
            return { width: 240, height: 40 };
        },
        matches(selector) {
            return selectors.includes(selector);
        },
    };
}

function withDom(visibleSelectors, { width = 1280 } = {}, fn) {
    const previousWindow = globalThis.window;
    const previousDocument = globalThis.document;
    const previousElement = globalThis.Element;

    class FakeElement {}

    const elementMap = new Map();
    for (const selector of visibleSelectors) {
        const el = createVisibleElement([selector]);
        Object.setPrototypeOf(el, FakeElement.prototype);
        elementMap.set(selector, el);
    }

    globalThis.Element = FakeElement;
    globalThis.window = {
        innerWidth: width,
        getComputedStyle() {
            return { display: 'block', visibility: 'visible' };
        },
    };
    globalThis.document = {
        querySelector(selector) {
            if (elementMap.has(selector)) {
                return elementMap.get(selector);
            }
            for (const part of selector.split(',').map((s) => s.trim())) {
                if (elementMap.has(part)) {
                    return elementMap.get(part);
                }
            }
            return null;
        },
    };

    try {
        return fn();
    } finally {
        globalThis.window = previousWindow;
        globalThis.document = previousDocument;
        globalThis.Element = previousElement;
    }
}

test('faculty quick tour defines all five sidebar routes in canonical order and has no stale copy', () => {
    const facultySteps = ROLE_STEP_DEFINITIONS.faculty;
    const sidebarSteps = facultySteps.filter((step) => step.desktopOnly && step.selector.startsWith('.fi-sidebar-nav'));

    assert.deepEqual(
        sidebarSteps.map((step) => step.popover.title),
        ['Overview', 'My schedule', 'Academic calendar', 'My availability', 'Class list & grades'],
    );

    assert.deepEqual(
        sidebarSteps.map((step) => step.selector),
        [
            '.fi-sidebar-nav a[href*="/admin/faculty-overview"]',
            '.fi-sidebar-nav a[href*="/admin/faculty-schedule"]',
            '.fi-sidebar-nav a[href*="/admin/faculty-academic-calendar"]',
            '.fi-sidebar-nav a[href*="/admin/my-availability"]',
            '.fi-sidebar-nav a[href*="/admin/faculty-grade-roster"]',
        ],
    );

    const allText = JSON.stringify(ROLE_STEP_DEFINITIONS).toLowerCase();
    for (const retiredTerm of ['view masterlist', 'paste grades', 'grade roster', 'specific hours set']) {
        assert.equal(allText.includes(retiredTerm), false, `Found retired phrase "${retiredTerm}" in Quick Tour`);
    }
});

test('registrar Students Record step aligns with unified class grades wording', () => {
    const step = ROLE_STEP_DEFINITIONS.registrar.find((item) => item.popover.title === 'Students Record');
    assert.ok(step);
    assert.match(step.popover.description, /submitted class grades/i);
});

test('buildSteps("faculty") resolves Overview landmarks on desktop and skips other-page steps', () => {
    const visible = [
        '[data-tala-workspace="faculty"] [data-tala-brand-person]',
        '.fi-sidebar-nav a[href*="/admin/faculty-overview"]',
        '.fi-sidebar-nav a[href*="/admin/faculty-schedule"]',
        '.fi-sidebar-nav a[href*="/admin/faculty-academic-calendar"]',
        '.fi-sidebar-nav a[href*="/admin/my-availability"]',
        '.fi-sidebar-nav a[href*="/admin/faculty-grade-roster"]',
        '[aria-labelledby="faculty-needs-action-heading"]',
        '.tala-faculty-overview-calendar',
        '#fi-main-content',
        '.fi-user-menu-trigger',
    ];

    const steps = withDom(visible, { width: 1280 }, () => buildSteps('faculty'));
    assert.deepEqual(
        steps.map((step) => step.popover.title),
        [
            'Faculty Workspace',
            'Overview',
            'My schedule',
            'Academic calendar',
            'My availability',
            'Class list & grades',
            'Needs your action',
            'Weekly schedule',
            'Teaching workspace',
            'Profile & Quick tour',
        ],
    );
});

test('buildSteps("faculty") highlights page-specific Class list & grades, native grade sheet, and Import wizard surfaces when present', () => {
    const indexSteps = withDom(
        ['.faculty-class-worklist .fi-ta', '#fi-main-content', '.fi-user-menu-trigger'],
        { width: 1280 },
        () => buildSteps('faculty'),
    );
    assert.ok(indexSteps.some((step) => step.popover.title === 'Your classes'));
    assert.equal(indexSteps.some((step) => step.popover.title === 'Class grade sheet'), false);

    const detailSteps = withDom(
        ['.faculty-roster-detail-shell .fi-ta', '#fi-main-content', '.fi-user-menu-trigger'],
        { width: 1280 },
        () => buildSteps('faculty'),
    );
    assert.ok(detailSteps.some((step) => step.popover.title === 'Class grade sheet'));

    const importSteps = withDom(
        ['.tala-import-workspace', '#fi-main-content', '.fi-user-menu-trigger'],
        { width: 1280 },
        () => buildSteps('faculty'),
    );
    assert.ok(importSteps.some((step) => step.popover.title === 'Import grades wizard'));
});

test('buildSteps("faculty") uses mobile navigation step below 1024px', () => {
    const steps = withDom(
        [
            '[data-tala-workspace="faculty"] [data-tala-brand-person]',
            '.fi-layout-sidebar-toggle-btn',
            '#fi-main-content',
            '.fi-user-menu-trigger',
        ],
        { width: 375 },
        () => buildSteps('faculty'),
    );

    const titles = steps.map((step) => step.popover.title);
    assert.ok(titles.includes('Faculty navigation'));
    assert.equal(titles.includes('Overview'), false);
    assert.equal(titles.includes('Academic calendar'), false);
});
