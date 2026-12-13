import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/tala-unsaved-changes.js', import.meta.url), 'utf8');

function createDomHarness() {
    class ClassList {
        #set = new Set();
        constructor(el) {
            this.el = el;
        }
        syncFromString(value) {
            this.#set = new Set(String(value || '').split(/\s+/).filter(Boolean));
        }
        toString() {
            return Array.from(this.#set).join(' ');
        }
        add(...tokens) {
            tokens.forEach((t) => t && this.#set.add(t));
            this.el._rawClassName = this.toString();
        }
        remove(...tokens) {
            tokens.forEach((t) => this.#set.delete(t));
            this.el._rawClassName = this.toString();
        }
        contains(token) {
            return this.#set.has(token);
        }
    }

    function matchesSingleSelector(el, selector) {
        const trimmed = selector.trim();
        if (!trimmed) return false;

        if (trimmed === 'textarea[maxlength]') {
            return el.tagName === 'TEXTAREA' && el.hasAttribute('maxlength');
        }
        if (trimmed === '[data-tala-char-limit]') {
            return el.hasAttribute('data-tala-char-limit');
        }
        if (trimmed === '[data-tala-char-hint]') {
            return el.hasAttribute('data-tala-char-hint');
        }
        if (trimmed === '[data-tala-char-live]') {
            return el.hasAttribute('data-tala-char-live');
        }
        if (trimmed.startsWith('.')) {
            const parts = trimmed.slice(1).split('.');
            return parts.every((cls) => el.classList.contains(cls));
        }
        return el.tagName.toLowerCase() === trimmed.toLowerCase();
    }

    function matchesSelector(el, selectorList) {
        return selectorList.split(',').some((part) => matchesSingleSelector(el, part));
    }

    class Element extends EventTarget {
        constructor(tagName = 'div') {
            super();
            this.tagName = tagName.toUpperCase();
            this.children = [];
            this.parentNode = null;
            this.attributes = new Map();
            this.dataset = {};
            this.style = {};
            this._rawClassName = '';
            this.classList = new ClassList(this);
            this._textContent = '';
            this.value = '';
            this.type = '';
        }

        get id() {
            return this.attributes.get('id') ?? '';
        }
        set id(val) {
            if (val === null || val === undefined || val === '') {
                this.attributes.delete('id');
            } else {
                this.attributes.set('id', String(val));
            }
        }
        get className() {
            return this._rawClassName;
        }
        set className(val) {
            this._rawClassName = String(val ?? '');
            this.classList.syncFromString(this._rawClassName);
        }
        get textContent() {
            if (this.children.length === 0) return this._textContent;
            return this._textContent + this.children.map((c) => c.textContent).join('');
        }
        set textContent(val) {
            this.children = [];
            this._textContent = String(val ?? '');
        }
        get isConnected() {
            let cur = this;
            while (cur) {
                if (cur === document.body || cur === document.documentElement) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        get nextSibling() {
            if (!this.parentNode) return null;
            const idx = this.parentNode.children.indexOf(this);
            return idx >= 0 && idx + 1 < this.parentNode.children.length
                ? this.parentNode.children[idx + 1]
                : null;
        }
        get parentElement() {
            return this.parentNode;
        }
        setAttribute(name, value) {
            const strVal = String(value);
            this.attributes.set(name, strVal);
            if (name === 'class') {
                this.className = strVal;
            } else if (name.startsWith('data-')) {
                const camel = name
                    .slice(5)
                    .replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                this.dataset[camel] = strVal;
            }
        }
        getAttribute(name) {
            if (name === 'class') return this._rawClassName || null;
            return this.attributes.has(name) ? this.attributes.get(name) : null;
        }
        hasAttribute(name) {
            return this.attributes.has(name);
        }
        removeAttribute(name) {
            this.attributes.delete(name);
            if (name.startsWith('data-')) {
                const camel = name
                    .slice(5)
                    .replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                delete this.dataset[camel];
            }
        }
        appendChild(child) {
            if (child.parentNode) {
                child.remove();
            }
            child.parentNode = this;
            this.children.push(child);
            return child;
        }
        insertBefore(newNode, referenceNode) {
            if (!referenceNode) {
                return this.appendChild(newNode);
            }
            if (newNode.parentNode) {
                newNode.remove();
            }
            const idx = this.children.indexOf(referenceNode);
            if (idx === -1) {
                return this.appendChild(newNode);
            }
            newNode.parentNode = this;
            this.children.splice(idx, 0, newNode);
            return newNode;
        }
        remove() {
            if (!this.parentNode) return;
            const idx = this.parentNode.children.indexOf(this);
            if (idx !== -1) {
                this.parentNode.children.splice(idx, 1);
            }
            this.parentNode = null;
        }
        closest(selectorList) {
            let cur = this;
            while (cur) {
                if (matchesSelector(cur, selectorList)) return cur;
                cur = cur.parentNode;
            }
            return null;
        }
        querySelectorAll(selectorList) {
            const results = [];
            const walk = (node) => {
                for (const child of node.children) {
                    if (matchesSelector(child, selectorList)) {
                        results.push(child);
                    }
                    walk(child);
                }
            };
            walk(this);
            return results;
        }
        querySelector(selectorList) {
            return this.querySelectorAll(selectorList)[0] ?? null;
        }
    }

    class HTMLInputElement extends Element {
        constructor() {
            super('input');
            this.type = 'text';
        }
    }

    class HTMLTextAreaElement extends Element {
        constructor() {
            super('textarea');
        }
    }

    class HTMLFormElement extends Element {
        constructor() {
            super('form');
        }
    }

    class HTMLSelectElement extends Element {
        constructor() {
            super('select');
        }
    }

    const document = new EventTarget();
    document.documentElement = new Element('html');
    document.body = new Element('body');
    document.documentElement.appendChild(document.body);
    document.createElement = (tag) => {
        const lower = String(tag).toLowerCase();
        if (lower === 'input') return new HTMLInputElement();
        if (lower === 'textarea') return new HTMLTextAreaElement();
        if (lower === 'form') return new HTMLFormElement();
        if (lower === 'select') return new HTMLSelectElement();
        return new Element(tag);
    };
    document.querySelectorAll = (sel) => document.body.querySelectorAll(sel);
    document.querySelector = (sel) => document.body.querySelector(sel);
    document.getElementById = (id) => {
        const walk = (node) => {
            for (const child of node.children) {
                if (child.id === id) return child;
                const nested = walk(child);
                if (nested) return nested;
            }
            return null;
        };
        return walk(document.body);
    };

    const livewireHooks = new Map();
    const messageInterceptors = [];
    const window = new EventTarget();
    window.location = { pathname: '/admin/student-profiles/1' };
    window.Livewire = {
        hook(name, callback) {
            if (!livewireHooks.has(name)) {
                livewireHooks.set(name, []);
            }
            livewireHooks.get(name).push(callback);
        },
        interceptMessage(callback) {
            messageInterceptors.push(callback);
        },
    };

    class FakeMutationObserver {
        observe() {}
        disconnect() {}
    }

    runInNewContext(source, {
        window,
        document,
        Element,
        HTMLInputElement,
        HTMLTextAreaElement,
        HTMLFormElement,
        HTMLSelectElement,
        CustomEvent,
        MutationObserver: FakeMutationObserver,
        queueMicrotask,
    });

    const triggerLivewireMorph = async () => {
        for (const cb of livewireHooks.get('morph.updated') ?? []) {
            cb();
        }
        await Promise.resolve();
    };
    const triggerLivewireMessageSuccess = async () => {
        for (const interceptor of messageInterceptors) {
            interceptor({
                onSuccess: (cb) => cb({ onRender: (renderCb) => renderCb() }),
            });
        }
        await Promise.resolve();
    };

    const buildFilamentField = ({
        tag = 'textarea',
        id = 'data.notes',
        maxlength = '1000',
        dataLimit = null,
        noCounter = false,
        withLabel = true,
        hintText = null,
        initialValue = '',
        existingDescribedBy = null,
    } = {}) => {
        const wrapper = document.createElement('div');
        wrapper.className = 'fi-fo-field fi-fo-textarea-wrp';

        let labelCtn = null;
        if (withLabel) {
            const labelCol = document.createElement('div');
            labelCol.className = 'fi-fo-field-label-col';
            labelCtn = document.createElement('div');
            labelCtn.className = 'fi-fo-field-label-ctn';
            const label = document.createElement('label');
            label.className = 'fi-fo-field-label';
            label.textContent = 'Notes';
            labelCtn.appendChild(label);

            if (hintText) {
                const hintSchema = document.createElement('div');
                hintSchema.className = 'fi-sc fi-inline fi-align-end';
                hintSchema.textContent = hintText;
                labelCtn.appendChild(hintSchema);
            }

            labelCol.appendChild(labelCtn);
            wrapper.appendChild(labelCol);
        } else {
            const srLabel = document.createElement('label');
            srLabel.className = 'fi-fo-field-label fi-sr-only';
            srLabel.textContent = 'Hidden Notes';
            wrapper.appendChild(srLabel);
        }

        const contentCol = document.createElement('div');
        contentCol.className = 'fi-fo-field-content-col';
        const inputWrp = document.createElement('div');
        inputWrp.className = 'fi-input-wrp fi-fo-textarea';

        const control = document.createElement(tag);
        control.id = id;
        control.value = initialValue;
        if (maxlength !== null) {
            control.setAttribute('maxlength', String(maxlength));
        }
        if (dataLimit !== null) {
            control.setAttribute('data-tala-char-limit', String(dataLimit));
        }
        if (noCounter) {
            control.setAttribute('data-tala-no-counter', '');
        }
        if (existingDescribedBy) {
            control.setAttribute('aria-describedby', existingDescribedBy);
        }

        inputWrp.appendChild(control);
        contentCol.appendChild(inputWrp);
        wrapper.appendChild(contentCol);
        document.body.appendChild(wrapper);

        return { wrapper, labelCtn, contentCol, inputWrp, control };
    };

    return {
        document,
        window,
        buildFilamentField,
        triggerLivewireMorph,
        triggerLivewireMessageSuccess,
    };
}

test('auto-binds textarea[maxlength] and explicit [data-tala-char-limit] inputs while respecting data-tala-no-counter opt-out', () => {
    const h = createDomHarness();

    const textareaField = h.buildFilamentField({
        tag: 'textarea',
        id: 'data.evidence',
        maxlength: '1000',
        hintText: 'Optional',
    });
    const textInputField = h.buildFilamentField({
        tag: 'input',
        id: 'data.title',
        maxlength: '120',
        dataLimit: '120',
    });
    const optedOutField = h.buildFilamentField({
        tag: 'textarea',
        id: 'data.internal',
        maxlength: '500',
        noCounter: true,
    });

    h.window.initTalaCharCounters();

    const textareaBadge = textareaField.labelCtn.querySelector('.tala-char-counter');
    assert.ok(textareaBadge, 'textarea[maxlength] should get a counter badge');
    assert.equal(textareaBadge.textContent, '0 / 1,000');
    assert.equal(textareaBadge.getAttribute('data-tala-counter-state'), 'normal');
    assert.equal(textareaBadge.getAttribute('aria-hidden'), 'true');
    assert.equal(textareaField.labelCtn.querySelector('.fi-sc').textContent, 'Optional');

    const inputBadge = textInputField.labelCtn.querySelector('.tala-char-counter');
    assert.ok(inputBadge, 'explicit [data-tala-char-limit] input should still get a counter badge');
    assert.equal(inputBadge.textContent, '0 / 120');

    assert.equal(optedOutField.wrapper.querySelector('.tala-char-counter'), null);
    assert.equal(optedOutField.control.getAttribute('aria-describedby'), null);
});

test('renders hidden-label counters cleanly below the textarea wrapper and supports standalone textareas', () => {
    const h = createDomHarness();

    const hiddenLabelField = h.buildFilamentField({
        tag: 'textarea',
        id: 'data.hidden_notes',
        maxlength: '2000',
        withLabel: false,
    });

    const standaloneContainer = h.document.createElement('div');
    standaloneContainer.className = 'tala-availability-expand-panel';
    const standaloneTextarea = h.document.createElement('textarea');
    standaloneTextarea.id = 'expand-reason';
    standaloneTextarea.setAttribute('maxlength', '500');
    const afterBtn = h.document.createElement('button');
    standaloneContainer.appendChild(standaloneTextarea);
    standaloneContainer.appendChild(afterBtn);
    h.document.body.appendChild(standaloneContainer);

    h.window.initTalaCharCounters();

    assert.equal(hiddenLabelField.inputWrp.nextSibling.className, 'tala-char-counter-row');
    const belowBadge = hiddenLabelField.inputWrp.nextSibling.querySelector('.tala-char-counter');
    assert.equal(belowBadge.textContent, '0 / 2,000');
    assert.equal(belowBadge.classList.contains('tala-char-counter--below'), true);

    assert.equal(standaloneTextarea.nextSibling.className, 'tala-char-counter-row');
    assert.equal(standaloneTextarea.nextSibling.nextSibling, afterBtn);
    assert.equal(standaloneTextarea.nextSibling.querySelector('.tala-char-counter').textContent, '0 / 500');
});

test('shifts visual states at 90% warning and 100% danger and updates aria-live only on threshold crossings', () => {
    const h = createDomHarness();

    const field = h.buildFilamentField({
        id: 'data.evidence',
        maxlength: '1000',
        existingDescribedBy: 'existing-help-id',
    });

    h.window.initTalaCharCounters();
    // Re-running init must not duplicate aria-describedby tokens or SR nodes.
    h.window.initTalaCharCounters();

    const badge = field.labelCtn.querySelector('.tala-char-counter');
    const hintNodes = field.wrapper.querySelectorAll('[data-tala-char-hint]');
    const liveNodes = field.wrapper.querySelectorAll('[data-tala-char-live]');

    assert.equal(hintNodes.length, 1);
    assert.equal(liveNodes.length, 1);
    assert.equal(hintNodes[0].textContent, 'Maximum 1,000 characters.');
    assert.equal(field.control.getAttribute('aria-describedby'), 'existing-help-id data.evidence-tala-char-hint');
    assert.equal(liveNodes[0].getAttribute('aria-live'), 'polite');
    assert.equal(liveNodes[0].getAttribute('aria-atomic'), 'true');
    assert.equal(liveNodes[0].textContent, '');

    // Below 90% stays silent on live region.
    field.control.value = 'a'.repeat(899);
    field.control.dispatchEvent(new Event('input'));
    assert.equal(badge.getAttribute('data-tala-counter-state'), 'normal');
    assert.equal(badge.textContent, '899 / 1,000');
    assert.equal(liveNodes[0].textContent, '');

    // Crossing into >= 90% announces remaining characters once.
    field.control.value = 'a'.repeat(900);
    field.control.dispatchEvent(new Event('input'));
    assert.equal(badge.getAttribute('data-tala-counter-state'), 'warning');
    assert.equal(badge.textContent, '900 / 1,000 · 100 left');
    assert.equal(liveNodes[0].textContent, '100 characters remaining.');

    // Typing further within warning zone does NOT overwrite/spam live region.
    liveNodes[0].textContent = '';
    field.control.value = 'a'.repeat(950);
    field.control.dispatchEvent(new Event('input'));
    assert.equal(badge.getAttribute('data-tala-counter-state'), 'warning');
    assert.equal(badge.textContent, '950 / 1,000 · 50 left');
    assert.equal(liveNodes[0].textContent, '');

    // Reaching 100% switches to danger + Limit reached text cue and announces once.
    field.control.value = 'a'.repeat(1000);
    field.control.dispatchEvent(new Event('input'));
    assert.equal(badge.getAttribute('data-tala-counter-state'), 'danger');
    assert.equal(badge.textContent, '1,000 / 1,000 · Limit reached');
    assert.equal(liveNodes[0].textContent, 'Character limit of 1,000 reached.');

    // Deleting back to 999 crosses back into warning with singular grammar.
    field.control.value = 'a'.repeat(999);
    field.control.dispatchEvent(new Event('input'));
    assert.equal(badge.getAttribute('data-tala-counter-state'), 'warning');
    assert.equal(liveNodes[0].textContent, '1 character remaining.');

    // Deleting back below 90% clears live region silently, allowing future re-crossings to announce.
    field.control.value = 'a'.repeat(850);
    field.control.dispatchEvent(new Event('input'));
    assert.equal(badge.getAttribute('data-tala-counter-state'), 'normal');
    assert.equal(badge.textContent, '850 / 1,000');
    assert.equal(liveNodes[0].textContent, '');

    field.control.value = 'a'.repeat(910);
    field.control.dispatchEvent(new Event('change'));
    assert.equal(liveNodes[0].textContent, '90 characters remaining.');
});

test('re-syncs cleanly on Livewire morphs and modal re-opens without stale counts or detached badges', async () => {
    const h = createDomHarness();

    const field = h.buildFilamentField({
        id: 'mountedActionsData.0.evidence',
        maxlength: '1000',
        initialValue: 'x'.repeat(950),
    });

    h.window.initTalaCharCounters();
    const badge = field.labelCtn.querySelector('.tala-char-counter');
    const liveNode = field.wrapper.querySelector('[data-tala-char-live]');
    assert.equal(badge.getAttribute('data-tala-counter-state'), 'warning');
    assert.equal(badge.textContent, '950 / 1,000 · 50 left');
    assert.equal(liveNode.textContent, '');

    // Simulate Livewire morph resetting the reused modal textarea value and detaching badge/aria-describedby.
    field.control.value = '';
    field.control.removeAttribute('aria-describedby');
    badge.remove();

    await h.triggerLivewireMorph();

    const reattachedBadge = field.labelCtn.querySelector('.tala-char-counter');
    assert.ok(reattachedBadge, 'Livewire morph should re-attach badge if label container was morphed');
    assert.equal(reattachedBadge.getAttribute('data-tala-counter-state'), 'normal');
    assert.equal(reattachedBadge.textContent, '0 / 1,000');
    assert.equal(liveNode.textContent, '');
    assert.equal(field.control.getAttribute('aria-describedby'), 'mountedActionsData.0.evidence-tala-char-hint');

    // Simulate open-modal setting prefilled value via Alpine without firing input.
    field.control.value = 'y'.repeat(1000);
    h.window.dispatchEvent(new CustomEvent('open-modal'));
    assert.equal(reattachedBadge.getAttribute('data-tala-counter-state'), 'danger');
    assert.equal(reattachedBadge.textContent, '1,000 / 1,000 · Limit reached');

    // Simulate Livewire v4 interceptMessage onSuccess -> onRender resyncing a detached badge.
    field.control.value = 'z'.repeat(10);
    reattachedBadge.remove();
    await h.triggerLivewireMessageSuccess();
    const postInterceptBadge = field.labelCtn.querySelector('.tala-char-counter');
    assert.ok(postInterceptBadge, 'Livewire v4 interceptMessage should re-attach badge after onRender');
    assert.equal(postInterceptBadge.textContent, '10 / 1,000');
});
