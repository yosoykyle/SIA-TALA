<div class="tala-validation-summary-host" data-tala-validation-summary-host aria-hidden="true"></div>

@once
    <script data-navigate-once>
        (() => {
            if (window.__talaValidationSummaryInitialized) {
                return;
            }
            window.__talaValidationSummaryInitialized = true;

            const SUMMARY_ATTR = 'data-tala-validation-summary';
            const FOCUSABLE_SELECTOR = [
                '.fi-select-input-btn',
                'input:not([type="hidden"]):not([disabled])',
                'select:not([disabled])',
                'textarea:not([disabled])',
                '[role="switch"]:not([disabled])',
                '[role="combobox"]:not([disabled])',
                'button[aria-haspopup]:not([disabled])',
                'button:not([disabled])',
                '[tabindex]:not([tabindex="-1"])',
            ].join(', ');

            const prefersReducedMotion = () =>
                window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches ?? false;

            const escapeCss = (value) => {
                if (window.CSS && typeof window.CSS.escape === 'function') {
                    return window.CSS.escape(value);
                }

                return String(value).replace(/([^\w-])/g, '\\$1');
            };

            const isElementVisible = (el) => {
                if (! (el instanceof Element)) {
                    return false;
                }

                return ! el.closest('[inert], [aria-hidden="true"]') && el.getClientRects().length > 0;
            };

            const extractCleanLabel = (wrapper) => {
                const labelNode = wrapper?.querySelector('.fi-fo-field-label-content, .fi-fo-field-label');
                if (! labelNode) {
                    return '';
                }

                const clone = labelNode.cloneNode(true);
                if (clone instanceof Element) {
                    clone.querySelectorAll('.fi-fo-field-label-required-mark, sup').forEach((mark) => mark.remove());
                }

                return (clone.textContent ?? '').replace(/\*\s*$/, '').replace(/\s+/g, ' ').trim();
            };

            const resolveComponentRoot = (livewireId) => {
                if (livewireId) {
                    const exact = document.querySelector(`[wire\\:id="${escapeCss(livewireId)}"]`);
                    if (exact) {
                        return exact;
                    }
                }

                return document.querySelector('.fi-main, .fi-simple-main, .tala-auth-main, .fi-body');
            };

            const resolveTargetScope = (livewireId) => {
                const openModals = Array.from(document.querySelectorAll('.fi-modal.fi-modal-open'));
                const activeModal = openModals.length > 0 ? openModals[openModals.length - 1] : null;

                if (activeModal) {
                    const activeWizardStep = activeModal.querySelector('.fi-sc-wizard-step.fi-active');
                    if (activeWizardStep) {
                        return activeWizardStep;
                    }

                    const modalContent = activeModal.querySelector('.fi-modal-content');
                    if (modalContent) {
                        return modalContent;
                    }

                    return activeModal;
                }

                const root = resolveComponentRoot(livewireId);
                if (! root) {
                    return null;
                }

                const activeWizardStep = root.querySelector('.fi-sc-wizard-step.fi-active');
                if (activeWizardStep) {
                    return activeWizardStep;
                }

                const preferredForm = root.querySelector('form.fi-sc-form, form[wire\\:submit], .tala-auth-main form');
                if (preferredForm) {
                    return preferredForm;
                }

                return root.querySelector('.fi-sc-form, form') ?? root;
            };

            const findFieldWrapperForKey = (key, scope, root) => {
                const searchRoots = [scope, root].filter(Boolean);
                const escaped = escapeCss(key);
                const stripped = key.replace(/^(?:mountedActions|mountedTableActions)\.\d+\.data\.|^data\.|^form\./, '');
                const tail = stripped.split('.').pop() || stripped;

                for (const container of searchRoots) {
                    const directSelectors = [
                        `[id="${escaped}"]`,
                        `label[for="${escaped}"]`,
                        `[wire\\:model="${escaped}"]`,
                        `[wire\\:model\\.live="${escaped}"]`,
                        `[wire\\:model\\.blur="${escaped}"]`,
                        `[wire\\:model\\.defer="${escaped}"]`,
                    ];

                    for (const selector of directSelectors) {
                        const match = container.querySelector(selector);
                        const wrapper = match?.closest('[data-field-wrapper]');
                        if (wrapper) {
                            return wrapper;
                        }
                    }

                    for (const wrapper of container.querySelectorAll('[data-field-wrapper]')) {
                        if (! wrapper.querySelector('[data-validation-error]')) {
                            continue;
                        }

                        const label = wrapper.querySelector('label[for]');
                        const labelFor = label?.getAttribute('for') || '';
                        const control = wrapper.querySelector('[id], [wire\\:model], [wire\\:model\\.live], [wire\\:model\\.blur]');
                        const controlId = control?.getAttribute('id') || '';

                        if (
                            labelFor === key
                            || controlId === key
                            || (stripped !== '' && (labelFor.endsWith(`.${stripped}`) || controlId.endsWith(`.${stripped}`)))
                            || (tail !== '' && (labelFor.endsWith(`.${tail}`) || controlId.endsWith(`.${tail}`)))
                        ) {
                            return wrapper;
                        }
                    }
                }

                return null;
            };

            const expandAndFocusWrapper = (wrapper) => {
                if (! wrapper) {
                    return;
                }

                let node = wrapper;
                while (node) {
                    node.dispatchEvent(new CustomEvent('expand'));
                    node = node.parentNode;
                }

                window.requestAnimationFrame(() => {
                    window.requestAnimationFrame(() => {
                        wrapper.scrollIntoView({
                            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
                            block: 'center',
                            inline: 'nearest',
                        });

                        const control = Array.from(wrapper.querySelectorAll(FOCUSABLE_SELECTOR))
                            .find((candidate) => candidate.closest('[data-field-wrapper]') === wrapper && isElementVisible(candidate));

                        if (control instanceof HTMLElement) {
                            control.focus({ preventScroll: true });
                        }
                    });
                });
            };

            const clearSummaries = (livewireId = null, withinScope = null) => {
                const container = withinScope instanceof Element ? withinScope : document;
                container.querySelectorAll(`[${SUMMARY_ATTR}="true"]`).forEach((summary) => {
                    if (! livewireId || summary.getAttribute('data-livewire-id') === livewireId || withinScope) {
                        summary.remove();
                    }
                });
            };

            const createWarningIconSvg = () => {
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('class', 'tala-access-alert__icon');
                svg.setAttribute('viewBox', '0 0 24 24');
                svg.setAttribute('fill', 'none');
                svg.setAttribute('stroke', 'currentColor');
                svg.setAttribute('stroke-width', '1.75');
                svg.setAttribute('aria-hidden', 'true');

                const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                path.setAttribute('stroke-linecap', 'round');
                path.setAttribute('stroke-linejoin', 'round');
                path.setAttribute('d', 'M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z');
                svg.appendChild(path);

                return svg;
            };

            const createCloseIconSvg = () => {
                const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                svg.setAttribute('viewBox', '0 0 20 20');
                svg.setAttribute('fill', 'currentColor');
                svg.setAttribute('aria-hidden', 'true');

                const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                path.setAttribute('d', 'M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z');
                svg.appendChild(path);

                return svg;
            };

            const renderSummary = (detail) => {
                const payload = Array.isArray(detail) ? (detail[0] ?? {}) : (detail ?? {});
                const errors = Array.isArray(payload.errors) ? payload.errors : [];
                if (errors.length === 0) {
                    return;
                }

                const livewireId = payload.livewireId ? String(payload.livewireId) : '';
                const root = resolveComponentRoot(livewireId);
                const scope = resolveTargetScope(livewireId);
                if (! scope) {
                    return;
                }

                clearSummaries(livewireId || null, scope);

                const resolvedItems = errors.map((item) => {
                    const key = String(item?.key ?? '');
                    const message = String(item?.message ?? '').trim();
                    const wrapper = key !== '' ? findFieldWrapperForKey(key, scope, root) : null;
                    const domLabel = wrapper ? extractCleanLabel(wrapper) : '';
                    const label = domLabel || String(item?.label ?? '').trim();

                    return {
                        key,
                        label,
                        message,
                        wrapper,
                        isOrphan: wrapper === null,
                    };
                }).filter((item) => item.message !== '');

                if (resolvedItems.length === 0) {
                    return;
                }

                const orphanItems = resolvedItems.filter((item) => item.isOrphan);
                const linkedItems = resolvedItems.filter((item) => ! item.isOrphan);
                const isModalScope = Boolean(scope.closest('.fi-modal'));
                const isCompactAuthForm = ! isModalScope && Boolean(scope.closest('.tala-auth-main') || root?.closest('.tala-auth-main'));
                const allErrorsMapToVisibleFields = orphanItems.length === 0
                    && linkedItems.length > 0
                    && linkedItems.every((item) => isElementVisible(item.wrapper));

                if (isCompactAuthForm && allErrorsMapToVisibleFields) {
                    expandAndFocusWrapper(linkedItems[0].wrapper);

                    return;
                }

                const orderedItems = [...orphanItems, ...linkedItems];
                const totalCount = orderedItems.length;

                const alert = document.createElement('div');
                alert.className = 'tala-access-alert tala-access-alert--danger tala-validation-summary';
                alert.setAttribute('role', 'alert');
                alert.setAttribute('tabindex', '-1');
                alert.setAttribute(SUMMARY_ATTR, 'true');
                if (livewireId) {
                    alert.setAttribute('data-livewire-id', livewireId);
                }

                alert.appendChild(createWarningIconSvg());

                const content = document.createElement('div');
                content.className = 'tala-access-alert__content tala-validation-summary__content';

                const header = document.createElement('div');
                header.className = 'tala-validation-summary__header';

                const title = document.createElement('p');
                title.className = 'tala-access-alert__title';
                title.textContent = totalCount === 1
                    ? 'Please fix 1 issue before continuing'
                    : `Please fix ${totalCount} issues before continuing`;

                const dismissBtn = document.createElement('button');
                dismissBtn.type = 'button';
                dismissBtn.className = 'tala-validation-summary__dismiss';
                dismissBtn.setAttribute('aria-label', 'Dismiss validation summary');
                dismissBtn.appendChild(createCloseIconSvg());
                dismissBtn.addEventListener('click', () => {
                    alert.remove();
                    if (linkedItems[0]?.wrapper) {
                        expandAndFocusWrapper(linkedItems[0].wrapper);
                    }
                });

                header.appendChild(title);
                header.appendChild(dismissBtn);
                content.appendChild(header);

                const list = document.createElement('ul');
                list.className = 'tala-validation-summary__list';

                orderedItems.forEach((item) => {
                    const li = document.createElement('li');
                    li.className = item.isOrphan
                        ? 'tala-validation-summary__item is-orphan'
                        : 'tala-validation-summary__item';

                    if (item.wrapper) {
                        const jumpBtn = document.createElement('button');
                        jumpBtn.type = 'button';
                        jumpBtn.className = 'tala-validation-summary__jump';

                        if (item.label !== '' && item.label !== 'Form issue') {
                            const fieldSpan = document.createElement('span');
                            fieldSpan.className = 'tala-validation-summary__field';
                            fieldSpan.textContent = `${item.label}: `;
                            jumpBtn.appendChild(fieldSpan);
                        }

                        const msgSpan = document.createElement('span');
                        msgSpan.className = 'tala-validation-summary__msg';
                        msgSpan.textContent = item.message;
                        jumpBtn.appendChild(msgSpan);

                        jumpBtn.addEventListener('click', () => expandAndFocusWrapper(item.wrapper));
                        li.appendChild(jumpBtn);
                    } else {
                        const textWrap = document.createElement('span');
                        textWrap.className = 'tala-validation-summary__orphan-text';

                        if (item.label !== '' && item.label !== 'Form issue' && ! item.message.toLowerCase().includes(item.label.toLowerCase())) {
                            const fieldSpan = document.createElement('span');
                            fieldSpan.className = 'tala-validation-summary__field';
                            fieldSpan.textContent = `${item.label}: `;
                            textWrap.appendChild(fieldSpan);
                        }

                        const msgSpan = document.createElement('span');
                        msgSpan.className = 'tala-validation-summary__msg';
                        msgSpan.textContent = item.message;
                        textWrap.appendChild(msgSpan);

                        li.appendChild(textWrap);
                    }

                    list.appendChild(li);
                });

                content.appendChild(list);
                alert.appendChild(content);

                scope.prepend(alert);

                if (orphanItems.length > 0) {
                    window.requestAnimationFrame(() => {
                        alert.scrollIntoView({
                            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
                            block: 'center',
                            inline: 'nearest',
                        });
                        alert.focus({ preventScroll: true });
                    });
                }
            };

            window.addEventListener('tala-validation-errors', (event) => {
                window.requestAnimationFrame(() => {
                    window.requestAnimationFrame(() => {
                        renderSummary(event.detail);
                    });
                });
            });

            window.addEventListener('close-modal', () => {
                document.querySelectorAll(`.fi-modal [${SUMMARY_ATTR}="true"]`).forEach((node) => node.remove());
            });
            window.addEventListener('close-modal-quietly', () => {
                document.querySelectorAll(`.fi-modal [${SUMMARY_ATTR}="true"]`).forEach((node) => node.remove());
            });
            document.addEventListener('livewire:navigated', () => clearSummaries());

            document.addEventListener('livewire:init', () => {
                window.Livewire?.hook('commit', ({ component, commit, succeed }) => {
                    const componentId = component?.id ? String(component.id) : null;
                    const hadCalls = Array.isArray(commit?.calls) && commit.calls.length > 0;

                    succeed(({ snapshot, effect }) => {
                        const dispatches = Array.isArray(effect?.dispatches) ? effect.dispatches : [];
                        const dispatchedValidation = dispatches.some((d) => d?.name === 'tala-validation-errors');
                        if (dispatchedValidation) {
                            return;
                        }

                        try {
                            const parsed = typeof snapshot === 'string' ? JSON.parse(snapshot) : snapshot;
                            const errors = parsed?.memo?.errors;
                            const hasMemoErrors = Boolean(errors && typeof errors === 'object' && Object.keys(errors).length > 0);
                            if (! hasMemoErrors && hadCalls && componentId) {
                                clearSummaries(componentId);
                            }
                        } catch {
                            // Ignore snapshot parsing issues.
                        }
                    });
                });
            });
        })();
    </script>
@endonce
