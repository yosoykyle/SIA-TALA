@props([
    'inspectorId',
    'overviewId',
    'editable' => false,
    'isOfficial' => false,
    'isTermClosed' => false,
    'isSuperseded' => false,
    'hasAvailabilityData' => false,
    'scheduleContext' => [],
])

@php
    $idBase = $overviewId . '-drawer';
@endphp

<template x-teleport="body">
<div
    class="tala-inspector-layer"
    x-cloak
    x-show="inspectorOpen && selectedMeeting"
    x-on:keydown.escape.window="if (inspectorOpen && !isSavingEdit && !isExpandingAvailability) { closeInspector(); }"
    aria-live="off"
>
    <div
        class="tala-inspector-backdrop"
        x-show="inspectorOpen && selectedMeeting"
        x-transition:enter="tala-fade-enter"
        x-transition:enter-start="is-start"
        x-transition:enter-end="is-end"
        x-transition:leave="tala-fade-leave"
        x-transition:leave-start="is-start"
        x-transition:leave-end="is-end"
        x-on:click="if (!isSavingEdit && !isExpandingAvailability) { closeInspector(); }"
        aria-hidden="true"
    ></div>

    <aside
        id="{{ $inspectorId }}"
        x-ref="inspectorDrawer"
        class="tala-inspector-drawer"
        role="dialog"
        aria-modal="true"
        aria-labelledby="{{ $idBase }}-heading"
        tabindex="-1"
        x-show="inspectorOpen && selectedMeeting"
        x-transition:enter="tala-drawer-enter"
        x-transition:enter-start="is-start"
        x-transition:enter-end="is-end"
        x-transition:leave="tala-drawer-leave"
        x-transition:leave-start="is-start"
        x-transition:leave-end="is-end"
        x-on:keydown.tab="trapInspectorFocus($event)"
    >
        <header class="tala-inspector-drawer__header">
            <div class="tala-inspector-drawer__title-group">
                <div class="tala-inspector-drawer__badges">
                    <strong class="tala-inspector-drawer__code" x-text="selectedMeeting?.courseCode"></strong>
                    <span
                        class="tala-timetable-component-badge"
                        :class="meetingBadge(selectedMeeting) === 'LAB' ? 'is-lab' : 'is-lec'"
                        x-text="meetingBadge(selectedMeeting)"
                    ></span>
                    <template x-if="selectedMeeting?.isLateImpact">
                        <span class="tala-timetable-late-badge">Late impact</span>
                    </template>
                    <template x-if="selectedMeeting?.activeSubstitution">
                        <span
                            class="tala-timetable-sub-badge"
                            :class="selectedMeeting.activeSubstitution.role === 'substitute' ? 'is-covering' : 'is-covered'"
                            x-text="selectedMeeting.activeSubstitution.role === 'substitute' ? 'Substituting' : (selectedMeeting.activeSubstitution.role === 'leaving' ? 'Covered by sub' : 'Sub: ' + selectedMeeting.activeSubstitution.substitute_name)"
                        ></span>
                    </template>
                    <template x-if="selectedMeeting?.isPinned">
                        <span class="tala-inspector-pinned-pill">
                            <x-filament::icon icon="heroicon-m-lock-closed" aria-hidden="true" />
                            <span>Locked</span>
                        </span>
                    </template>
                </div>
                <h2 id="{{ $idBase }}-heading" x-ref="inspectorHeading" data-inspector-heading tabindex="-1" class="tala-inspector-drawer__title" x-text="selectedMeeting?.courseTitle || selectedMeeting?.courseCode || 'Class details'"></h2>
                <p class="tala-inspector-drawer__subtitle" x-show="selectedClassLabel(selectedMeeting) !== ''" x-text="selectedClassLabel(selectedMeeting)"></p>
            </div>

            <button
                type="button"
                x-ref="inspectorCloseBtn"
                data-inspector-close
                class="tala-inspector-drawer__close"
                x-on:click="if (!isSavingEdit && !isExpandingAvailability) { closeInspector(); }"
                x-bind:disabled="isSavingEdit || isExpandingAvailability"
                aria-label="Close class inspector"
                title="Close (Esc)"
            >
                <x-filament::icon icon="heroicon-m-x-mark" aria-hidden="true" />
            </button>
        </header>

        <div class="tala-inspector-drawer__body">
            <template x-if="selectedMeeting?.activeSubstitution">
                <div class="tala-meeting-substitution-callout mb-3" role="status">
                    <div class="tala-meeting-substitution-callout__head">
                        <span
                            class="tala-timetable-sub-badge"
                            :class="selectedMeeting.activeSubstitution.role === 'substitute' ? 'is-covering' : 'is-covered'"
                            x-text="selectedMeeting.activeSubstitution.role === 'substitute' ? 'Substituting' : (selectedMeeting.activeSubstitution.role === 'leaving' ? 'Covered by sub' : 'Temporary sub')"
                        ></span>
                        <span
                            class="tala-meeting-substitution-callout__dates tabular-nums"
                            x-text="selectedMeeting.activeSubstitution.date_range + (selectedMeeting.activeSubstitution.is_active_today ? ' · Active now' : ' · Scheduled')"
                        ></span>
                    </div>
                    <p class="tala-meeting-substitution-callout__summary">
                        <template x-if="selectedMeeting.activeSubstitution.role === 'substitute'">
                            <span>Substituting for <strong x-text="selectedMeeting.activeSubstitution.original_name || 'assigned teacher'"></strong></span>
                        </template>
                        <template x-if="selectedMeeting.activeSubstitution.role !== 'substitute'">
                            <span>Temporary substitute: <strong x-text="selectedMeeting.activeSubstitution.substitute_name"></strong></span>
                        </template>
                    </p>
                    <p class="tala-meeting-substitution-callout__reason" x-show="selectedMeeting.activeSubstitution.reason" x-text="'Reason: ' + selectedMeeting.activeSubstitution.reason"></p>
                </div>
            </template>
            <dl class="tala-inspector-facts">
                <div class="tala-inspector-facts__row tala-inspector-facts__schedule">
                    <dt>Schedule</dt>
                    <dd class="tala-inspector-facts__schedule-val">
                        <strong class="tala-inspector-facts__when">
                            <span x-text="selectedMeeting?.dayLabel"></span> · <span x-text="selectedMeeting?.time"></span>
                        </strong>
                        <span class="tala-inspector-facts__when-meta">
                            <template x-if="selectedMeeting?.duration">
                                <span x-text="selectedMeeting?.duration"></span>
                            </template>
                            <template x-if="(selectedMeeting?.meetingCount || 1) > 1">
                                <span>Session <span x-text="selectedMeeting?.meetingSequence || 1"></span> of <span x-text="selectedMeeting?.meetingCount"></span></span>
                            </template>
                        </span>
                    </dd>
                </div>

                <div class="tala-inspector-facts__row" x-show="selectedClassLabel(selectedMeeting) !== ''">
                    <dt>Section</dt>
                    <dd x-text="selectedClassLabel(selectedMeeting)"></dd>
                </div>

                <div class="tala-inspector-facts__row">
                    <dt>Teacher</dt>
                    <dd class="tala-inspector-facts__teacher">
                        <span x-text="selectedMeeting?.faculty || 'Unassigned'"></span>
                        <template x-if="selectedMeeting?.facultyId && availabilityForFaculty(selectedMeeting.facultyId) && (availabilityForFaculty(selectedMeeting.facultyId).status === 'NoResponse' || !availabilityForFaculty(selectedMeeting.facultyId).hasDeclaration)">
                            <span class="tala-availability-badge is-no-response">No response</span>
                        </template>
                    </dd>
                </div>

                <div class="tala-inspector-facts__row">
                    <dt>Room &amp; delivery</dt>
                    <dd x-text="inspectorLocationLine(selectedMeeting)"></dd>
                </div>

                <div class="tala-inspector-facts__row">
                    <dt>Status</dt>
                    <dd>
                        <span
                            class="tala-inspector-status-pill"
                            :class="inspectorStatusInfo(selectedMeeting).tone"
                            x-text="inspectorStatusInfo(selectedMeeting).label"
                        ></span>
                    </dd>
                </div>
            </dl>

            @if (! $editable && $hasAvailabilityData)
                <template x-if="selectedMeeting?.facultyId && availabilityForFaculty(selectedMeeting.facultyId)">
                    <div class="tala-availability-summary">
                        <div class="tala-availability-summary__head">
                            <span class="tala-availability-summary__title">Declared availability</span>
                            <span
                                class="tala-availability-badge"
                                :class="availabilityForFaculty(selectedMeeting.facultyId).status === 'NoResponse' || !availabilityForFaculty(selectedMeeting.facultyId).hasDeclaration ? 'is-no-response' : (availabilityForFaculty(selectedMeeting.facultyId).mode === 'cannot_teach' ? 'is-blocked' : 'is-ready')"
                                x-text="availabilityForFaculty(selectedMeeting.facultyId).status === 'NoResponse' || !availabilityForFaculty(selectedMeeting.facultyId).hasDeclaration ? 'No response' : (availabilityForFaculty(selectedMeeting.facultyId).mode === 'cannot_teach' ? 'Unavailable' : 'Recorded')"
                            ></span>
                        </div>
                        <p class="tala-availability-summary__line" x-text="availabilityForFaculty(selectedMeeting.facultyId).declaredSummary"></p>
                        <template x-if="parsedFreeWindows(selectedMeeting.facultyId).length > 0">
                            <div class="tala-availability-windows">
                                <span class="tala-availability-windows__label">Free windows</span>
                                <ul class="tala-availability-days">
                                    <template x-for="win in parsedFreeWindows(selectedMeeting.facultyId)" :key="win.day + win.hours">
                                        <li class="tala-availability-days__item">
                                            <span class="tala-availability-days__day" x-text="win.day"></span>
                                            <span class="tala-availability-days__hours" x-text="win.hours"></span>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </template>
                    </div>
                </template>
            @endif

            <p x-cloak x-show="selectedMeeting && selectedMeeting.plottable === false" class="tala-inspector-warning">
                {{ $editable ? 'Meeting time is unavailable or invalid. Adjust the teaching calendar or pick another slot.' : 'Meeting time is unavailable or invalid.' }}
            </p>
            <p x-cloak x-show="selectedMeeting?.offGrid" class="tala-inspector-warning">
                {{ $editable ? 'This meeting is outside the recorded teaching window. Move it into an active teaching block.' : 'Outside the recorded teaching window.' }}
            </p>

            @if ($editable)
                <div class="tala-inspector-quick-actions">
                    <x-filament::button
                        type="button"
                        color="gray"
                        size="sm"
                        class="w-full justify-center"
                        x-bind:class="{ 'tala-inspector-btn--pinned': selectedMeeting?.isPinned }"
                        title="Keeps this class fixed to this day, time, room, and teacher if you regenerate."
                        x-on:click="togglePinSelected()"
                        x-bind:disabled="isSavingEdit || isExpandingAvailability || isTogglingPin"
                    >
                        <span class="inline-flex items-center gap-1.5">
                            <span class="tala-inspector-btn__icon" x-show="isTogglingPin" x-cloak><x-filament::loading-indicator class="h-4 w-4" aria-hidden="true" /></span>
                            <span class="tala-inspector-btn__icon" x-show="!isTogglingPin && selectedMeeting?.isPinned" x-cloak><x-filament::icon icon="heroicon-o-lock-open" class="h-4 w-4" aria-hidden="true" /></span>
                            <span class="tala-inspector-btn__icon" x-show="!isTogglingPin && !selectedMeeting?.isPinned"><x-filament::icon icon="heroicon-m-lock-closed" class="h-4 w-4" aria-hidden="true" /></span>
                            <span x-text="isTogglingPin ? 'Updating…' : (selectedMeeting?.isPinned ? 'Unlock slot' : 'Lock slot')">Lock slot</span>
                        </span>
                    </x-filament::button>

                    <x-filament::button
                        type="button"
                        color="gray"
                        size="sm"
                        icon="heroicon-o-arrows-pointing-out"
                        class="w-full justify-center"
                        x-on:click="startMoveOnGrid()"
                        x-bind:disabled="isSavingEdit || isExpandingAvailability || isTogglingPin"
                    >
                        Move on grid
                    </x-filament::button>
                    <p class="tala-inspector-pin-helper">Keeps this class fixed to this day, time, room, and teacher if you regenerate.</p>
                </div>

                <section class="tala-inspector-edit-card" aria-label="Edit schedule">
                    <header class="tala-inspector-edit-card__header">
                        <h3>Edit schedule</h3>
                        <span
                            id="{{ $idBase }}-slot-check"
                            class="tala-inspector-slot-check"
                            :class="evaluateProposedEdit().valid ? 'is-valid' : 'is-conflict'"
                            x-text="evaluateProposedEdit().valid ? 'Available' : 'Conflict'"
                        ></span>
                    </header>

                    <div
                        class="tala-inspector-conflict-alert"
                        role="alert"
                        x-cloak
                        x-show="selectedMeeting && !evaluateProposedEdit().valid"
                    >
                        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span x-text="evaluateProposedEdit().reason"></span>
                    </div>

                    <div class="tala-inspector-edit-grid">
                        <div class="tala-inspector-field">
                            <label for="{{ $idBase }}-day">Day</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select
                                    id="{{ $idBase }}-day"
                                    x-model.number="editForm.day"
                                    x-bind:disabled="isSavingEdit || isExpandingAvailability"
                                    required
                                    x-bind:aria-invalid="!evaluateProposedEdit().valid ? 'true' : 'false'"
                                    aria-describedby="{{ $idBase }}-slot-check"
                                >
                                    <template x-for="d in dayOptions" :key="d.value">
                                        <option :value="d.value" x-text="d.label"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="tala-inspector-field">
                            <label for="{{ $idBase }}-starts-at">Start time</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select
                                    id="{{ $idBase }}-starts-at"
                                    x-model="editForm.startsAt"
                                    x-bind:disabled="isSavingEdit || isExpandingAvailability"
                                    required
                                    x-bind:aria-invalid="!evaluateProposedEdit().valid ? 'true' : 'false'"
                                    aria-describedby="{{ $idBase }}-slot-check"
                                >
                                    <template x-for="slot in timeSlotOptions" :key="slot.value">
                                        <option :value="slot.value" x-text="timeSlotOptionLabel(slot)"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="tala-inspector-field" x-show="selectedMeeting && !isOnlineMeeting(selectedMeeting)">
                            <label for="{{ $idBase }}-room">Room (<span x-text="meetingBadge(selectedMeeting) === 'LAB' ? 'Lab' : 'Lecture'"></span>)</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select
                                    id="{{ $idBase }}-room"
                                    x-model="editForm.roomId"
                                    x-bind:disabled="isSavingEdit || isExpandingAvailability"
                                    x-bind:required="selectedMeeting && !isOnlineMeeting(selectedMeeting)"
                                    x-bind:aria-invalid="!evaluateProposedEdit().valid ? 'true' : 'false'"
                                    aria-describedby="{{ $idBase }}-slot-check"
                                >
                                    <template x-for="rm in compatibleRoomsFor(selectedMeeting)" :key="rm.id">
                                        <option :value="String(rm.id)" x-text="rm.code + (rm.name ? ' · ' + rm.name : '') + ' (' + rm.capacity + ' seats)'"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="tala-inspector-field" :class="{ 'is-full': selectedMeeting && isOnlineMeeting(selectedMeeting) }">
                            <label for="{{ $idBase }}-faculty">Qualified teacher</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select
                                    id="{{ $idBase }}-faculty"
                                    x-model="editForm.facultyId"
                                    x-bind:disabled="isSavingEdit || isExpandingAvailability"
                                    required
                                    x-bind:aria-invalid="!evaluateProposedEdit().valid ? 'true' : 'false'"
                                    aria-describedby="{{ $idBase }}-slot-check"
                                >
                                    <template x-for="teacher in qualifiedTeachersFor(selectedMeeting)" :key="teacher.id">
                                        <option :value="String(teacher.id)" x-text="teacherOptionLabel(teacher)"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>
                    </div>

                    <template x-if="availabilityForFaculty(editForm.facultyId)">
                        <div class="tala-availability-summary">
                            <div class="tala-availability-summary__head">
                                <span class="tala-availability-summary__title">Declared availability</span>
                                <span
                                    class="tala-availability-badge"
                                    :class="availabilityForFaculty(editForm.facultyId).status === 'NoResponse' || !availabilityForFaculty(editForm.facultyId).hasDeclaration ? 'is-no-response' : (availabilityForFaculty(editForm.facultyId).mode === 'cannot_teach' ? 'is-blocked' : 'is-ready')"
                                    x-text="availabilityForFaculty(editForm.facultyId).status === 'NoResponse' || !availabilityForFaculty(editForm.facultyId).hasDeclaration ? 'No response' : (availabilityForFaculty(editForm.facultyId).mode === 'cannot_teach' ? 'Unavailable' : 'Recorded')"
                                ></span>
                            </div>
                            <p class="tala-availability-summary__line" x-text="availabilityForFaculty(editForm.facultyId).declaredSummary"></p>
                            <template x-if="parsedFreeWindows(editForm.facultyId).length > 0">
                                <div class="tala-availability-windows">
                                    <span class="tala-availability-windows__label">Free windows</span>
                                    <ul class="tala-availability-days">
                                        <template x-for="win in parsedFreeWindows(editForm.facultyId)" :key="win.day + win.hours">
                                            <li class="tala-availability-days__item">
                                                <span class="tala-availability-days__day" x-text="win.day"></span>
                                                <span class="tala-availability-days__hours" x-text="win.hours"></span>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            </template>
                        </div>
                    </template>

                    <template x-if="selectedTeacherLoadSummary()">
                        <div class="tala-load-guard tala-load-guard--compact" :class="selectedTeacherLoadSummary().tone">
                            <div class="tala-load-guard__head">
                                <span class="tala-load-guard__title">Teaching load</span>
                                <span class="tala-load-guard__badge">
                                    <template x-if="selectedTeacherLoadSummary().limit !== null">
                                        <span>
                                            <span x-text="formatUnits(selectedTeacherLoadSummary().projected)"></span> / <span x-text="formatUnits(selectedTeacherLoadSummary().limit)"></span> units
                                            <template x-if="selectedTeacherLoadSummary().isOverloaded">
                                                <span> · Over by <span x-text="formatUnits(selectedTeacherLoadSummary().excess)"></span></span>
                                            </template>
                                            <template x-if="!selectedTeacherLoadSummary().isOverloaded">
                                                <span> · <span x-text="formatUnits(selectedTeacherLoadSummary().remaining)"></span> left</span>
                                            </template>
                                        </span>
                                    </template>
                                    <template x-if="selectedTeacherLoadSummary().limit === null">
                                        <span><span x-text="formatUnits(selectedTeacherLoadSummary().projected)"></span> units assigned</span>
                                    </template>
                                </span>
                            </div>
                            <template x-if="selectedTeacherLoadSummary().limit !== null">
                                <div
                                    class="tala-load-guard__track"
                                    role="progressbar"
                                    aria-label="Projected teaching load"
                                    aria-valuemin="0"
                                    :aria-valuenow="selectedTeacherLoadSummary().projected"
                                    :aria-valuemax="selectedTeacherLoadSummary().limit"
                                >
                                    <span class="tala-load-guard__fill" :style="{ width: selectedTeacherLoadSummary().percent + '%' }"></span>
                                </div>
                            </template>
                            <p class="tala-load-guard__alert" x-show="selectedTeacherLoadSummary().isOverloaded" x-cloak>
                                Exceeds teaching limit by <span x-text="formatUnits(selectedTeacherLoadSummary().excess)"></span> units. Approve a Load override in Step 3 (Faculty &amp; rooms) or choose another teacher.
                            </p>
                        </div>
                    </template>

                    <div class="tala-conflict-suggestions" x-cloak x-show="selectedMeeting && !evaluateProposedEdit().valid" role="region" aria-label="Conflict resolution suggestions">
                        <span x-show="suggestedFreeSlots(3).length > 0">Conflict-free slots you can switch to:</span>
                        <template x-for="slot in suggestedFreeSlots(3)" :key="slot.day + ':' + slot.start">
                            <button
                                type="button"
                                class="tala-conflict-suggestion-btn"
                                x-on:click="applySuggestedSlot(slot)"
                                :title="'Switch to ' + slot.fullDayLabel + ' ' + slot.timeLabel"
                            >
                                <span x-text="slot.dayLabel + ' · ' + slot.timeLabel"></span>
                            </button>
                        </template>
                        <span x-show="suggestedFreeSlots(3).length === 0">No open slots with this teacher and room. Try choosing another qualified teacher or room above.</span>
                    </div>

                    <div class="tala-availability-expand-panel" x-cloak x-show="canOfferAvailabilityExpansion()" role="region" aria-label="Move and expand teacher availability">
                        <p class="tala-availability-expand-panel__title">Move &amp; expand teacher's availability (outside original request)</p>
                        <p class="tala-availability-expand-panel__copy">No room, section, calendar, or teaching-load conflicts exist for this slot. Enter a reason to record the expansion and notify the teacher.</p>
                        <label for="{{ $idBase }}-expand-reason" class="tala-availability-expand-panel__label">Reason for expanding availability</label>
                        <textarea
                            id="{{ $idBase }}-expand-reason"
                            class="tala-availability-expand-panel__textarea"
                            rows="2"
                            maxlength="500"
                            required
                            x-model="expandAvailabilityReason"
                            placeholder="Explain why this slot is needed outside the teacher's declared request..."
                        ></textarea>
                        <x-filament::button
                            type="button"
                            color="warning"
                            size="sm"
                            class="w-full justify-center"
                            x-bind:disabled="expandAvailabilityReason.trim().length === 0 || isExpandingAvailability || isSavingEdit"
                            x-on:click="submitExpandAvailability()"
                        >
                            <span class="inline-flex items-center gap-2">
                                <x-filament::loading-indicator class="h-4 w-4" x-cloak x-show="isExpandingAvailability" aria-hidden="true" />
                                <span x-text="isExpandingAvailability ? 'Saving & expanding availability…' : 'Move & expand teacher\'s availability (outside original request)'">Move &amp; expand teacher's availability (outside original request)</span>
                            </span>
                        </x-filament::button>
                    </div>
                </section>
            @elseif ($isOfficial)
                <div class="tala-inspector-locked-notice">
                    <div>
                        <strong>Official timetable · Locked</strong>
                        <p>
                            @if ($isTermClosed)
                                This term is closed and archived.
                            @elseif ($isSuperseded)
                                This historical revision is locked for audit.
                            @else
                                Direct edits are disabled to protect enrolled students and faculty. Use <strong>Revise schedule</strong> for approved changes.
                            @endif
                        </p>
                    </div>
                    @if (! $isTermClosed && ! $isSuperseded && (! empty($scheduleContext['canReviseOfficial']) || ! empty($scheduleContext['reviseOfficialUrl'])))
                        <x-filament::button
                            type="button"
                            color="primary"
                            size="sm"
                            icon="heroicon-o-pencil-square"
                            x-on:click="reviseSelectedOfficialMeeting()"
                        >
                            Revise this class
                        </x-filament::button>
                    @endif
                </div>
            @endif
        </div>

        <footer class="tala-inspector-drawer__footer">
            @if ($editable)
                <x-filament::button
                    type="button"
                    color="gray"
                    size="sm"
                    x-bind:disabled="isSavingEdit || isExpandingAvailability"
                    x-on:click="closeInspector()"
                >
                    Cancel
                </x-filament::button>
                <x-filament::button
                    type="button"
                    color="primary"
                    size="sm"
                    x-bind:disabled="!evaluateProposedEdit().valid || isSavingEdit || isExpandingAvailability"
                    x-bind:aria-busy="isSavingEdit ? 'true' : 'false'"
                    x-on:click="submitInlineEdit()"
                >
                    <span class="inline-flex items-center gap-1.5">
                        <x-filament::loading-indicator class="h-4 w-4" x-cloak x-show="isSavingEdit" aria-hidden="true" />
                        <span x-show="!isSavingEdit" class="inline-flex"><x-filament::icon icon="heroicon-m-check" class="h-4 w-4" aria-hidden="true" /></span>
                        <span x-text="isSavingEdit ? 'Saving changes…' : 'Save schedule changes'">Save schedule changes</span>
                    </span>
                </x-filament::button>
            @else
                <x-filament::button
                    type="button"
                    color="gray"
                    size="sm"
                    x-on:click="closeInspector()"
                >
                    Close
                </x-filament::button>
            @endif
        </footer>
    </aside>
</div>
</template>
