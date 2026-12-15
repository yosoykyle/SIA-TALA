import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/tala-unsaved-changes.js', import.meta.url), 'utf8');

class FakeClassList {
    constructor(initial = []) {
        this.set = new Set(initial);
    }

    contains(cls) {
        return this.set.has(cls);
    }

    add(cls) {
        this.set.add(cls);
    }

    remove(cls) {
        this.set.delete(cls);
    }
}

class FakeElement extends EventTarget {
    constructor(tagName, { id = '', name = '', type = '', value = '', checked = false, classes = [], attrs = {}, textContent = '', disabled = false, readOnly = false } = {}) {
        super();
        this.tagName = tagName.toUpperCase();
        this.id = id;
        this.name = name;
        this.type = type;
        this.value = value;
        this.checked = checked;
        this.disabled = disabled;
        this.readOnly = readOnly;
        this.textContent = textContent;
        this.className = classes.join(' ');
        this.classList = new FakeClassList(classes);
        this.dataset = {};
        this.attributes = new Map(Object.entries(attrs));
        if (id) {
            this.attributes.set('id', id);
        }
        if (name) {
            this.attributes.set('name', name);
        }
        if (type) {
            this.attributes.set('type', type);
        }
        this.children = [];
        this.parentNode = null;
    }

    get firstChild() {
        return this.children[0] ?? null;
    }

    setAttribute(key, value) {
        this.attributes.set(key, String(value));
    }

    getAttribute(key) {
        return this.attributes.has(key) ? this.attributes.get(key) : null;
    }

    hasAttribute(key) {
        return this.attributes.has(key);
    }

    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }

    prepend(child) {
        child.parentNode = this;
        this.children.unshift(child);
        return child;
    }

    remove() {
        if (! this.parentNode) {
            return;
        }
        this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
        this.parentNode = null;
    }

    _matchesSelector(selector) {
        const trimmed = selector.trim();
        if (trimmed === 'input, textarea, select') {
            return this.tagName === 'INPUT' || this.tagName === 'TEXTAREA' || this.tagName === 'SELECT';
        }
        if (trimmed === 'form') {
            return this.tagName === 'FORM';
        }
        if (trimmed.startsWith('.')) {
            return trimmed.slice(1).split('.').every((cls) => this.classList.contains(cls));
        }
        if (trimmed.startsWith('[') && trimmed.endsWith(']')) {
            return this.hasAttribute(trimmed.slice(1, -1));
        }
        return this.tagName.toLowerCase() === trimmed.toLowerCase();
    }

    querySelectorAll(selector) {
        const matches = [];
        const walk = (node) => {
            for (const child of node.children) {
                if (child._matchesSelector(selector)) {
                    matches.push(child);
                }
                walk(child);
            }
        };
        walk(this);
        return matches;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null;
    }
}

function createHarness(pathname = '/admin/academics/programs') {
    const storageMap = new Map();
    const sessionStorage = {
        getItem: (key) => (storageMap.has(key) ? storageMap.get(key) : null),
        setItem: (key, value) => storageMap.set(key, String(value)),
        removeItem: (key) => storageMap.delete(key),
        clear: () => storageMap.clear(),
    };

    const root = new FakeElement('body');
    const document = new EventTarget();
    document.body = root;
    document.createElement = (tag) => new FakeElement(tag);
    document.querySelectorAll = (selector) => {
        if (selector === '.fi-modal form') {
            return root.querySelectorAll('.fi-modal').flatMap((m) => m.querySelectorAll('form'));
        }
        return root.querySelectorAll(selector);
    };
    document.querySelector = (selector) => document.querySelectorAll(selector)[0] ?? null;

    const window = new EventTarget();
    window.location = { pathname };
    window.sessionStorage = sessionStorage;

    runInNewContext(source, {
        window,
        document,
        Event,
        CustomEvent,
        Element: FakeElement,
        HTMLFormElement: FakeElement,
        HTMLInputElement: FakeElement,
        HTMLTextAreaElement: FakeElement,
        HTMLSelectElement: FakeElement,
    });

    const mountModal = ({ heading = 'Add Program', fields = [], open = true }) => {
        const modal = new FakeElement('div', { classes: open ? ['fi-modal', 'fi-modal-open'] : ['fi-modal'] });
        const headingEl = new FakeElement('h2', { classes: ['fi-modal-heading'], textContent: heading });
        const content = new FakeElement('div', { classes: ['fi-modal-content'] });
        const form = new FakeElement('form');

        const fieldMap = {};
        for (const spec of fields) {
            const el = new FakeElement(spec.tag ?? 'input', spec);
            form.appendChild(el);
            fieldMap[spec.id || spec.name] = el;
        }

        content.appendChild(form);
        modal.appendChild(headingEl);
        modal.appendChild(content);
        root.appendChild(modal);

        return { modal, content, form, fields: fieldMap };
    };

    return { window, document, root, storageMap, mountModal };
}

test('silently restores unsaved modal inputs on reopen with a quiet Clear notice and zero Save draft UI', () => {
    const h = createHarness('/admin/academics/programs');
    const first = h.mountModal({
        heading: 'Add Program',
        fields: [
            { id: 'mountedActions.0.data.course_code', type: 'text', value: '' },
            { id: 'mountedActions.0.data.title', type: 'text', value: '' },
        ],
    });

    h.window.initTalaModalDraftRecovery();

    first.fields['mountedActions.0.data.course_code'].value = 'BSIT-101';
    first.fields['mountedActions.0.data.title'].value = 'Information Technology';
    first.form.dispatchEvent(new Event('input', { bubbles: true }));

    // Simulate accidental close (modal DOM removed) and fresh reopen.
    first.modal.remove();
    const reopened = h.mountModal({
        heading: 'Add Program',
        fields: [
            { id: 'mountedActions.0.data.course_code', type: 'text', value: '' },
            { id: 'mountedActions.0.data.title', type: 'text', value: '' },
        ],
    });

    let inputEvents = 0;
    reopened.fields['mountedActions.0.data.course_code'].addEventListener('input', () => {
        inputEvents += 1;
    });

    h.window.initTalaModalDraftRecovery();

    assert.equal(reopened.fields['mountedActions.0.data.course_code'].value, 'BSIT-101');
    assert.equal(reopened.fields['mountedActions.0.data.title'].value, 'Information Technology');
    assert.equal(inputEvents, 1);

    const notice = reopened.modal.querySelector('[data-tala-modal-restored]');
    assert.ok(notice, 'expected quiet restored notice to be mounted');
    assert.ok(reopened.modal.querySelector('[data-tala-modal-clear]'), 'expected Clear button');
    assert.equal(notice.textContent.toLowerCase().includes('save draft'), false);
});

test('clicking Clear resets fields to initial snapshot, clears sessionStorage, and removes the notice', () => {
    const h = createHarness('/admin/academics/programs');
    const first = h.mountModal({
        heading: 'Edit Program',
        fields: [
            { id: 'data.code', type: 'text', value: 'BSIT' },
            { id: 'data.notes', tag: 'textarea', value: 'Original note' },
        ],
    });

    h.window.initTalaModalDraftRecovery();
    first.fields['data.notes'].value = 'Accidental edit';
    first.form.dispatchEvent(new Event('input', { bubbles: true }));
    assert.equal(h.storageMap.size, 1);

    first.modal.remove();
    const reopened = h.mountModal({
        heading: 'Edit Program',
        fields: [
            { id: 'data.code', type: 'text', value: 'BSIT' },
            { id: 'data.notes', tag: 'textarea', value: 'Original note' },
        ],
    });

    h.window.initTalaModalDraftRecovery();
    assert.equal(reopened.fields['data.notes'].value, 'Accidental edit');

    const clearBtn = reopened.modal.querySelector('[data-tala-modal-clear]');
    clearBtn.dispatchEvent(new Event('click', { bubbles: true }));

    assert.equal(reopened.fields['data.notes'].value, 'Original note');
    assert.equal(h.storageMap.size, 0);
    assert.equal(reopened.modal.querySelector('[data-tala-modal-restored]'), null);
});

test('submitting the modal form clears sessionStorage so reopening starts clean', () => {
    const h = createHarness('/admin/registrar/admissions');
    const first = h.mountModal({
        heading: 'Record Note',
        fields: [{ id: 'data.remark', tag: 'textarea', value: '' }],
    });

    h.window.initTalaModalDraftRecovery();
    first.fields['data.remark'].value = 'Verified birth certificate';
    first.form.dispatchEvent(new Event('input', { bubbles: true }));
    assert.equal(h.storageMap.size, 1);

    first.form.dispatchEvent(new Event('submit', { bubbles: true }));
    assert.equal(h.storageMap.size, 0);

    first.modal.remove();
    const reopened = h.mountModal({
        heading: 'Record Note',
        fields: [{ id: 'data.remark', tag: 'textarea', value: '' }],
    });
    h.window.initTalaModalDraftRecovery();

    assert.equal(reopened.fields['data.remark'].value, '');
    assert.equal(reopened.modal.querySelector('[data-tala-modal-restored]'), null);
});

test('cross-record initialSnapshot isolation prevents Record A edits from leaking onto Record B', () => {
    const h = createHarness('/admin/academics/programs');
    const recordA = h.mountModal({
        heading: 'Edit Program',
        fields: [
            { id: 'data.program_code', type: 'text', value: 'BSIT' },
            { id: 'data.title', type: 'text', value: 'IT' },
        ],
    });

    h.window.initTalaModalDraftRecovery();
    recordA.fields['data.title'].value = 'IT Revised';
    recordA.form.dispatchEvent(new Event('input', { bubbles: true }));
    assert.equal(h.storageMap.size, 1);

    recordA.modal.remove();
    const recordB = h.mountModal({
        heading: 'Edit Program',
        fields: [
            { id: 'data.program_code', type: 'text', value: 'BSCS' },
            { id: 'data.title', type: 'text', value: 'Computer Science' },
        ],
    });

    h.window.initTalaModalDraftRecovery();

    assert.equal(recordB.fields['data.program_code'].value, 'BSCS');
    assert.equal(recordB.fields['data.title'].value, 'Computer Science');
    assert.equal(recordB.modal.querySelector('[data-tala-modal-restored]'), null);
    assert.equal(h.storageMap.size, 0);
});

test('excludes sensitive and non-editable fields while preserving legitimate code fields', () => {
    const h = createHarness('/admin/system/users');
    const first = h.mountModal({
        heading: 'Update User',
        fields: [
            { id: 'data.course_code', type: 'text', value: '' },
            { id: 'data.password', type: 'password', value: '' },
            { id: 'data.otp_code', type: 'text', value: '' },
            { id: 'data.recovery_code', type: 'text', value: '' },
            { id: 'data.one_time', type: 'text', value: '', attrs: { autocomplete: 'one-time-code' } },
            { id: 'data.attachment', type: 'file', value: '' },
            { id: 'data.csrf_hidden', type: 'hidden', value: 'xyz' },
            { id: 'data.locked_field', type: 'text', value: 'readonly-val', readOnly: true },
        ],
    });

    h.window.initTalaModalDraftRecovery();

    first.fields['data.course_code'].value = 'CS-201';
    first.fields['data.password'].value = 'SuperSecret123!';
    first.fields['data.otp_code'].value = '123456';
    first.fields['data.recovery_code'].value = 'REC-9999';
    first.fields['data.one_time'].value = '654321';
    first.fields['data.attachment'].value = 'C:\\fakepath\\id.pdf';
    first.form.dispatchEvent(new Event('input', { bubbles: true }));

    const storedJson = Array.from(h.storageMap.values())[0];
    assert.ok(storedJson, 'expected sessionStorage payload for legitimate field');
    assert.ok(storedJson.includes('CS-201'));
    assert.equal(storedJson.includes('SuperSecret123!'), false);
    assert.equal(storedJson.includes('123456'), false);
    assert.equal(storedJson.includes('REC-9999'), false);
    assert.equal(storedJson.includes('654321'), false);
    assert.equal(storedJson.includes('id.pdf'), false);
    assert.equal(storedJson.includes('readonly-val'), false);
});
