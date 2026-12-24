@props([
    'presentation',
    'focused' => false,
    'controlled' => false,
    'embedded' => false,
    'nativeDetails' => false,
    'showWindow' => true,
    'interactive' => false,
    'editable' => false,
    'isOfficial' => false,
    'hideFaculty' => false,
    'scheduleContext' => [],
    'initialView' => 'whole',
    'initialFormat' => 'week',
    'initialEntity' => '',
    'initialProgram' => '',
    'initialYear' => '',
    'initialSearch' => '',
    'serverFilterSyncVersion' => 0,
    'overviewId' => null,
])
@php
    $overviewId = $overviewId ?: str_replace('.', '-', uniqid('timetable-overview-', true));
    $inspectorId = $overviewId.'-inspector';
    $renderMeetings = $interactive
        ? ($presentation['allMeetings'] ?? $presentation['meetings'] ?? [])
        : ($presentation['meetings'] ?? []);
    $gridSlots = $presentation['gridSlots'] ?? [];

    $courseComponentSets = [];
    foreach ($renderMeetings as $rm) {
        $ck = strtoupper(trim((string) ($rm['courseCode'] ?? $rm['courseTitle'] ?? '')));
        $cb = strtoupper(trim((string) ($rm['componentBadge'] ?? (($rm['component'] ?? '') === 'Laboratory' ? 'LAB' : 'LEC'))));
        if ($ck !== '' && $cb !== '') {
            $courseComponentSets[$ck][$cb] = true;
        }
    }

    $resolvedInitialView = in_array($initialView, ['whole', 'section', 'faculty', 'room'], true)
        ? $initialView
        : ($interactive ? 'section' : 'whole');

    $activeDayNumbers = collect($presentation['days'] ?? [])
        ->pluck('number')
        ->map(fn ($n): int => (int) $n)
        ->values()
        ->all();
    $activeDayCount = count($activeDayNumbers);
    $sharedFullWidthBreaks = [];
    $sharedBreakKeys = [];

    if ($activeDayCount > 1 && ! empty($presentation['blockedPeriods'])) {
        $groupedBreaks = collect($presentation['blockedPeriods'])->groupBy(
            fn (array $period): string => ($period['start'] ?? '').'-'.($period['end'] ?? '').'-'.($period['label'] ?? ''),
        );

        foreach ($groupedBreaks as $breakKey => $group) {
            $coveredDays = $group->pluck('day')->map(fn ($n): int => (int) $n)->unique()->values()->all();
            if (count(array_intersect($activeDayNumbers, $coveredDays)) === $activeDayCount) {
                $first = $group->first();
                $isMiddayBreak = ($first['label'] ?? '') === 'Approved break'
                    && isset($first['start'], $first['end'])
                    && (int) $first['start'] >= 660
                    && (int) $first['end'] <= 870;

                $breakTime = (string) ($first['time'] ?? '');
                [$bStart, $bEnd] = array_pad(explode('–', $breakTime, 2), 2, '');
                $bStartMeridiem = \Illuminate\Support\Str::afterLast($bStart, ' ');
                $bEndMeridiem = \Illuminate\Support\Str::afterLast($bEnd, ' ');
                $compactBreakTime = ($bStartMeridiem !== '' && $bStartMeridiem === $bEndMeridiem)
                    ? \Illuminate\Support\Str::beforeLast($bStart, ' ').'–'.$bEnd
                    : $breakTime;

                $sharedFullWidthBreaks[] = [
                    ...$first,
                    'displayLabel' => $isMiddayBreak ? 'Lunch break' : ($first['label'] ?? 'Break'),
                    'compactTime' => $compactBreakTime,
                ];
                $sharedBreakKeys[$breakKey] = true;
            }
        }
    }
@endphp

<section
    {{ $attributes->class([
        'tala-timetable',
        'tala-timetable-focused' => $focused,
        'tala-timetable-interactive' => $interactive,
        'tala-timetable-editable' => $editable,
        'tala-timetable-official' => $isOfficial,
    ]) }}
    x-data="{
        mode: {{ \Illuminate\Support\Js::from($interactive && $initialFormat === 'list' ? 'list' : 'weekly') }},
        selected: null,
        inspectorId: {{ \Illuminate\Support\Js::from($inspectorId) }},
        inspectorOpen: false,
        inspectorReturnEl: null,
        interactive: {{ \Illuminate\Support\Js::from((bool) $interactive) }},
        editable: {{ \Illuminate\Support\Js::from((bool) $editable) }},
        isOfficial: {{ \Illuminate\Support\Js::from((bool) $isOfficial) }},
        meetings: {{ \Illuminate\Support\Js::from($renderMeetings) }},
        filters: {faculty: '', room: '', class: '', modality: ''},
        viewMode: {{ \Illuminate\Support\Js::from($resolvedInitialView) }},
        entityFilter: {{ \Illuminate\Support\Js::from((string) ($initialEntity ?? '')) }},
        entitySearch: '',
        entityMenuOpen: false,
        programFilter: {{ \Illuminate\Support\Js::from((string) ($initialProgram ?? '')) }},
        yearFilter: {{ \Illuminate\Support\Js::from((string) ($initialYear ?? '')) }},
        searchQuery: {{ \Illuminate\Support\Js::from((string) ($initialSearch ?? '')) }},
        selectedListDay: 'all',
        triageFilter: 'all',
        listPage: 1,
        listPageSize: 25,
        isSavingEdit: false,
        isExpandingAvailability: false,
        isTogglingPin: false,
        isMovingSlot: false,
        movingMeetingId: null,
        moveFeedbackMessage: '',
        moveFeedbackTimer: null,
        teachingGrid: {{ \Illuminate\Support\Js::from($scheduleContext['teachingGrid'] ?? []) }},
        blockedPeriods: {{ \Illuminate\Support\Js::from($presentation['blockedPeriods'] ?? []) }},
        teacherAvailability: {{ \Illuminate\Support\Js::from($scheduleContext['teacherAvailability'] ?? []) }},
        calendarEventBlocks: {{ \Illuminate\Support\Js::from($scheduleContext['calendarEventBlocks'] ?? []) }},
        teacherLoadLimits: {{ \Illuminate\Support\Js::from($scheduleContext['teacherLoadLimits'] ?? []) }},
        defaultMaxUnits: {{ \Illuminate\Support\Js::from($scheduleContext['defaultMaxUnits'] ?? null) }},
        rooms: {{ \Illuminate\Support\Js::from($scheduleContext['rooms'] ?? []) }},
        qualifiedTeachersByCourse: {{ \Illuminate\Support\Js::from($scheduleContext['qualifiedTeachersByCourse'] ?? []) }},
        dayOptions: {{ \Illuminate\Support\Js::from($scheduleContext['dayOptions'] ?? []) }},
        timeSlotOptions: {{ \Illuminate\Support\Js::from($scheduleContext['timeSlotOptions'] ?? []) }},
        sectionOptions: {{ \Illuminate\Support\Js::from($scheduleContext['sectionOptions'] ?? []) }},
        facultyOptions: {{ \Illuminate\Support\Js::from($scheduleContext['facultyOptions'] ?? []) }},
        roomOptions: {{ \Illuminate\Support\Js::from($scheduleContext['roomOptions'] ?? []) }},
        programOptions: {{ \Illuminate\Support\Js::from($scheduleContext['programOptions'] ?? []) }},
        yearOptions: {{ \Illuminate\Support\Js::from($scheduleContext['yearOptions'] ?? []) }},
        gridDays: {{ \Illuminate\Support\Js::from($presentation['days'] ?? []) }},
        gridSlots: {{ \Illuminate\Support\Js::from($gridSlots) }},
        reviseOfficialUrl: {{ \Illuminate\Support\Js::from($scheduleContext['reviseOfficialUrl'] ?? '') }},
        draggingId: null,
        activeMoveId: null,
        isKeyboardMoveMode: false,
        hoverSlotKey: null,
        slotEvaluations: {},
        pendingDrag: null,
        dragGhost: null,
        dragPreview: null,
        optimisticMove: null,
        suppressNextClick: false,
        _suppressClickTimer: null,
        _onPointerMoveBound: null,
        _onPointerUpBound: null,
        _onPointerCancelBound: null,
        _onDragKeyDownBound: null,
        liveAnnouncement: '',
        expandAvailabilityReason: '',
        editForm: {
            day: 1,
            startsAt: '08:00',
            roomId: '',
            facultyId: '',
        },
        init() {
            if (this.interactive) {
                this.syncSectionEntityGuard();
            }
            this.$watch('selected', (val) => {
                this.expandAvailabilityReason = '';
                const m = this.meetings.find(item => item.id === val);
                if (m) {
                    this.syncEditForm(m);
                    this.liveAnnouncement = 'Selected ' + [m.courseCode, m.componentBadge || m.component, m.dayLabel, m.time, m.faculty].filter(Boolean).join(', ') + '. Class inspector updated.';
                }
            });
            if (this.interactive) {
                this.syncFiltersToWire();
                this.broadcastFilterState();
                ['viewMode', 'entityFilter', 'programFilter', 'yearFilter', 'searchQuery', 'mode', 'triageFilter', 'selectedListDay', 'listPageSize'].forEach((prop) => {
                    this.$watch(prop, () => {
                        if (prop === 'viewMode' || prop === 'programFilter' || prop === 'yearFilter') {
                            this.syncSectionEntityGuard();
                        }
                        if (prop !== 'mode') {
                            this.listPage = 1;
                        }
                        this.syncFiltersToWire();
                        this.syncBrowserUrl();
                        this.broadcastFilterState();
                    });
                });
            }
        },
        openInspector(meetingId, event = null) {
            if (this.suppressNextClick) {
                this.suppressNextClick = false;
                if (this._suppressClickTimer) {
                    window.clearTimeout(this._suppressClickTimer);
                    this._suppressClickTimer = null;
                }
                return;
            }
            this.selected = meetingId;
            const m = this.meetings.find(item => item.id === meetingId);
            if (m) {
                this.syncEditForm(m);
            }
            this.inspectorReturnEl = event?.currentTarget ?? document.activeElement ?? null;
            this.inspectorOpen = true;
            this.$nextTick(() => {
                const drawer = this.$refs.inspectorDrawer || document.getElementById(this.inspectorId);
                const heading = this.$refs.inspectorHeading || drawer?.querySelector('[data-inspector-heading]');
                const closeBtn = this.$refs.inspectorCloseBtn || drawer?.querySelector('[data-inspector-close]');
                if (heading && typeof heading.focus === 'function') {
                    heading.focus();
                } else if (closeBtn && typeof closeBtn.focus === 'function') {
                    closeBtn.focus();
                }
            });
        },
        closeInspector() {
            const returnEl = this.inspectorReturnEl;
            this.inspectorOpen = false;
            this.inspectorReturnEl = null;
            this.$nextTick(() => {
                if (returnEl && typeof returnEl.focus === 'function' && returnEl.isConnected) {
                    returnEl.focus();
                }
            });
        },
        trapInspectorFocus(event) {
            const drawer = this.$refs.inspectorDrawer || document.getElementById(this.inspectorId);
            if (!this.inspectorOpen || !drawer) return;
            const focusable = Array.from(drawer.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex=\'-1\'])'
            )).filter(el => el.offsetParent !== null || el.getClientRects().length > 0);
            if (focusable.length === 0) return;
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },
        syncBrowserUrl() {
            if (!this.interactive || typeof window === 'undefined' || !window.history?.replaceState) {
                return;
            }
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('timetableView', this.viewMode || 'section');
                url.searchParams.set('timetableFormat', this.mode === 'list' ? 'list' : 'week');
                if (this.viewMode !== 'whole' && this.entityFilter) {
                    url.searchParams.set('viewFilter', this.entityFilter);
                } else {
                    url.searchParams.delete('viewFilter');
                }
                if ((this.viewMode === 'section' || this.viewMode === 'whole') && this.programFilter) {
                    url.searchParams.set('programFilter', this.programFilter);
                } else {
                    url.searchParams.delete('programFilter');
                }
                if ((this.viewMode === 'section' || this.viewMode === 'whole') && this.yearFilter) {
                    url.searchParams.set('yearFilter', this.yearFilter);
                } else {
                    url.searchParams.delete('yearFilter');
                }
                window.history.replaceState(window.history.state, '', url.toString());
            } catch (e) {}
        },
        syncFiltersToWire() {
            if (!this.interactive || !this.$wire) return;
            try {
                this.$wire.timetableView = this.viewMode || 'section';
                this.$wire.timetableFormat = this.mode === 'list' ? 'list' : 'week';
                this.$wire.viewFilter = this.viewMode === 'whole' ? null : (this.entityFilter || null);
                this.$wire.programFilter = (this.viewMode === 'section' || this.viewMode === 'whole') ? (this.programFilter || null) : null;
                this.$wire.yearFilter = (this.viewMode === 'section' || this.viewMode === 'whole') ? (this.yearFilter || null) : null;
                this.$wire.tableSearch = this.searchQuery || '';
            } catch (e) {}
        },
        syncServerFilters(nextFilters) {
            if (!this.interactive || !nextFilters || typeof nextFilters !== 'object') return;
            const nextView = ['whole', 'section', 'faculty', 'room'].includes(nextFilters.viewMode) ? nextFilters.viewMode : 'section';
            this.viewMode = nextView;
            this.programFilter = (nextView === 'section' || nextView === 'whole') ? String(nextFilters.programFilter || '') : '';
            this.yearFilter = (nextView === 'section' || nextView === 'whole') ? String(nextFilters.yearFilter || '') : '';
            this.entityFilter = nextView === 'whole' ? '' : String(nextFilters.entityFilter || '');
            this.searchQuery = String(nextFilters.searchQuery || '');
            this.mode = nextFilters.format === 'list' ? 'list' : 'weekly';
            this.entitySearch = '';
            this.listPage = 1;
            this.syncSectionEntityGuard();
            this.broadcastFilterState();
        },
        get canSelectSection() {
            return true;
        },
        get filteredSectionOptions() {
            return (this.sectionOptions || []).filter(sec => {
                const progOk = !this.programFilter || sec.program === this.programFilter;
                const yearOk = !this.yearFilter || (Array.isArray(sec.years) && sec.years.includes(this.yearFilter));
                return progOk && yearOk;
            });
        },
        get searchedSectionOptions() {
            const q = (this.entitySearch || '').trim().toLowerCase();
            if (q === '') return this.filteredSectionOptions;
            return this.filteredSectionOptions.filter(sec =>
                [sec.label, sec.program, ...(sec.years || [])].filter(Boolean).join(' ').toLowerCase().includes(q)
            );
        },
        get searchedFacultyOptions() {
            const q = (this.entitySearch || '').trim().toLowerCase();
            if (q === '') return this.facultyOptions || [];
            return (this.facultyOptions || []).filter(fac => String(fac).toLowerCase().includes(q));
        },
        get searchedRoomOptions() {
            const q = (this.entitySearch || '').trim().toLowerCase();
            if (q === '') return this.roomOptions || [];
            return (this.roomOptions || []).filter(rm => String(rm).toLowerCase().includes(q));
        },
        onEntitySearchInput() {
            if (this.viewMode === 'section') {
                const matches = this.searchedSectionOptions;
                if (matches.length > 0 && !matches.some(sec => String(sec.id) === String(this.entityFilter))) {
                    this.entityFilter = String(matches[0].id);
                }
            } else if (this.viewMode === 'faculty') {
                const matches = this.searchedFacultyOptions;
                if (matches.length > 0 && !matches.includes(this.entityFilter)) {
                    this.entityFilter = String(matches[0]);
                }
            } else if (this.viewMode === 'room') {
                const matches = this.searchedRoomOptions;
                if (matches.length > 0 && !matches.includes(this.entityFilter)) {
                    this.entityFilter = String(matches[0]);
                }
            }
        },
        syncSectionEntityGuard() {
            if (this.viewMode !== 'section') {
                return;
            }
            const opts = this.filteredSectionOptions;
            if (opts.length === 0) {
                this.entityFilter = '';
                return;
            }
            const stillValid = this.entityFilter !== '' && opts.some(sec => String(sec.id) === String(this.entityFilter));
            if (!stillValid) {
                this.entityFilter = String(opts[0].id);
            }
        },
        broadcastFilterState() {
            if (!this.interactive) return;
            const snapshot = {
                viewMode: this.viewMode,
                entityFilter: this.entityFilter,
                programFilter: (this.viewMode === 'section' || this.viewMode === 'whole') ? this.programFilter : '',
                yearFilter: (this.viewMode === 'section' || this.viewMode === 'whole') ? this.yearFilter : '',
                searchQuery: this.searchQuery,
                triageFilter: this.triageFilter,
                mode: this.mode,
                format: this.mode === 'list' ? 'list' : 'week',
            };
            window.__talaTimetableFilterState = snapshot;
            window.dispatchEvent(new CustomEvent('tala-timetable-filter-sync', { detail: snapshot }));
        },
        normalizeModalityCode(m) {
            if (!m) return '';
            if (m.modalityCode) return String(m.modalityCode).toUpperCase();
            const raw = String(m.modality || '').trim().toUpperCase().replace(/[\s-]+/g, '_');
            if (raw === 'FACE_TO_FACE' || raw === 'FACETOFACE') return 'FACE_TO_FACE';
            if (raw === 'ONLINE') return 'ONLINE';
            if (raw === 'HYBRID') return 'HYBRID';
            return raw;
        },
        isFaceToFace(m) {
            return this.normalizeModalityCode(m) === 'FACE_TO_FACE';
        },
        isOnlineMeeting(m) {
            return Boolean(m && (this.normalizeModalityCode(m) === 'ONLINE' || (m.roomId === null && m.room === 'Online')));
        },
        meetingBadge(m) {
            if (!m) return 'LEC';
            return m.componentBadge || (m.component === 'Laboratory' ? 'LAB' : 'LEC');
        },
        syncServerContext(nextContext) {
            if (!nextContext || typeof nextContext !== 'object') return;
            const prevEditable = this.editable;
            if (Object.prototype.hasOwnProperty.call(nextContext, 'editable')) {
                this.editable = Boolean(nextContext.editable);
            }
            if (Object.prototype.hasOwnProperty.call(nextContext, 'isOfficial')) {
                this.isOfficial = Boolean(nextContext.isOfficial);
            }
            const mapKeys = [
                'teachingGrid',
                'blockedPeriods',
                'teacherAvailability',
                'calendarEventBlocks',
                'teacherLoadLimits',
                'defaultMaxUnits',
                'rooms',
                'qualifiedTeachersByCourse',
                'dayOptions',
                'timeSlotOptions',
                'sectionOptions',
                'facultyOptions',
                'roomOptions',
                'programOptions',
                'yearOptions',
                'gridDays',
                'gridSlots',
                'reviseOfficialUrl',
            ];
            for (const key of mapKeys) {
                if (Object.prototype.hasOwnProperty.call(nextContext, key) && nextContext[key] !== undefined) {
                    this[key] = nextContext[key];
                }
            }
            if (prevEditable && !this.editable) {
                this.cancelMoveMode(false);
            } else if (this.activeMoveMeeting) {
                this.computeSlotEvaluations(this.activeMoveMeeting);
            }
        },
        syncServerMeetings(nextMeetings) {
            const prevSelected = this.selectedMeeting;
            this.meetings = Array.isArray(nextMeetings) ? nextMeetings : [];
            this.optimisticMove = null;
            if (this.selected !== null) {
                const direct = this.meetings.find(item => String(item.id) === String(this.selected));
                if (direct) {
                    this.selected = direct.id;
                    this.syncEditForm(direct);
                } else if (prevSelected) {
                    const matched = this.meetings.find(item =>
                        item.schedulingDemandId && prevSelected.schedulingDemandId
                        && Number(item.schedulingDemandId) === Number(prevSelected.schedulingDemandId)
                        && Number(item.meetingSequence || 1) === Number(prevSelected.meetingSequence || 1)
                    );
                    if (matched) {
                        this.selected = matched.id;
                        this.syncEditForm(matched);
                    }
                }
            }
            if (this.listPage > this.listTotalPages) {
                this.listPage = this.listTotalPages;
            }
        },
        syncEditForm(m) {
            this.editForm.day = m.day || 1;
            this.editForm.startsAt = m.startsAt || '08:00';
            this.editForm.roomId = m.roomId ? String(m.roomId) : '';
            this.editForm.facultyId = m.facultyId ? String(m.facultyId) : '';
        },
        get view() {
            return this.viewMode;
        },
        get format() {
            return this.mode === 'list' ? 'list' : 'week';
        },
        setView(newMode) {
            this.setViewMode(newMode);
        },
        setViewMode(newMode) {
            const previousView = this.viewMode;
            const switched = previousView !== newMode;
            this.viewMode = newMode;
            this.entityMenuOpen = false;
            if (switched) {
                this.entityFilter = '';
                this.entitySearch = '';
                this.programFilter = '';
                this.yearFilter = '';
                this.triageFilter = 'all';
            }
            if (newMode === 'whole') {
                this.entityFilter = '';
                this.mode = 'list';
                return;
            }
            if (previousView === 'whole') {
                this.mode = 'weekly';
            }
            if (newMode === 'section') {
                this.syncSectionEntityGuard();
            } else if (newMode === 'faculty' && !this.entityFilter) {
                this.entityFilter = this.facultyOptions[0] ? String(this.facultyOptions[0]) : '';
            } else if (newMode === 'room' && !this.entityFilter) {
                this.entityFilter = this.roomOptions[0] ? String(this.roomOptions[0]) : '';
            }
        },
        setFormat(newFormat) {
            this.mode = newFormat === 'list' ? 'list' : 'weekly';
        },
        toggleTriageFilter(key) {
            this.triageFilter = this.triageFilter === key ? 'all' : key;
        },
        get lateImpactCount() {
            return (this.meetings || []).filter(m => Boolean(m && m.isLateImpact)).length;
        },
        get conflictCount() {
            return (this.meetings || []).filter(m => Boolean(m && (m.status === 'Conflict recorded' || m.offGrid))).length;
        },
        get needsReviewCount() {
            return (this.meetings || []).filter(m => Boolean(m && (m.isLateImpact || (!this.isOfficial && (m.status === 'Conflict recorded' || m.offGrid))))).length;
        },
        get pinnedCount() {
            return (this.meetings || []).filter(m => Boolean(m && m.isPinned)).length;
        },
        get faceToFaceCount() {
            return (this.meetings || []).filter(m => this.isFaceToFace(m)).length;
        },
        get onlineCount() {
            return (this.meetings || []).filter(m => this.isOnlineMeeting(m)).length;
        },
        get hasTriageChips() {
            return this.needsReviewCount > 0
                || this.pinnedCount > 0
                || this.faceToFaceCount > 0
                || this.onlineCount > 0;
        },
        hasActiveFilters() {
            return this.programFilter !== ''
                || this.yearFilter !== ''
                || this.entitySearch.trim() !== ''
                || this.triageFilter !== 'all'
                || (this.mode === 'list' && this.selectedListDay !== 'all')
                || (this.searchQuery || '').trim() !== '';
        },
        clearAllFilters() {
            this.programFilter = '';
            this.yearFilter = '';
            this.entitySearch = '';
            this.entityMenuOpen = false;
            this.searchQuery = '';
            this.selectedListDay = 'all';
            this.triageFilter = 'all';
            this.filters = {faculty: '', room: '', class: '', modality: ''};
            if (this.viewMode === 'section') {
                this.entityFilter = '';
                this.syncSectionEntityGuard();
            }
        },
        toggleEntityMenu() {
            this.entityMenuOpen = !this.entityMenuOpen;
            if (this.entityMenuOpen) {
                this.$nextTick(() => {
                    const input = this.$refs.entitySearchInput;
                    if (input && typeof input.focus === 'function') {
                        input.focus();
                    }
                });
            }
        },
        selectEntityOption(value) {
            this.entityFilter = String(value ?? '');
            this.entityMenuOpen = false;
            this.entitySearch = '';
        },
        get entityTriggerLabel() {
            if (this.viewMode === 'section') {
                const match = (this.sectionOptions || []).find(sec => String(sec.id) === String(this.entityFilter));
                return match ? match.label : (this.filteredSectionOptions.length === 0 ? 'No matching sections' : 'Select section');
            }
            if (this.viewMode === 'faculty') {
                return this.entityFilter ? String(this.entityFilter) : 'All teachers';
            }
            if (this.viewMode === 'room') {
                return this.entityFilter ? String(this.entityFilter) : 'All rooms';
            }
            return 'All classes';
        },
        matchesListDay(meeting) {
            if (!meeting) return false;
            if (this.mode === 'list' && this.selectedListDay !== 'all') {
                return Number(meeting.day) === Number(this.selectedListDay);
            }
            return true;
        },
        matches(meeting) {
            if (!meeting) return false;
            if (!this.interactive) {
                return Object.entries(this.filters).every(([key, value]) => !value || meeting[key] === value);
            }
            if (this.triageFilter === 'needs_review' && !(meeting.isLateImpact || (!this.isOfficial && (meeting.status === 'Conflict recorded' || meeting.offGrid)))) {
                return false;
            }
            if (this.triageFilter === 'late_impact' && !meeting.isLateImpact) {
                return false;
            }
            if (this.triageFilter === 'conflicts' && !(meeting.status === 'Conflict recorded' || meeting.offGrid)) {
                return false;
            }
            if (this.triageFilter === 'locked' && !meeting.isPinned) {
                return false;
            }
            if (this.triageFilter === 'face_to_face' && !this.isFaceToFace(meeting)) {
                return false;
            }
            if (this.triageFilter === 'online' && !this.isOnlineMeeting(meeting)) {
                return false;
            }
            if (this.viewMode === 'section' && this.entityFilter !== '') {
                const secMatch = (meeting.sections || []).some(s => String(s.id) === String(this.entityFilter) || s.label === this.entityFilter)
                    || meeting.class === this.entityFilter;
                if (!secMatch) return false;
            } else if (this.viewMode === 'faculty' && this.entityFilter !== '') {
                if (meeting.faculty !== this.entityFilter) return false;
            } else if (this.viewMode === 'room' && this.entityFilter !== '') {
                if (meeting.room !== this.entityFilter) return false;
            }
            if ((this.viewMode === 'section' || this.viewMode === 'whole') && (this.programFilter !== '' || this.yearFilter !== '')) {
                const progYearMatch = (meeting.sections || []).some(s => {
                    const pOk = !this.programFilter || s.program === this.programFilter;
                    const yOk = !this.yearFilter || (s.years || []).includes(this.yearFilter);
                    return pOk && yOk;
                });
                if (!progYearMatch) return false;
            }
            const q = (this.searchQuery || '').trim().toLowerCase();
            if (q !== '') {
                const haystack = [
                    meeting.courseCode,
                    meeting.courseTitle,
                    meeting.class,
                    meeting.sectionDisplay,
                    meeting.faculty,
                    meeting.room,
                    meeting.dayLabel,
                    meeting.time,
                    meeting.component,
                    meeting.componentBadge,
                    meeting.activeSubstitution?.substitute_name,
                    meeting.activeSubstitution?.original_name,
                ].filter(Boolean).join(' ').toLowerCase();
                if (!haystack.includes(q)) return false;
            }
            return true;
        },
        get visibleLayout() {
            const layout = {};
            const visible = (this.meetings || [])
                .filter(m => m && m.plottable && this.matches(m))
                .slice()
                .sort((a, b) => (Number(a.day) - Number(b.day))
                    || (Number(a.start ?? 1441) - Number(b.start ?? 1441))
                    || (Number(a.end ?? 1441) - Number(b.end ?? 1441))
                    || String(a.id).localeCompare(String(b.id)));
            let group = [];
            let laneEnds = [];
            let currentDay = null;
            let groupEnd = null;
            const flushGroup = () => {
                const totalLanes = Math.max(1, laneEnds.length);
                for (const id of group) {
                    if (layout[id]) {
                        layout[id].lanes = totalLanes;
                    }
                }
            };
            for (const m of visible) {
                const start = Number(m.start ?? 0);
                const end = Number(m.end ?? 0);
                if (m.day !== currentDay || start >= groupEnd) {
                    flushGroup();
                    group = [];
                    laneEnds = [];
                    currentDay = m.day;
                    groupEnd = end;
                }
                let lane = 0;
                while (lane < laneEnds.length && laneEnds[lane] > start) {
                    lane++;
                }
                laneEnds[lane] = end;
                layout[m.id] = { lane, lanes: 1 };
                group.push(m.id);
                groupEnd = Math.max(groupEnd, end);
            }
            flushGroup();
            return layout;
        },
        meetingStyle(id, fallbackTop, fallbackHeight, fallbackLane, fallbackLanes) {
            const box = this.visibleLayout[id];
            const lane = box ? box.lane : fallbackLane;
            const lanes = box ? Math.max(1, box.lanes) : Math.max(1, fallbackLanes);
            return {
                top: fallbackTop + '%',
                height: fallbackHeight + '%',
                insetInlineStart: (lane / lanes * 100) + '%',
                width: (100 / lanes) + '%',
            };
        },
        get visibleCount() {
            return this.meetings.filter(meeting => this.matches(meeting)).length;
        },
        get filteredListMeetings() {
            return (this.meetings || []).filter(m => this.matches(m) && this.matchesListDay(m));
        },
        get listTotalPages() {
            const total = this.filteredListMeetings.length;
            if (this.listPageSize === 'all' || total <= 25) return 1;
            const size = Math.max(1, Number(this.listPageSize) || 25);
            return Math.max(1, Math.ceil(total / size));
        },
        get listStartIndex() {
            const total = this.filteredListMeetings.length;
            if (total === 0) return 0;
            if (this.listPageSize === 'all' || total <= 25) return 1;
            const size = Math.max(1, Number(this.listPageSize) || 25);
            const page = Math.min(Math.max(1, Number(this.listPage) || 1), this.listTotalPages);
            return ((page - 1) * size) + 1;
        },
        get listEndIndex() {
            const total = this.filteredListMeetings.length;
            if (total === 0) return 0;
            if (this.listPageSize === 'all' || total <= 25) return total;
            const size = Math.max(1, Number(this.listPageSize) || 25);
            const page = Math.min(Math.max(1, Number(this.listPage) || 1), this.listTotalPages);
            return Math.min(total, page * size);
        },
        get paginatedListIdMap() {
            const items = this.filteredListMeetings;
            if (this.listPageSize === 'all' || items.length <= 25) {
                const allMap = {};
                for (const item of items) {
                    allMap[String(item.id)] = true;
                }
                return allMap;
            }
            const size = Math.max(1, Number(this.listPageSize) || 25);
            const page = Math.min(Math.max(1, Number(this.listPage) || 1), this.listTotalPages);
            const start = (page - 1) * size;
            const slice = items.slice(start, start + size);
            const map = {};
            for (const item of slice) {
                map[String(item.id)] = true;
            }
            return map;
        },
        isListRowOnCurrentPage(id) {
            if (this.mode !== 'list') return true;
            return Boolean(this.paginatedListIdMap[String(id)]);
        },
        setListPage(nextPage) {
            const clamped = Math.min(Math.max(1, Number(nextPage) || 1), this.listTotalPages);
            this.listPage = clamped;
        },
        get listPageNumbers() {
            const total = this.listTotalPages;
            const current = Math.min(Math.max(1, Number(this.listPage) || 1), total);
            if (total <= 7) {
                return Array.from({ length: total }, (_, idx) => idx + 1);
            }
            const pages = [1];
            const start = Math.max(2, current - 1);
            const end = Math.min(total - 1, current + 1);
            if (start > 2) pages.push('…');
            for (let p = start; p <= end; p++) pages.push(p);
            if (end < total - 1) pages.push('…');
            pages.push(total);
            return pages;
        },
        parsedFreeWindows(facultyId) {
            const avail = this.availabilityForFaculty(facultyId);
            const raw = String(avail?.freeSummary || '').trim();
            if (raw === '') return [];
            return raw.split(',').map((part) => {
                const trimmed = part.trim();
                const match = trimmed.match(/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun|Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\s+(.+)$/i);
                if (match) {
                    return { day: match[1].slice(0, 3), hours: match[2].trim() };
                }
                return { day: '', hours: trimmed };
            }).filter((item) => item.hours !== '');
        },
        inspectorLocationLine(meeting) {
            if (!meeting) return '—';
            const comp = meeting.component || (this.meetingBadge(meeting) === 'LAB' ? 'Laboratory' : 'Lecture');
            if (this.isOnlineMeeting(meeting)) {
                return 'Online · ' + comp;
            }
            return [meeting.room || 'Unassigned', meeting.modality || 'Face-to-face', comp].filter(Boolean).join(' · ');
        },
        inspectorStatusInfo(meeting) {
            if (!meeting) return { label: 'Ready', tone: 'is-ready' };
            if (meeting.status === 'Conflict recorded' || meeting.offGrid || meeting.plottable === false) {
                return { label: meeting.offGrid ? 'Outside grid' : 'Needs review', tone: 'is-danger' };
            }
            if (meeting.isLateImpact) {
                return { label: 'Late impact', tone: 'is-warning' };
            }
            return { label: 'Ready', tone: 'is-ready' };
        },
        get maxVisibleLanes() {
            let maxLanes = 1;
            for (const box of Object.values(this.visibleLayout || {})) {
                if (box && Number(box.lanes || 1) > maxLanes) {
                    maxLanes = Number(box.lanes);
                }
            }
            return maxLanes;
        },
        get printFilterSummary() {
            const parts = ['Scope: ' + this.currentScopeLabel];
            if (this.programFilter) parts.push('Program: ' + this.programFilter);
            if (this.yearFilter) parts.push('Year: ' + this.yearFilter);
            if ((this.searchQuery || '').trim() !== '') parts.push('Search: ' + this.searchQuery.trim());
            return parts.join(' · ');
        },
        visibleMeetingsForDay(dayNumber) {
            return (this.meetings || [])
                .filter(m => m && Number(m.day) === Number(dayNumber) && this.matches(m))
                .slice()
                .sort((a, b) => (Number(a.start ?? 1441) - Number(b.start ?? 1441))
                    || String(a.courseCode || '').localeCompare(String(b.courseCode || '')));
        },
        get selectedMeeting() {
            return this.meetings.find(meeting => meeting.id === this.selected) ?? null;
        },
        get activeMoveMeeting() {
            if (!this.activeMoveId) return null;
            return this.meetings.find(meeting => meeting.id === this.activeMoveId) ?? null;
        },
        get currentScopeLabel() {
            if (this.viewMode === 'section') {
                if (!this.entityFilter) return 'By student section';
                const found = this.sectionOptions.find(s => String(s.id) === String(this.entityFilter));
                return found ? found.label : this.entityFilter;
            }
            if (this.viewMode === 'faculty') {
                return this.entityFilter || 'By teacher';
            }
            if (this.viewMode === 'room') {
                return this.entityFilter || 'By room';
            }
            return 'Whole term';
        },
        isMeetingPinned(id) {
            const m = this.meetings.find(item => item.id === id);
            return Boolean(m && m.isPinned);
        },
        selectedClassLabel(meeting) {
            if (!meeting?.class) return '';
            const code = (meeting.courseCode || '').trim();
            const cls = meeting.class.trim();
            if (!cls || cls === 'Class unavailable') return '';
            if (code && cls.toUpperCase() === code.toUpperCase()) return '';
            if (code) {
                const escaped = code.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                return cls.replace(new RegExp('^' + escaped + '\\s*[·\\-:]\\s*', 'i'), '');
            }
            return cls;
        },
        reviseMeetingUrl(meeting) {
            if (!this.reviseOfficialUrl) return '';
            const mid = meeting?.sectionMeetingId;
            if (!mid) return this.reviseOfficialUrl;
            const sep = this.reviseOfficialUrl.includes('?') ? '&' : '?';
            return this.reviseOfficialUrl + sep + 'meetingId=' + encodeURIComponent(String(mid));
        },
        reviseSelectedOfficialMeeting() {
            const meeting = this.selectedMeeting;
            const sectionMeetingId = meeting?.sectionMeetingId ? Number(meeting.sectionMeetingId) : null;
            if (this.$wire && typeof this.$wire.mountAction === 'function') {
                this.inspectorOpen = false;
                this.$wire.mountAction(
                    'revisePublishedSchedule',
                    sectionMeetingId ? { section_meeting_id: sectionMeetingId } : {}
                );
                return;
            }
            const url = this.reviseMeetingUrl(meeting);
            if (url) {
                window.location.href = url;
            }
        },
        computeSlotEvaluations(meeting) {
            const evaluated = {};
            if (!meeting) {
                this.slotEvaluations = evaluated;
                return;
            }
            for (const day of (this.gridDays || [])) {
                const dayNumber = Number(day.number);
                for (const slot of (this.gridSlots || [])) {
                    const key = dayNumber + ':' + slot.startsAt;
                    const isCurrent = Number(meeting.day) === dayNumber && meeting.startsAt === slot.startsAt;
                    const check = this.evaluateSlotForMeeting(meeting, dayNumber, slot.start);
                    evaluated[key] = {
                        valid: check.valid,
                        reason: check.reason,
                        isCurrent,
                    };
                }
            }
            this.slotEvaluations = evaluated;
        },
        slotEvaluation(dayNumber, startsAt) {
            return this.slotEvaluations[dayNumber + ':' + startsAt] ?? null;
        },
        isSlotAvailable(dayNumber, startsAt) {
            const state = this.slotEvaluation(dayNumber, startsAt);
            return Boolean(state && state.valid && !state.isCurrent);
        },
        destroy() {
            this.teardownDragListeners();
            if (typeof document !== 'undefined' && document.body) {
                document.body.classList.remove('tala-timetable-dragging');
            }
            if (this._suppressClickTimer) {
                window.clearTimeout(this._suppressClickTimer);
                this._suppressClickTimer = null;
            }
            if (this.moveFeedbackTimer) {
                window.clearTimeout(this.moveFeedbackTimer);
                this.moveFeedbackTimer = null;
            }
        },
        hasExceededDragThreshold(startX, startY, currentX, currentY, threshold = 6) {
            const dx = Number(currentX) - Number(startX);
            const dy = Number(currentY) - Number(startY);
            return Math.hypot(dx, dy) >= Number(threshold);
        },
        snapTopOffsetToSlot(cardTopPx, bodyTopPx, bodyHeightPx, gridSlots, durationMinutes) {
            if (!Array.isArray(gridSlots) || gridSlots.length === 0 || !(Number(bodyHeightPx) > 0)) {
                return null;
            }
            const slotsCount = gridSlots.length;
            const slotsSpanned = Math.max(1, (Number(durationMinutes) || 60) / 30);
            const maxStartIndex = Math.max(0, Math.floor(slotsCount - slotsSpanned));
            const ratio = (Number(cardTopPx) - Number(bodyTopPx)) / Number(bodyHeightPx);
            const rawIndex = Math.round(ratio * slotsCount);
            const index = Math.min(maxStartIndex, Math.max(0, rawIndex));
            const slot = gridSlots[index];
            return slot ? { index, slot, slotsSpanned, slotsCount } : null;
        },
        computeFootprintStyle(slotTopPct, slotsSpanned, slotsCount) {
            const top = Math.max(0, Math.min(100, Number(slotTopPct) || 0));
            const count = Math.max(1, Number(slotsCount) || 1);
            const spanned = Math.max(1, Number(slotsSpanned) || 1);
            const height = Math.max(0, Math.min(100 - top, (spanned / count) * 100));
            return { top, height };
        },
        formatDragBlockedMessage(courseCode, dayLabel, timeRange, reason) {
            const name = String(courseCode || 'class').trim();
            const when = [dayLabel, timeRange].filter(Boolean).join(' ').trim();
            const why = String(reason || 'Slot unavailable').trim().replace(/\.+$/, '');
            return 'Cannot move ' + name + (when ? ' to ' + when : '') + ': ' + why + '.';
        },
        teardownDragListeners() {
            if (typeof window === 'undefined') return;
            if (this._onPointerMoveBound) {
                window.removeEventListener('pointermove', this._onPointerMoveBound);
                this._onPointerMoveBound = null;
            }
            if (this._onPointerUpBound) {
                window.removeEventListener('pointerup', this._onPointerUpBound);
                this._onPointerUpBound = null;
            }
            if (this._onPointerCancelBound) {
                window.removeEventListener('pointercancel', this._onPointerCancelBound);
                window.removeEventListener('blur', this._onPointerCancelBound);
                this._onPointerCancelBound = null;
            }
            if (this._onDragKeyDownBound) {
                window.removeEventListener('keydown', this._onDragKeyDownBound);
                this._onDragKeyDownBound = null;
            }
        },
        markSuppressNextClick() {
            this.suppressNextClick = true;
            if (this._suppressClickTimer) {
                window.clearTimeout(this._suppressClickTimer);
            }
            this._suppressClickTimer = window.setTimeout(() => {
                this.suppressNextClick = false;
                this._suppressClickTimer = null;
            }, 120);
        },
        resolveDayLabel(dayNumber) {
            const match = (this.gridDays || []).find(d => Number(d.number) === Number(dayNumber));
            return match ? String(match.label || '') : '';
        },
        formatCompactMinutesRange(startMin, endMin) {
            const s = Number(startMin || 0);
            const e = Number(endMin || 0);
            const sHour24 = Math.floor(s / 60);
            const eHour24 = Math.floor(e / 60);
            const sMin = String(s % 60).padStart(2, '0');
            const eMin = String(e % 60).padStart(2, '0');
            const sMer = sHour24 < 12 ? 'AM' : 'PM';
            const eMer = eHour24 < 12 ? 'AM' : 'PM';
            const sHour12 = (sHour24 % 12) || 12;
            const eHour12 = (eHour24 % 12) || 12;
            if (sMer === eMer) {
                return sHour12 + ':' + sMin + '–' + eHour12 + ':' + eMin + ' ' + eMer;
            }
            return sHour12 + ':' + sMin + ' ' + sMer + '–' + eHour12 + ':' + eMin + ' ' + eMer;
        },
        buildDragPreviewForSlot(meeting, dayNumber, slot) {
            if (!meeting || !slot) return null;
            const duration = Number(meeting.durationMinutes || ((meeting.end || 0) - (meeting.start || 0)) || 60);
            const slotsCount = Math.max(1, (this.gridSlots || []).length);
            const slotsSpanned = Math.max(1, duration / 30);
            const geom = this.computeFootprintStyle(slot.top, slotsSpanned, slotsCount);
            const check = this.slotEvaluation(dayNumber, slot.startsAt) || this.evaluateSlotForMeeting(meeting, Number(dayNumber), Number(slot.start));
            const isCurrent = Boolean(check.isCurrent || (Number(meeting.day) === Number(dayNumber) && String(meeting.startsAt) === String(slot.startsAt)));
            const dayLabel = this.resolveDayLabel(dayNumber);
            const timeRange = this.formatMinutesRange(Number(slot.start), Number(slot.start) + duration);
            const compactTimeRange = this.formatCompactMinutesRange(Number(slot.start), Number(slot.start) + duration);
            return {
                day: Number(dayNumber),
                dayLabel,
                startsAt: String(slot.startsAt),
                slotLabel: String(slot.label || ''),
                timeRange,
                compactTimeRange,
                top: geom.top,
                height: geom.height,
                valid: Boolean(check.valid),
                isCurrent,
                reason: String(check.reason || ''),
                pillText: isCurrent
                    ? ('Current · ' + compactTimeRange)
                    : (check.valid ? compactTimeRange : (check.reason || 'Unavailable')),
            };
        },
        updatePointerDropTarget(clientX, clientY) {
            if (!this.dragGhost || !this.activeMoveMeeting) return;
            this.dragGhost.x = clientX - this.dragGhost.grabOffsetX;
            this.dragGhost.y = clientY - this.dragGhost.grabOffsetY;

            const cardTopPx = this.dragGhost.y;
            const rootEl = (this.pendingDrag && this.pendingDrag.rootEl) || this.$root || this.$el;
            const daySections = rootEl && typeof rootEl.querySelectorAll === 'function'
                ? Array.from(rootEl.querySelectorAll('.tala-timetable-day[data-day-number]'))
                : [];
            let matchedSection = null;
            for (const sec of daySections) {
                const body = sec.querySelector('.tala-timetable-day-body');
                if (!body) continue;
                const rect = body.getBoundingClientRect();
                if (clientX >= rect.left && clientX <= rect.right && clientY >= rect.top - 64 && clientY <= rect.bottom + 64) {
                    matchedSection = { sec, body, rect };
                    break;
                }
            }

            if (!matchedSection) {
                this.dragPreview = null;
                this.hoverSlotKey = null;
                return;
            }

            const dayNumber = Number(matchedSection.sec.getAttribute('data-day-number') || 0);
            const meeting = this.activeMoveMeeting;
            const duration = Number(meeting.durationMinutes || ((meeting.end || 0) - (meeting.start || 0)) || 60);
            const snapped = this.snapTopOffsetToSlot(
                cardTopPx,
                matchedSection.rect.top,
                matchedSection.rect.height,
                this.gridSlots,
                duration
            );

            if (!snapped) {
                this.dragPreview = null;
                this.hoverSlotKey = null;
                return;
            }

            const preview = this.buildDragPreviewForSlot(meeting, dayNumber, snapped.slot);
            this.dragPreview = preview;
            this.hoverSlotKey = dayNumber + ':' + snapped.slot.startsAt;
        },
        onMeetingPointerDown(id, event) {
            if (!this.editable || this.isMovingSlot || !event) return;
            if (event.pointerType === 'mouse' && event.button !== 0) return;
            if (this.isKeyboardMoveMode) return;
            const target = this.meetings.find(item => item.id === id) ?? null;
            if (!target) return;
            const el = event.currentTarget;
            if (!el || typeof el.getBoundingClientRect !== 'function') return;
            const rect = el.getBoundingClientRect();
            const rootEl = (typeof el.closest === 'function' ? el.closest('.tala-timetable') : null) || this.$root || null;
            const pending = {
                id,
                pointerId: event.pointerId,
                startX: event.clientX,
                startY: event.clientY,
                grabOffsetX: Math.max(0, Math.min(rect.width, event.clientX - rect.left)),
                grabOffsetY: Math.max(0, Math.min(rect.height, event.clientY - rect.top)),
                width: Math.max(120, rect.width),
                height: Math.max(40, rect.height),
                target,
                rootEl,
            };
            this.pendingDrag = pending;

            this.teardownDragListeners();
            this._onPointerMoveBound = (moveEvent) => this.handlePointerMove(moveEvent);
            this._onPointerUpBound = (upEvent) => this.handlePointerUp(upEvent);
            this._onPointerCancelBound = () => this.cancelMoveMode(false);
            this._onDragKeyDownBound = (keyEvent) => {
                if (keyEvent.key === 'Escape') {
                    keyEvent.preventDefault();
                    this.cancelMoveMode(true);
                }
            };
            window.addEventListener('pointermove', this._onPointerMoveBound, { passive: false });
            window.addEventListener('pointerup', this._onPointerUpBound);
            window.addEventListener('pointercancel', this._onPointerCancelBound);
            window.addEventListener('blur', this._onPointerCancelBound);
            window.addEventListener('keydown', this._onDragKeyDownBound);
        },
        handlePointerMove(event) {
            const pending = this.pendingDrag;
            if (!pending) return;
            if (event.pointerId !== undefined && pending.pointerId !== undefined && event.pointerId !== pending.pointerId) {
                return;
            }
            if (!this.draggingId) {
                if (!this.hasExceededDragThreshold(pending.startX, pending.startY, event.clientX, event.clientY, 6)) {
                    return;
                }
                if (this.inspectorOpen) {
                    this.inspectorOpen = false;
                }
                this.isKeyboardMoveMode = false;
                this.draggingId = pending.id;
                this.activeMoveId = pending.id;
                this.computeSlotEvaluations(pending.target);
                const rawRoom = String(pending.target.room || '').trim();
                const roomPrimary = rawRoom.includes(' · ') ? rawRoom.split(' · ')[0].trim() : rawRoom;
                const cleanRoom = ['', 'Room unassigned', 'Room unavailable'].includes(rawRoom) ? '' : roomPrimary;
                const rawFaculty = String(pending.target.faculty || '').trim();
                const cleanFaculty = ['', 'Faculty unassigned', 'Faculty unavailable'].includes(rawFaculty) ? '' : rawFaculty;
                const isLab = this.meetingBadge(pending.target) === 'LAB' || String(pending.target.component || '') === 'Laboratory';
                this.dragGhost = {
                    courseCode: String(pending.target.courseCode || ''),
                    courseTitle: String(pending.target.courseTitle || pending.target.courseCode || ''),
                    componentBadge: this.meetingBadge(pending.target),
                    isLab,
                    room: cleanRoom,
                    faculty: cleanFaculty,
                    sectionDisplay: String(pending.target.sectionDisplay || ''),
                    time: this.formatCompactMinutesRange(pending.target.start, pending.target.end) || String(pending.target.time || ''),
                    grabOffsetX: pending.grabOffsetX,
                    grabOffsetY: pending.grabOffsetY,
                    width: pending.width,
                    height: pending.height,
                    x: event.clientX - pending.grabOffsetX,
                    y: event.clientY - pending.grabOffsetY,
                };
                if (typeof document !== 'undefined' && document.body) {
                    document.body.classList.add('tala-timetable-dragging');
                }
                this.liveAnnouncement = 'Move mode started for ' + (pending.target.courseCode || 'meeting') + (pending.target.class ? ' ' + pending.target.class : '') + '. Drop on a highlighted available slot or press Escape to cancel.';
            }
            if (event.cancelable) {
                event.preventDefault();
            }
            this.updatePointerDropTarget(event.clientX, event.clientY);
        },
        async handlePointerUp(event) {
            const pending = this.pendingDrag;
            const wasDragging = Boolean(this.draggingId);
            const preview = this.dragPreview;
            const meeting = this.activeMoveMeeting;
            if (event && event.pointerId !== undefined && pending && pending.pointerId !== undefined && event.pointerId !== pending.pointerId) {
                return;
            }
            this.teardownDragListeners();
            this.pendingDrag = null;
            if (!wasDragging) {
                return;
            }
            this.markSuppressNextClick();
            if (typeof document !== 'undefined' && document.body) {
                document.body.classList.remove('tala-timetable-dragging');
            }
            if (!preview || !meeting) {
                this.cancelMoveMode(false);
                return;
            }
            if (preview.isCurrent) {
                this.liveAnnouncement = 'Meeting is already scheduled in this slot.';
                this.cancelMoveMode(false);
                return;
            }
            if (!preview.valid) {
                const msg = this.formatDragBlockedMessage(
                    meeting.courseCode || 'class',
                    preview.dayLabel,
                    preview.timeRange,
                    preview.reason
                );
                this.liveAnnouncement = msg;
                this.showMoveFeedback(msg);
                this.cancelMoveMode(false);
                return;
            }
            await this.moveToSlot(preview.day, preview.startsAt, preview.dayLabel, preview.slotLabel);
        },
        startDragging(id, event) {
            if (!this.editable || this.isMovingSlot) return;
            this.isKeyboardMoveMode = false;
            this.draggingId = id;
            this.activeMoveId = id;
            const target = this.meetings.find(item => item.id === id) ?? null;
            this.computeSlotEvaluations(target);
            if (target) {
                this.liveAnnouncement = 'Move mode started for ' + (target.courseCode || 'meeting') + (target.class ? ' ' + target.class : '') + '. Drop on a highlighted available slot or press Escape to cancel.';
            }
            if (event && event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', String(id));
            }
        },
        stopDragging() {
            this.teardownDragListeners();
            this.pendingDrag = null;
            this.draggingId = null;
            this.dragGhost = null;
            this.dragPreview = null;
            this.hoverSlotKey = null;
            if (typeof document !== 'undefined' && document.body) {
                document.body.classList.remove('tala-timetable-dragging');
            }
            if (!this.isKeyboardMoveMode) {
                this.cancelMoveMode(false);
            }
        },
        showMoveFeedback(message) {
            this.moveFeedbackMessage = String(message || '');
            if (this.moveFeedbackTimer) {
                window.clearTimeout(this.moveFeedbackTimer);
            }
            if (this.moveFeedbackMessage !== '') {
                this.moveFeedbackTimer = window.setTimeout(() => {
                    this.moveFeedbackMessage = '';
                    this.moveFeedbackTimer = null;
                }, 4500);
            }
        },
        startMoveOnGrid() {
            if (!this.editable || !this.selectedMeeting) return;
            const target = this.selectedMeeting;
            this.isKeyboardMoveMode = true;
            this.activeMoveId = target.id;
            this.inspectorOpen = false;
            this.inspectorReturnEl = null;
            this.computeSlotEvaluations(target);
            this.liveAnnouncement = 'Move mode started for ' + (target.courseCode || 'meeting') + (target.class ? ' ' + target.class : '') + '. Use Tab to move between highlighted available slots or press Escape to cancel.';
            this.$nextTick(() => {
                const firstAvailable = this.$el.querySelector('.tala-timetable-drop-slot.is-slot-available');
                if (firstAvailable) {
                    firstAvailable.focus();
                } else {
                    this.$el.querySelector('.tala-move-slot-banner__cancel')?.focus();
                }
            });
        },
        cancelMoveMode(announce = true) {
            const wasActive = this.activeMoveId !== null || this.draggingId !== null;
            this.teardownDragListeners();
            this.pendingDrag = null;
            this.activeMoveId = null;
            this.draggingId = null;
            this.dragGhost = null;
            this.dragPreview = null;
            this.isKeyboardMoveMode = false;
            this.hoverSlotKey = null;
            this.slotEvaluations = {};
            if (typeof document !== 'undefined' && document.body) {
                document.body.classList.remove('tala-timetable-dragging');
            }
            if (announce && wasActive) {
                this.liveAnnouncement = 'Move cancelled.';
            }
        },
        formatMinutesClock(mins) {
            const total = Number(mins || 0);
            const hour24 = Math.floor(total / 60);
            const min = total % 60;
            const meridiem = hour24 < 12 ? 'AM' : 'PM';
            const hour12 = (hour24 % 12) || 12;
            return hour12 + ':' + String(min).padStart(2, '0') + ' ' + meridiem;
        },
        formatMinutesRange(startMin, endMin) {
            return this.formatMinutesClock(startMin) + '–' + this.formatMinutesClock(endMin);
        },
        resolveTeacherName(facultyId, meeting = null) {
            const fid = Number(facultyId || 0);
            if (fid <= 0) return '';
            if (meeting) {
                const qualified = this.qualifiedTeachersFor(meeting);
                const match = qualified.find(t => Number(t.id) === fid);
                if (match && match.name) return match.name;
                if (Number(meeting.facultyId || 0) === fid && meeting.faculty && meeting.faculty !== 'Faculty unassigned') {
                    return meeting.faculty;
                }
            }
            const fromMeetings = (this.meetings || []).find(
                m => Number(m.facultyId || 0) === fid && m.faculty && m.faculty !== 'Faculty unassigned'
            );
            return fromMeetings ? fromMeetings.faculty : '';
        },
        resolveRoomLabel(roomId, meeting = null) {
            const rid = Number(roomId || 0);
            if (rid <= 0) return '';
            const roomObj = (this.rooms || []).find(r => Number(r.id) === rid);
            if (roomObj && roomObj.code) return roomObj.code;
            if (meeting && Number(meeting.roomId || 0) === rid && meeting.room && meeting.room !== 'Room unassigned') {
                return meeting.room;
            }
            return '';
        },
        availabilityForFaculty(facultyId) {
            const fid = Number(facultyId || 0);
            if (fid <= 0) return null;
            return this.teacherAvailability[fid] || this.teacherAvailability[String(fid)] || null;
        },
        teacherOptionLabel(teacher) {
            if (!teacher) return '';
            if (teacher.availabilityStatus === 'NoResponse' || teacher.hasDeclaration === false) {
                return teacher.name + ' · No response';
            }
            if (teacher.availabilityStatus === 'ModeCannotTeach') {
                return teacher.name + ' · Unavailable';
            }
            return teacher.name;
        },
        evaluateSlotForMeeting(meeting, dayNumber, slotStart, overrideRoomId = null, overrideFacultyId = null) {
            if (!meeting) {
                return { valid: false, reason: '', blockerCode: null, isSoleOutsideAvailability: false };
            }
            const duration = Number(meeting.durationMinutes || ((meeting.end || 0) - (meeting.start || 0)) || 60);
            const slotEnd = Number(slotStart) + duration;
            const day = Number(dayNumber);
            const isOnlineMeeting = meeting.modality === 'Online' || (meeting.roomId === null && meeting.room === 'Online');
            const targetFacultyId = overrideFacultyId !== null && overrideFacultyId !== '' ? Number(overrideFacultyId) : Number(meeting.facultyId || 0);
            const targetRoomId = isOnlineMeeting ? 0 : (overrideRoomId !== null && overrideRoomId !== '' ? Number(overrideRoomId) : Number(meeting.roomId || 0));
            const teacherName = this.resolveTeacherName(targetFacultyId, meeting);
            const roomLabel = this.resolveRoomLabel(targetRoomId, meeting);

            if (targetRoomId > 0) {
                const roomObj = (this.rooms || []).find(r => Number(r.id) === targetRoomId);
                const reqCap = Number(meeting.requiredCapacity || 0);
                if (roomObj && reqCap > 0 && Number(roomObj.capacity || 0) < reqCap) {
                    return {
                        valid: false,
                        reason: 'Room ' + (roomObj.code || '') + ' is too small (' + roomObj.capacity + ' seats, needs ' + reqCap + ')',
                        blockerCode: 'room_capacity',
                        isSoleOutsideAvailability: false,
                    };
                }
            }

            const dayGrid = this.teachingGrid[day] || this.teachingGrid[String(day)] || [];
            if (dayGrid.length > 0) {
                const withinGrid = dayGrid.some(g => Number(slotStart) >= Number(g.start) && slotEnd <= Number(g.end));
                if (!withinGrid) {
                    return {
                        valid: false,
                        reason: 'Outside school teaching hours',
                        blockerCode: 'outside_teaching_grid',
                        isSoleOutsideAvailability: false,
                    };
                }
            }

            const breakHit = (this.blockedPeriods || []).find(b => Number(b.day) === day && Number(slotStart) < Number(b.end) && slotEnd > Number(b.start));
            if (breakHit) {
                const breakDesc = breakHit.label && breakHit.label !== 'Approved break'
                    ? (breakHit.label + ' (' + this.formatMinutesRange(breakHit.start, breakHit.end) + ')')
                    : this.formatMinutesRange(breakHit.start, breakHit.end);
                return {
                    valid: false,
                    reason: 'Daily break: ' + breakDesc,
                    blockerCode: 'daily_break',
                    isSoleOutsideAvailability: false,
                };
            }

            for (const ev of (this.calendarEventBlocks || [])) {
                if (Number(ev.day) !== day || !(Number(slotStart) < Number(ev.end) && slotEnd > Number(ev.start))) {
                    continue;
                }
                if (ev.scopeType === 'INSTITUTION') {
                    return {
                        valid: false,
                        reason: ev.label || 'Blocked by school calendar event',
                        blockerCode: 'calendar_institution',
                        isSoleOutsideAvailability: false,
                    };
                }
                if (ev.scopeType === 'ROOM' && targetRoomId > 0 && Number(ev.roomId) === targetRoomId) {
                    return {
                        valid: false,
                        reason: ev.label || 'Blocked by room calendar event',
                        blockerCode: 'calendar_room',
                        isSoleOutsideAvailability: false,
                    };
                }
                if (ev.scopeType === 'FACULTY' && targetFacultyId > 0 && Number(ev.facultyId) === targetFacultyId) {
                    return {
                        valid: false,
                        reason: ev.label || 'Blocked by teacher calendar event',
                        blockerCode: 'calendar_faculty',
                        isSoleOutsideAvailability: false,
                    };
                }
            }

            const avail = this.availabilityForFaculty(targetFacultyId);
            if (targetFacultyId > 0 && avail) {
                if (avail.mode === 'cannot_teach') {
                    return {
                        valid: false,
                        reason: (teacherName || 'Teacher') + ' is marked unavailable this term',
                        blockerCode: 'cannot_teach',
                        isSoleOutsideAvailability: false,
                    };
                }
                if (avail.mode === 'no_response' || avail.hasDeclaration === false) {
                    return {
                        valid: false,
                        reason: (teacherName || 'Teacher') + ' has no availability declaration yet (No response)',
                        blockerCode: 'no_response',
                        isSoleOutsideAvailability: false,
                    };
                }
            }

            if (meeting.sameFacultyRequired && targetFacultyId > 0 && meeting.sectionDeliveryGroupId) {
                const sibling = (this.meetings || []).find(other =>
                    String(other.id) !== String(meeting.id)
                    && Number(other.sectionDeliveryGroupId || 0) === Number(meeting.sectionDeliveryGroupId)
                    && Number(other.facultyId || 0) > 0
                    && Number(other.facultyId) !== targetFacultyId
                );
                if (sibling) {
                    return {
                        valid: false,
                        reason: 'Same teacher required for all sessions (' + (sibling.faculty || 'assigned teacher') + ')',
                        blockerCode: 'same_faculty_required',
                        isSoleOutsideAvailability: false,
                    };
                }
            }

            const meetingSectionIds = (meeting.sections || []).map(s => String(s.id));
            for (const other of this.meetings) {
                if (String(other.id) === String(meeting.id) || !other.plottable || Number(other.day) !== day) {
                    continue;
                }
                const overlaps = Number(slotStart) < Number(other.end) && slotEnd > Number(other.start);
                const otherClass = this.selectedClassLabel(other) || other.class || '';
                const otherClassPart = otherClass ? (' (' + otherClass + ')') : '';
                const otherTime = other.timeLabel || other.time || this.formatMinutesRange(other.start, other.end);
                const sharesTeacher = targetFacultyId > 0 && Number(other.facultyId) === targetFacultyId;
                const sharedSection = (other.sections || []).find(s => meetingSectionIds.includes(String(s.id)));
                const sharesSection = (other.class && meeting.class && other.class === meeting.class) || Boolean(sharedSection);

                if (overlaps) {
                    if (sharesTeacher) {
                        return {
                            valid: false,
                            reason: (teacherName || other.faculty || 'Teacher') + ' already teaches ' + other.courseCode + otherClassPart + (otherTime ? ' · ' + otherTime : ''),
                            blockerCode: 'teacher_conflict',
                            isSoleOutsideAvailability: false,
                        };
                    }
                    if (targetRoomId > 0 && Number(other.roomId) === targetRoomId) {
                        return {
                            valid: false,
                            reason: 'Room ' + (roomLabel || other.room || '') + ' is occupied by ' + other.courseCode + otherClassPart,
                            blockerCode: 'room_conflict',
                            isSoleOutsideAvailability: false,
                        };
                    }
                    if (sharesSection) {
                        const secName = (sharedSection && sharedSection.label) || otherClass || this.selectedClassLabel(meeting) || meeting.class || '';
                        return {
                            valid: false,
                            reason: 'Section ' + secName + ' already has ' + other.courseCode + ' at this time',
                            blockerCode: 'section_conflict',
                            isSoleOutsideAvailability: false,
                        };
                    }
                } else if (sharesTeacher || sharesSection) {
                    const otherIsOnline = other.modality === 'Online' || (other.roomId === null && other.room === 'Online');
                    if (isOnlineMeeting !== otherIsOnline) {
                        const violatesTransition = Number(slotStart) < (Number(other.end) + 30) && (slotEnd + 30) > Number(other.start);
                        if (violatesTransition) {
                            return {
                                valid: false,
                                reason: 'Needs 30-min Online/On-campus buffer around ' + other.courseCode + (otherTime ? ' · ' + otherTime : ''),
                                blockerCode: 'modality_transition',
                                isSoleOutsideAvailability: false,
                            };
                        }
                    }
                }
            }

            if (targetFacultyId > 0 && avail) {
                if (avail.mode === 'windows') {
                    const fitsWindow = (avail.windows || []).some(w => Number(w.day) === day && Number(w.start) <= Number(slotStart) && Number(w.end) >= slotEnd);
                    if (!fitsWindow) {
                        return {
                            valid: false,
                            reason: (teacherName || 'Teacher') + ' is outside declared availability at this time',
                            blockerCode: 'outside_faculty_availability',
                            isSoleOutsideAvailability: Boolean(avail.canExpand),
                        };
                    }
                }
                const blockedByDecl = (avail.unavailability || []).some(u => Number(u.day) === day && Number(slotStart) < Number(u.end) && slotEnd > Number(u.start));
                if (blockedByDecl) {
                    return {
                        valid: false,
                        reason: (teacherName || 'Teacher') + ' is outside declared availability at this time',
                        blockerCode: 'outside_faculty_availability',
                        isSoleOutsideAvailability: Boolean(avail.canExpand),
                    };
                }
            }

            return { valid: true, reason: 'Available · Conflict-free', blockerCode: null, isSoleOutsideAvailability: false };
        },
        suggestedFreeSlots(limit = 3) {
            const meeting = this.selectedMeeting;
            if (!meeting) return [];
            const load = this.selectedTeacherLoadSummary();
            if (load && load.isOverloaded && load.added > 0) {
                return [];
            }

            const days = (this.dayOptions && this.dayOptions.length > 0)
                ? this.dayOptions.map(d => ({ number: Number(d.value), label: String(d.label || '') }))
                : (this.gridDays || []).map(d => ({ number: Number(d.number), label: String(d.label || '') }));
            const slots = (this.timeSlotOptions && this.timeSlotOptions.length > 0)
                ? this.timeSlotOptions.map(s => ({ value: String(s.value), minutes: Number(s.minutes) }))
                : (this.gridSlots || []).map(s => ({ value: String(s.startsAt), minutes: Number(s.start) }));
            const duration = Number(meeting.durationMinutes || ((meeting.end || 0) - (meeting.start || 0)) || 60);

            const spaced = [];
            const extras = [];
            const lastPickedStartByDay = {};

            for (const day of days) {
                for (const slot of slots) {
                    const isSelected = Number(this.editForm.day) === day.number && String(this.editForm.startsAt) === slot.value;
                    if (isSelected) continue;
                    const check = this.evaluateSlotForMeeting(
                        meeting,
                        day.number,
                        slot.minutes,
                        this.editForm.roomId,
                        this.editForm.facultyId
                    );
                    if (!check.valid) continue;

                    const entry = {
                        day: day.number,
                        dayLabel: day.label.slice(0, 3) || day.label,
                        fullDayLabel: day.label,
                        start: slot.value,
                        timeLabel: this.formatMinutesRange(slot.minutes, slot.minutes + duration),
                    };

                    const lastStart = lastPickedStartByDay[day.number];
                    if (lastStart === undefined || (slot.minutes - lastStart) >= Math.max(60, duration)) {
                        spaced.push(entry);
                        lastPickedStartByDay[day.number] = slot.minutes;
                        if (spaced.length >= limit) {
                            return spaced;
                        }
                    } else if (extras.length < limit) {
                        extras.push(entry);
                    }
                }
            }

            return spaced.concat(extras).slice(0, limit);
        },
        applySuggestedSlot(suggestion) {
            if (!suggestion) return;
            this.editForm.day = Number(suggestion.day);
            this.editForm.startsAt = String(suggestion.start);
        },
        slotClasses(dayNumber, startsAt) {
            const check = this.slotEvaluation(dayNumber, startsAt);
            if (!check) return {};
            const key = dayNumber + ':' + startsAt;
            return {
                'is-slot-available': check.valid && !check.isCurrent,
                'is-slot-current': check.isCurrent,
                'is-slot-blocked': !check.valid,
                'is-slot-hover': this.hoverSlotKey === key,
            };
        },
        slotCueText(dayNumber, startsAt, label) {
            const check = this.slotEvaluation(dayNumber, startsAt);
            if (!check) return '';
            if (check.isCurrent) return 'Current · ' + label;
            return check.valid ? ('Move here · ' + label) : check.reason;
        },
        slotAriaLabel(dayNumber, dayLabel, startsAt, label) {
            const check = this.slotEvaluation(dayNumber, startsAt);
            const meeting = this.activeMoveMeeting;
            const targetName = meeting ? (meeting.courseCode + (meeting.class ? ' ' + meeting.class : '')) : 'meeting';
            if (!check) {
                return dayLabel + ', ' + label;
            }
            if (check.isCurrent) {
                return dayLabel + ', ' + label + ': Current slot for ' + targetName + '.';
            }
            if (check.valid) {
                return dayLabel + ', ' + label + ': Available, conflict-free. Select to move ' + targetName + '.';
            }
            return dayLabel + ', ' + label + ': Unavailable (' + check.reason + ').';
        },
        onHoverMoveSlot(dayNumber, startsAt) {
            if (!this.editable || !this.activeMoveMeeting) return;
            const slot = (this.gridSlots || []).find(s => String(s.startsAt) === String(startsAt));
            if (slot) {
                this.dragPreview = this.buildDragPreviewForSlot(this.activeMoveMeeting, Number(dayNumber), slot);
            }
            const key = dayNumber + ':' + startsAt;
            if (this.hoverSlotKey !== key) {
                this.hoverSlotKey = key;
            }
        },
        onDragOverSlot(dayNumber, startsAt, event = null) {
            if (!this.editable || !this.activeMoveMeeting) return;
            if (event && event.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }
            this.onHoverMoveSlot(dayNumber, startsAt);
        },
        onDragLeaveSlot(dayNumber, startsAt) {
            const key = dayNumber + ':' + startsAt;
            if (this.hoverSlotKey === key) {
                this.hoverSlotKey = null;
                this.dragPreview = null;
            }
        },
        async moveToSlot(dayNumber, startsAt, dayLabel = '', timeLabel = '') {
            if (!this.editable || !this.activeMoveMeeting || this.isMovingSlot) return;
            const check = this.slotEvaluation(dayNumber, startsAt);
            if (check && check.isCurrent) {
                this.liveAnnouncement = 'Meeting is already scheduled in this slot.';
                if (!this.isKeyboardMoveMode) {
                    this.cancelMoveMode(false);
                }
                return;
            }
            if (check && !check.valid) {
                const meeting = this.activeMoveMeeting;
                const slot = (this.gridSlots || []).find(s => String(s.startsAt) === String(startsAt));
                const duration = meeting ? Number(meeting.durationMinutes || ((meeting.end || 0) - (meeting.start || 0)) || 60) : 60;
                const timeRange = slot ? this.formatMinutesRange(Number(slot.start), Number(slot.start) + duration) : timeLabel;
                const msg = this.formatDragBlockedMessage(
                    meeting?.courseCode || 'class',
                    dayLabel || this.resolveDayLabel(dayNumber),
                    timeRange,
                    check.reason
                );
                this.liveAnnouncement = msg;
                this.showMoveFeedback(msg);
                if (!this.isKeyboardMoveMode) {
                    this.cancelMoveMode(false);
                }
                return;
            }
            const meeting = this.activeMoveMeeting;
            const rowId = Number(meeting.rowId || meeting.id);
            const targetName = (meeting.courseCode || 'Meeting') + (meeting.class ? ' ' + meeting.class : '');
            const targetSlot = (this.gridSlots || []).find(s => String(s.startsAt) === String(startsAt));
            let nextOptimistic = null;
            if (targetSlot) {
                const duration = Number(meeting.durationMinutes || ((meeting.end || 0) - (meeting.start || 0)) || 60);
                const slotsCount = Math.max(1, (this.gridSlots || []).length);
                const slotsSpanned = Math.max(1, duration / 30);
                const geom = this.computeFootprintStyle(targetSlot.top, slotsSpanned, slotsCount);
                const rawRoom = String(meeting.room || '').trim();
                const roomPrimary = rawRoom.includes(' · ') ? rawRoom.split(' · ')[0].trim() : rawRoom;
                const cleanRoom = ['', 'Room unassigned', 'Room unavailable'].includes(rawRoom) ? '' : roomPrimary;
                const rawFaculty = String(meeting.faculty || '').trim();
                const cleanFaculty = ['', 'Faculty unassigned', 'Faculty unavailable'].includes(rawFaculty) ? '' : rawFaculty;
                nextOptimistic = {
                    id: meeting.id,
                    day: Number(dayNumber),
                    top: geom.top,
                    height: geom.height,
                    courseCode: String(meeting.courseCode || ''),
                    courseTitle: String(meeting.courseTitle || meeting.courseCode || ''),
                    compactTimeRange: this.formatCompactMinutesRange(Number(targetSlot.start), Number(targetSlot.start) + duration),
                    room: cleanRoom,
                    faculty: cleanFaculty,
                    isLab: this.meetingBadge(meeting) === 'LAB' || String(meeting.component || '') === 'Laboratory',
                };
            }
            this.selected = meeting.id;
            this.liveAnnouncement = 'Moving ' + targetName + (dayLabel && timeLabel ? (' to ' + dayLabel + ' at ' + timeLabel) : '') + '.';
            this.cancelMoveMode(false);
            if (rowId > 0 && this.$wire && typeof this.$wire.moveCandidateMeeting === 'function') {
                this.syncFiltersToWire();
                this.isMovingSlot = true;
                this.movingMeetingId = meeting.id;
                this.optimisticMove = nextOptimistic;
                try {
                    await this.$wire.moveCandidateMeeting(rowId, Number(dayNumber), String(startsAt));
                    this.moveFeedbackMessage = '';
                } catch (e) {
                    this.optimisticMove = null;
                    this.showMoveFeedback('Could not move meeting to that slot.');
                } finally {
                    this.optimisticMove = null;
                    this.isMovingSlot = false;
                    this.movingMeetingId = null;
                }
            }
        },
        onDropSlot(dayNumber, startsAt, dayLabel = '', timeLabel = '') {
            this.moveToSlot(dayNumber, startsAt, dayLabel, timeLabel);
        },
        onClickMoveSlot(dayNumber, startsAt, dayLabel = '', timeLabel = '') {
            this.moveToSlot(dayNumber, startsAt, dayLabel, timeLabel);
        },
        async togglePinSelected() {
            if (!this.editable || !this.selectedMeeting || this.isTogglingPin) return;
            const target = this.selectedMeeting;
            const rowId = Number(target.rowId || target.id);
            const prevPinned = Boolean(target.isPinned);
            target.isPinned = !prevPinned;
            if (rowId > 0 && this.$wire && typeof this.$wire.togglePinMeeting === 'function') {
                this.syncFiltersToWire();
                this.isTogglingPin = true;
                try {
                    await this.$wire.togglePinMeeting(rowId);
                } catch (e) {
                    target.isPinned = prevPinned;
                } finally {
                    this.isTogglingPin = false;
                }
            }
        },
        compatibleRoomsFor(meeting) {
            if (!meeting) return this.rooms;
            const badge = meeting.componentBadge || (meeting.component === 'Laboratory' ? 'LAB' : 'LEC');
            const reqType = (meeting.requiredRoomType || '').toUpperCase();
            const isLab = badge === 'LAB' || reqType.includes('LAB');
            const reqCap = Number(meeting.requiredCapacity || 0);
            const matching = this.rooms.filter(r => {
                const rt = (r.roomType || '').toUpperCase();
                const typeOk = isLab ? rt.includes('LAB') : !rt.includes('LAB');
                const capOk = reqCap <= 0 || Number(r.capacity || 0) >= reqCap || Number(r.id) === Number(meeting.roomId);
                return typeOk && capOk;
            });
            return matching.length > 0 ? matching : this.rooms;
        },
        qualifiedTeachersFor(meeting) {
            if (!meeting) return [];
            const list = this.qualifiedTeachersByCourse[meeting.courseCode] || [];
            if (list.length > 0) return list;
            if (meeting.facultyId && meeting.faculty) {
                return [{ id: meeting.facultyId, name: meeting.faculty }];
            }
            return [];
        },
        timeSlotOptionLabel(slot) {
            if (!slot) return '';
            if (!this.selectedMeeting) return slot.label;
            const check = this.evaluateSlotForMeeting(
                this.selectedMeeting,
                this.editForm.day,
                slot.minutes,
                this.editForm.roomId,
                this.editForm.facultyId
            );
            const isCurrent = Number(this.selectedMeeting.day) === Number(this.editForm.day)
                && this.selectedMeeting.startsAt === slot.value;
            if (isCurrent) {
                return check.valid ? (slot.label + ' · Current') : (slot.label + ' · Conflict');
            }
            return slot.label + (check.valid ? ' · Available' : ' · Conflict');
        },
        formatUnits(val) {
            const num = Number(val || 0);
            if (!Number.isFinite(num)) return '0';
            return Number(num.toFixed(2)).toString();
        },
        selectedTeacherLoadSummary() {
            const meeting = this.selectedMeeting;
            const facultyId = Number(this.editForm.facultyId || 0);
            if (!meeting || facultyId <= 0) return null;

            const sectionKeyFor = (m) => {
                if (m.sectionId) return 'sec:' + Number(m.sectionId);
                if (m.schedulingDemandId) return 'dem:' + Number(m.schedulingDemandId);
                return 'id:' + String(m.id);
            };

            const currentSections = {};
            for (const m of (this.meetings || [])) {
                if (!m || Number(m.facultyId || 0) !== facultyId) continue;
                const key = sectionKeyFor(m);
                const units = Number(m.creditUnits || 0);
                currentSections[key] = Math.max(currentSections[key] || 0, units);
            }

            const current = Object.values(currentSections).reduce((sum, u) => sum + u, 0);
            const targetKey = sectionKeyFor(meeting);
            const targetUnits = Number(meeting.creditUnits || 0);
            const alreadyTeachingSection = Object.prototype.hasOwnProperty.call(currentSections, targetKey);
            const added = alreadyTeachingSection ? 0 : targetUnits;
            const projected = Number((current + added).toFixed(2));

            const limitEntry = this.teacherLoadLimits[facultyId] || this.teacherLoadLimits[String(facultyId)] || null;
            const limit = limitEntry && limitEntry.limit !== null && limitEntry.limit !== undefined
                ? Number(limitEntry.limit)
                : (this.defaultMaxUnits !== null && this.defaultMaxUnits !== undefined ? Number(this.defaultMaxUnits) : null);

            const hasLimit = limit !== null && Number.isFinite(limit) && limit > 0;
            const remaining = hasLimit ? Number((limit - projected).toFixed(2)) : null;
            const isOverloaded = hasLimit && projected > limit + 0.0001;
            const excess = isOverloaded ? Number((projected - limit).toFixed(2)) : 0;
            const rawPct = hasLimit ? (projected / limit) * 100 : 0;
            const percent = hasLimit ? Math.min(100, Math.max(0, Math.round(rawPct))) : 0;
            const tone = isOverloaded ? 'is-over' : (hasLimit && rawPct >= 85 ? 'is-near' : 'is-ok');

            return {
                current: Number(current.toFixed(2)),
                added: Number(added.toFixed(2)),
                projected,
                limit: hasLimit ? Number(limit.toFixed(2)) : null,
                remaining,
                excess,
                isOverloaded,
                percent,
                tone,
                hasOverride: Boolean(limitEntry?.hasOverride),
            };
        },
        evaluateProposedEdit() {
            if (!this.selectedMeeting) {
                return { valid: true, reason: '', blockerCode: null, isSoleOutsideAvailability: false };
            }
            const slotObj = (this.timeSlotOptions || []).find(s => s.value === this.editForm.startsAt);
            const startMin = slotObj ? slotObj.minutes : 480;
            const slotCheck = this.evaluateSlotForMeeting(
                this.selectedMeeting,
                this.editForm.day,
                startMin,
                this.editForm.roomId,
                this.editForm.facultyId
            );
            const load = this.selectedTeacherLoadSummary();
            if (load && load.isOverloaded && load.added > 0) {
                return {
                    valid: false,
                    reason: 'Exceeds teacher load (' + this.formatUnits(load.projected) + '/' + this.formatUnits(load.limit) + ' units)',
                    blockerCode: 'teacher_load',
                    isSoleOutsideAvailability: false,
                };
            }
            return slotCheck;
        },
        canOfferAvailabilityExpansion() {
            if (!this.editable || !this.selectedMeeting) return false;
            const check = this.evaluateProposedEdit();
            const avail = this.availabilityForFaculty(this.editForm.facultyId);
            return Boolean(
                !check.valid
                && check.blockerCode === 'outside_faculty_availability'
                && check.isSoleOutsideAvailability
                && avail
                && avail.canExpand === true
            );
        },
        async submitExpandAvailability() {
            if (!this.canOfferAvailabilityExpansion() || this.isExpandingAvailability || this.isSavingEdit) return;
            const reason = String(this.expandAvailabilityReason || '').trim();
            if (reason === '') return;
            const rowId = Number(this.selectedMeeting.rowId || this.selectedMeeting.id);
            const day = Number(this.editForm.day || this.selectedMeeting.day || 1);
            const startsAt = String(this.editForm.startsAt || this.selectedMeeting.startsAt || '08:00');
            const isOnlineMeeting = this.selectedMeeting.modality === 'Online' || (this.selectedMeeting.roomId === null && this.selectedMeeting.room === 'Online');
            const roomId = isOnlineMeeting ? null : (this.editForm.roomId ? Number(this.editForm.roomId) : null);
            const facultyId = this.editForm.facultyId ? Number(this.editForm.facultyId) : null;
            if (rowId > 0 && this.$wire && typeof this.$wire.moveAndExpandTeacherAvailability === 'function') {
                this.syncFiltersToWire();
                this.isExpandingAvailability = true;
                try {
                    await this.$wire.moveAndExpandTeacherAvailability(rowId, day, startsAt, roomId, facultyId, reason);
                    this.expandAvailabilityReason = '';
                    this.liveAnnouncement = 'Schedule saved and teacher availability expanded.';
                    this.closeInspector();
                } catch (e) {
                } finally {
                    this.isExpandingAvailability = false;
                }
            }
        },
        async submitInlineEdit() {
            if (!this.editable || !this.selectedMeeting || this.isSavingEdit || this.isExpandingAvailability) return;
            if (!this.evaluateProposedEdit().valid) return;
            const rowId = Number(this.selectedMeeting.rowId || this.selectedMeeting.id);
            const day = Number(this.editForm.day || this.selectedMeeting.day || 1);
            const startsAt = String(this.editForm.startsAt || this.selectedMeeting.startsAt || '08:00');
            const isOnlineMeeting = this.isOnlineMeeting(this.selectedMeeting);
            const roomId = isOnlineMeeting ? null : (this.editForm.roomId ? Number(this.editForm.roomId) : null);
            const facultyId = this.editForm.facultyId ? Number(this.editForm.facultyId) : null;
            if (rowId > 0 && this.$wire && typeof this.$wire.updateCandidateMeeting === 'function') {
                this.syncFiltersToWire();
                this.isSavingEdit = true;
                try {
                    await this.$wire.updateCandidateMeeting(rowId, day, startsAt, roomId, facultyId);
                    this.closeInspector();
                } catch (e) {
                } finally {
                    this.isSavingEdit = false;
                }
            }
        }
    }"
    x-on:keydown.escape.window="if (activeMoveId !== null) { cancelMoveMode() }"
>
    @if ($interactive)
        @php
            $reactiveContextPayload = [
                'editable' => (bool) $editable,
                'isOfficial' => (bool) $isOfficial,
                'teachingGrid' => $scheduleContext['teachingGrid'] ?? [],
                'blockedPeriods' => $presentation['blockedPeriods'] ?? [],
                'teacherAvailability' => $scheduleContext['teacherAvailability'] ?? [],
                'calendarEventBlocks' => $scheduleContext['calendarEventBlocks'] ?? [],
                'teacherLoadLimits' => $scheduleContext['teacherLoadLimits'] ?? [],
                'defaultMaxUnits' => $scheduleContext['defaultMaxUnits'] ?? null,
                'rooms' => $scheduleContext['rooms'] ?? [],
                'qualifiedTeachersByCourse' => $scheduleContext['qualifiedTeachersByCourse'] ?? [],
                'dayOptions' => $scheduleContext['dayOptions'] ?? [],
                'timeSlotOptions' => $scheduleContext['timeSlotOptions'] ?? [],
                'sectionOptions' => $scheduleContext['sectionOptions'] ?? [],
                'facultyOptions' => $scheduleContext['facultyOptions'] ?? [],
                'roomOptions' => $scheduleContext['roomOptions'] ?? [],
                'programOptions' => $scheduleContext['programOptions'] ?? [],
                'yearOptions' => $scheduleContext['yearOptions'] ?? [],
                'gridDays' => $presentation['days'] ?? [],
                'gridSlots' => $gridSlots,
                'reviseOfficialUrl' => $scheduleContext['reviseOfficialUrl'] ?? '',
            ];
        @endphp
        <div wire:key="meetings-payload-{{ md5(json_encode($renderMeetings)) }}" x-init="syncServerMeetings({{ \Illuminate\Support\Js::from($renderMeetings) }})" hidden aria-hidden="true"></div>
        <div wire:key="context-payload-{{ md5(json_encode($reactiveContextPayload)) }}" x-init="syncServerContext({{ \Illuminate\Support\Js::from($reactiveContextPayload) }})" hidden aria-hidden="true"></div>
        @if ((int) $serverFilterSyncVersion > 0)
            <div
                wire:key="filters-payload-v{{ (int) $serverFilterSyncVersion }}"
                x-init="syncServerFilters({{ \Illuminate\Support\Js::from(['viewMode' => $resolvedInitialView, 'format' => $initialFormat, 'entityFilter' => (string) ($initialEntity ?? ''), 'programFilter' => (string) ($initialProgram ?? ''), 'yearFilter' => (string) ($initialYear ?? ''), 'searchQuery' => (string) ($initialSearch ?? '')]) }})"
                hidden
                aria-hidden="true"
            ></div>
        @endif
    @endif
    @if (! $embedded)<div class="tala-timetable-heading">
        <div>
            <h3>{{ $presentation['title'] }}</h3>
            <p>{{ $presentation['source'] }}</p>
        </div>
        @if (! $controlled)
        <div class="tala-timetable-controls" aria-label="Timetable view">
            <x-tala-navigation label="Timetable view"><x-filament::tabs.item x-on:click="mode = 'weekly'" x-bind:class="{'fi-active': mode === 'weekly'}" x-bind:aria-pressed="mode === 'weekly'">Weekly overview</x-filament::tabs.item><x-filament::tabs.item x-on:click="mode = 'list'" x-bind:class="{'fi-active': mode === 'list'}" x-bind:aria-pressed="mode === 'list'">Meeting list</x-filament::tabs.item></x-tala-navigation>
            @if (! $focused)
                <x-filament::button color="gray" x-on:click="$dispatch('open-modal', {id: '{{ $overviewId }}'})">Whole timetable</x-filament::button>
            @endif
        </div>
        @endif
    </div>
    @endif

    @if (($presentation['synthetic'] ?? false) && ! $embedded)<p class="tala-timetable-guide">Synthetic review data</p>@endif
    @if ($renderMeetings === [])
        <p class="tala-timetable-empty">No meetings are recorded for this version. Return to the timetable workflow to prepare or select a timetable.</p>
    @else
        @if ($interactive)
            <div class="tala-timetable-studio-main is-full-width">
                <div class="sr-only" role="status" aria-live="polite" aria-atomic="true" x-text="liveAnnouncement"></div>

                @php
                    $barProgramOptions = $scheduleContext['programOptions'] ?? [];
                    $barYearOptions = $scheduleContext['yearOptions'] ?? [];
                    $hasBarPrograms = count($barProgramOptions) >= 1;
                    $hasBarYears = count($barYearOptions) >= 1;
                @endphp
                <div class="tala-timetable-filterbar" role="region" aria-label="Timetable filters and layout controls">
                    <div class="tala-filterbar-primary">
                        <div class="tala-filterbar-pivot-group">
                            <x-tala-navigation compact label="View by" class="tala-interactive-view-tabs">
                                <x-filament::tabs.item
                                    alpine-active="viewMode === 'section'"
                                    x-bind:aria-pressed="viewMode === 'section'"
                                    x-on:click="setViewMode('section')"
                                >
                                    Section
                                </x-filament::tabs.item>
                                <x-filament::tabs.item
                                    alpine-active="viewMode === 'faculty'"
                                    x-bind:aria-pressed="viewMode === 'faculty'"
                                    x-on:click="setViewMode('faculty')"
                                >
                                    Teacher
                                </x-filament::tabs.item>
                                <x-filament::tabs.item
                                    alpine-active="viewMode === 'room'"
                                    x-bind:aria-pressed="viewMode === 'room'"
                                    x-on:click="setViewMode('room')"
                                >
                                    Room
                                </x-filament::tabs.item>
                                <x-filament::tabs.item
                                    alpine-active="viewMode === 'whole'"
                                    x-bind:aria-pressed="viewMode === 'whole'"
                                    x-on:click="setViewMode('whole')"
                                >
                                    All classes
                                </x-filament::tabs.item>
                            </x-tala-navigation>
                        </div>

                        <div class="tala-filterbar-primary-end">
                            <div class="tala-filterbar-format">
                                <x-tala-navigation compact label="Timetable format" class="tala-interactive-format-tabs">
                                    <x-filament::tabs.item
                                        icon="heroicon-o-calendar-days"
                                        alpine-active="mode === 'weekly'"
                                        x-bind:aria-pressed="mode === 'weekly'"
                                        x-on:click="setFormat('week')"
                                        title="View weekly timetable"
                                    >
                                        Week
                                    </x-filament::tabs.item>
                                    <x-filament::tabs.item
                                        icon="heroicon-o-list-bullet"
                                        alpine-active="mode === 'list'"
                                        x-bind:aria-pressed="mode === 'list'"
                                        x-on:click="setFormat('list')"
                                        title="View meeting list"
                                    >
                                        List
                                    </x-filament::tabs.item>
                                </x-tala-navigation>
                            </div>

                            <div class="tala-filterbar-search">
                                <label for="timetable-meeting-search" class="sr-only">Search meetings</label>
                                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                                    <x-filament::input
                                        id="timetable-meeting-search"
                                        type="search"
                                        placeholder="Search schedule…"
                                        maxlength="255"
                                        x-model="searchQuery"
                                    />
                                </x-filament::input.wrapper>
                            </div>
                        </div>
                    </div>

                    <div class="tala-filterbar-secondary">
                        <div class="tala-filterbar-scope-group" x-cloak x-show="viewMode !== 'whole' || {{ ($hasBarPrograms || $hasBarYears) ? 'true' : 'false' }}">
                            @if ($hasBarPrograms || $hasBarYears)
                                <div class="tala-filterbar-narrowing" x-cloak x-show="viewMode === 'section' || viewMode === 'whole'">
                                    @if ($hasBarPrograms)
                                        <div class="tala-filterbar-compact-select">
                                            <label for="{{ $overviewId }}-program-select" class="sr-only">Program</label>
                                            <x-filament::input.wrapper>
                                                <x-filament::input.select id="{{ $overviewId }}-program-select" x-model="programFilter" aria-label="Program">
                                                    <option value="">All programs</option>
                                                    @foreach ($barProgramOptions as $prog)
                                                        <option value="{{ $prog }}">{{ $prog }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                        </div>
                                    @endif
                                    @if ($hasBarYears)
                                        <div class="tala-filterbar-compact-select is-year">
                                            <label for="{{ $overviewId }}-year-select" class="sr-only">Year level</label>
                                            <x-filament::input.wrapper>
                                                <x-filament::input.select id="{{ $overviewId }}-year-select" x-model="yearFilter" aria-label="Year level">
                                                    <option value="">All years</option>
                                                    @foreach ($barYearOptions as $yr)
                                                        <option value="{{ $yr }}">{{ $yr }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </x-filament::input.wrapper>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            <div
                                class="tala-entity-combobox"
                                x-cloak
                                x-show="viewMode !== 'whole'"
                                x-on:click.outside="entityMenuOpen = false"
                                x-on:keydown.escape.stop="entityMenuOpen = false"
                            >
                                <button
                                    type="button"
                                    class="tala-entity-combobox__trigger"
                                    aria-haspopup="listbox"
                                    x-bind:aria-expanded="entityMenuOpen ? 'true' : 'false'"
                                    x-bind:aria-label="(viewMode === 'section' ? 'Student section: ' : (viewMode === 'faculty' ? 'Teacher: ' : 'Room: ')) + entityTriggerLabel"
                                    x-bind:title="entityTriggerLabel"
                                    x-on:click="toggleEntityMenu()"
                                >
                                    <span class="tala-entity-combobox__value" x-text="entityTriggerLabel"></span>
                                    <x-filament::icon icon="heroicon-m-chevron-down" class="tala-entity-combobox__chevron" aria-hidden="true" />
                                </button>

                                <div class="tala-entity-combobox__popover" x-cloak x-show="entityMenuOpen">
                                    <div class="tala-entity-combobox__popover-search">
                                        <label
                                            class="sr-only"
                                            for="{{ $overviewId }}-entity-search"
                                            x-text="viewMode === 'section' ? 'Find student section' : (viewMode === 'faculty' ? 'Find teacher' : 'Find room')"
                                        >Find</label>
                                        <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                                            <x-filament::input
                                                id="{{ $overviewId }}-entity-search"
                                                x-ref="entitySearchInput"
                                                type="search"
                                                x-model="entitySearch"
                                                x-on:input="onEntitySearchInput()"
                                                x-bind:placeholder="viewMode === 'section' ? 'Filter sections…' : (viewMode === 'faculty' ? 'Filter teachers…' : 'Filter rooms…')"
                                                maxlength="100"
                                            />
                                        </x-filament::input.wrapper>
                                    </div>

                                    <div class="tala-entity-combobox__list" role="listbox" x-show="viewMode === 'section'">
                                        <template x-if="searchedSectionOptions.length === 0">
                                            <p class="tala-entity-combobox__empty">No sections match</p>
                                        </template>
                                        <template x-for="sec in searchedSectionOptions" :key="sec.id">
                                            <button
                                                type="button"
                                                role="option"
                                                class="tala-entity-combobox__option"
                                                :class="{ 'is-selected': String(entityFilter) === String(sec.id) }"
                                                :aria-selected="String(entityFilter) === String(sec.id) ? 'true' : 'false'"
                                                x-on:click="selectEntityOption(sec.id)"
                                            >
                                                <span class="tala-entity-combobox__option-label" x-text="sec.label"></span>
                                                <x-filament::icon
                                                    icon="heroicon-m-check"
                                                    class="tala-entity-combobox__check"
                                                    x-show="String(entityFilter) === String(sec.id)"
                                                    aria-hidden="true"
                                                />
                                            </button>
                                        </template>
                                    </div>

                                    <div class="tala-entity-combobox__list" role="listbox" x-show="viewMode === 'faculty'">
                                        <button
                                            type="button"
                                            role="option"
                                            class="tala-entity-combobox__option"
                                            :class="{ 'is-selected': entityFilter === '' }"
                                            :aria-selected="entityFilter === '' ? 'true' : 'false'"
                                            x-on:click="selectEntityOption('')"
                                        >
                                            <span class="tala-entity-combobox__option-label">All teachers</span>
                                            <x-filament::icon icon="heroicon-m-check" class="tala-entity-combobox__check" x-show="entityFilter === ''" aria-hidden="true" />
                                        </button>
                                        <template x-for="fac in searchedFacultyOptions" :key="fac">
                                            <button
                                                type="button"
                                                role="option"
                                                class="tala-entity-combobox__option"
                                                :class="{ 'is-selected': entityFilter === fac }"
                                                :aria-selected="entityFilter === fac ? 'true' : 'false'"
                                                x-on:click="selectEntityOption(fac)"
                                            >
                                                <span class="tala-entity-combobox__option-label" x-text="fac"></span>
                                                <x-filament::icon icon="heroicon-m-check" class="tala-entity-combobox__check" x-show="entityFilter === fac" aria-hidden="true" />
                                            </button>
                                        </template>
                                    </div>

                                    <div class="tala-entity-combobox__list" role="listbox" x-show="viewMode === 'room'">
                                        <button
                                            type="button"
                                            role="option"
                                            class="tala-entity-combobox__option"
                                            :class="{ 'is-selected': entityFilter === '' }"
                                            :aria-selected="entityFilter === '' ? 'true' : 'false'"
                                            x-on:click="selectEntityOption('')"
                                        >
                                            <span class="tala-entity-combobox__option-label">All rooms</span>
                                            <x-filament::icon icon="heroicon-m-check" class="tala-entity-combobox__check" x-show="entityFilter === ''" aria-hidden="true" />
                                        </button>
                                        <template x-for="rm in searchedRoomOptions" :key="rm">
                                            <button
                                                type="button"
                                                role="option"
                                                class="tala-entity-combobox__option"
                                                :class="{ 'is-selected': entityFilter === rm }"
                                                :aria-selected="entityFilter === rm ? 'true' : 'false'"
                                                x-on:click="selectEntityOption(rm)"
                                            >
                                                <span class="tala-entity-combobox__option-label" x-text="rm"></span>
                                                <x-filament::icon icon="heroicon-m-check" class="tala-entity-combobox__check" x-show="entityFilter === rm" aria-hidden="true" />
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <span class="tala-filterbar-divider" aria-hidden="true" x-cloak x-show="(viewMode !== 'whole' || {{ ($hasBarPrograms || $hasBarYears) ? 'true' : 'false' }}) && hasTriageChips"></span>

                        <div class="tala-triage-chips" x-cloak x-show="hasTriageChips" role="toolbar" aria-label="Modality and status filters">
                            <button
                                type="button"
                                class="tala-triage-chip"
                                :class="{ 'is-active': triageFilter === 'all' }"
                                :aria-pressed="triageFilter === 'all' ? 'true' : 'false'"
                                x-on:click="triageFilter = 'all'"
                            >
                                <span>All</span>
                            </button>
                            <button
                                type="button"
                                class="tala-triage-chip"
                                x-show="faceToFaceCount > 0"
                                :class="{ 'is-active': triageFilter === 'face_to_face' }"
                                :aria-pressed="triageFilter === 'face_to_face' ? 'true' : 'false'"
                                x-on:click="toggleTriageFilter('face_to_face')"
                            >
                                <span>Face-to-face</span>
                                <span class="tala-triage-chip__count" x-text="faceToFaceCount"></span>
                            </button>
                            <button
                                type="button"
                                class="tala-triage-chip"
                                x-show="onlineCount > 0"
                                :class="{ 'is-active': triageFilter === 'online' }"
                                :aria-pressed="triageFilter === 'online' ? 'true' : 'false'"
                                x-on:click="toggleTriageFilter('online')"
                            >
                                <span>Online</span>
                                <span class="tala-triage-chip__count" x-text="onlineCount"></span>
                            </button>
                            <button
                                type="button"
                                class="tala-triage-chip"
                                x-show="pinnedCount > 0"
                                :class="{ 'is-active': triageFilter === 'locked' }"
                                :aria-pressed="triageFilter === 'locked' ? 'true' : 'false'"
                                x-on:click="toggleTriageFilter('locked')"
                            >
                                <span>Locked</span>
                                <span class="tala-triage-chip__count" x-text="pinnedCount"></span>
                            </button>
                            <button
                                type="button"
                                class="tala-triage-chip tala-triage-chip--warning"
                                x-show="needsReviewCount > 0"
                                :class="{ 'is-active': triageFilter === 'needs_review' }"
                                :aria-pressed="triageFilter === 'needs_review' ? 'true' : 'false'"
                                x-on:click="toggleTriageFilter('needs_review')"
                            >
                                <span>Needs review</span>
                                <span class="tala-triage-chip__count" x-text="needsReviewCount"></span>
                            </button>
                        </div>

                        <div class="tala-filterbar-summary">
                            <span class="tala-filterbar-scope-pill">
                                <strong x-text="visibleCount">{{ count($renderMeetings) }}</strong> / <span x-text="meetings.length">{{ count($renderMeetings) }}</span> meetings
                            </span>
                            <x-filament::button
                                type="button"
                                color="gray"
                                size="xs"
                                class="tala-interactive-clear-btn"
                                x-cloak
                                x-show="hasActiveFilters()"
                                x-on:click="clearAllFilters()"
                            >
                                Reset
                            </x-filament::button>
                        </div>
                    </div>
                </div>
        @elseif (! $controlled)
        <div class="tala-timetable-filters" x-data="{ open: false }">
            <button type="button" class="fi-btn fi-color-gray fi-outlined fi-size-sm" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()">
                <x-filament::icon icon="heroicon-o-funnel" class="h-4 w-4" aria-hidden="true" />
                <span>Filter by teacher, room, class or modality</span>
            </button>
            <div class="tala-timetable-filter-fields" x-cloak x-show="open">
                @foreach (['faculty' => 'Teacher', 'room' => 'Room', 'class' => 'Class', 'modality' => 'Modality'] as $field => $label)
                    <label>
                        <span>{{ $label }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select x-model="filters.{{ $field }}" x-on:change="selected = null">
                                <option value="">All {{ strtolower($label) }}</option>
                                @foreach ($presentation['filters'][$field] as $option)
                                    <option value="{{ $option }}">{{ $option }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                @endforeach
                <x-filament::button color="gray" x-on:click="filters = {faculty: '', room: '', class: '', modality: ''}; selected = null">Clear filters</x-filament::button>
            </div>
        </div>
        @endif
        @if (! $embedded)<p class="tala-timetable-guide">
            <span><span x-text="visibleCount">{{ count($renderMeetings) }}</span> of {{ count($renderMeetings) }} meetings shown.</span>
            Select a meeting to see its details.
            @if (! $presentation['snapshotAvailable'])
                Recorded calendar geometry is unavailable; the overview uses recorded meeting days and times.
            @endif
        </p>
        @endif
        <p x-cloak x-show="visibleCount === 0" class="tala-timetable-empty">
            No meetings match these filters.
            @if ($interactive)
                <button type="button" class="tala-inline-clear-link" x-on:click="clearAllFilters()">Clear filters</button>
            @else
                Clear the filters to see the full timetable.
            @endif
        </p>

        @if ($presentation['slots'] > 0 && $presentation['days'] !== [])
            @if ($showWindow)<p x-show="mode === 'weekly'" class="tala-timetable-window">Recorded teaching window · {{ $presentation['ticks'][0]['label'] }}–{{ $presentation['ticks'][count($presentation['ticks']) - 1]['label'] }}</p>@endif
            <div x-show="mode === 'weekly'" :class="{ 'is-print-dense': maxVisibleLanes > 4 }" class="tala-timetable-weekly" tabindex="0" role="region" aria-label="Weekly calendar, full recorded teaching window. Scroll to later hours." style="--timetable-days: {{ count($presentation['days']) }}; --timetable-slots: {{ $presentation['slots'] }};">
                <div class="tala-timetable-axis" aria-hidden="true">
                    <div class="tala-timetable-day-heading tala-timetable-axis-heading">Time</div>
                    <div class="tala-timetable-axis-body">
                        @foreach ($presentation['ticks'] as $tick)
                            <span @class(['tala-timetable-hour-label' => str_contains($tick['label'], ':00 '), 'tala-timetable-first-label' => $loop->first, 'tala-timetable-last-label' => $loop->last]) style="top: {{ $tick['offset'] }}%">{{ $tick['label'] }}</span>
                        @endforeach
                    </div>
                </div>
                @foreach ($presentation['days'] as $day)
                    <section @class(['tala-timetable-day', 'is-last-day' => $loop->last]) data-day-number="{{ $day['number'] }}" style="grid-column: {{ $loop->iteration + 1 }};" aria-label="{{ $day['label'] }} meetings">
                        <h2 class="tala-timetable-day-heading">{{ $day['label'] }}</h2>
                        <div class="tala-timetable-day-body">
                            @foreach ($presentation['ticks'] as $tick)
                                <span @class(['tala-timetable-rule', 'tala-timetable-hour-rule' => str_contains($tick['label'], ':00 ')]) aria-hidden="true" style="top: {{ $tick['offset'] }}%"></span>
                            @endforeach
                            @foreach ($presentation['blockedPeriods'] as $period)
                                @php
                                    $periodBreakKey = ($period['start'] ?? '').'-'.($period['end'] ?? '').'-'.($period['label'] ?? '');
                                @endphp
                                @if ($period['day'] === $day['number'] && ! isset($sharedBreakKeys[$periodBreakKey]))
                                    <span @class(['tala-timetable-break', 'tala-timetable-compact-break' => isset($period['start'], $period['end']) && $period['end'] - $period['start'] < 30]) style="top: {{ $period['top'] }}%; height: {{ $period['height'] }}%;" title="{{ $period['label'] }} · {{ $period['time'] }}">
                                        <span class="tala-timetable-break-heading"><x-filament::icon icon="heroicon-o-clock" /><strong>{{ $period['label'] }}</strong></span>
                                        <span class="tala-timetable-break-time">{{ $period['time'] }}</span>
                                    </span>
                                @endif
                            @endforeach

                            @if ($editable && $gridSlots !== [])
                                <div class="tala-timetable-slot-layer" :class="{ 'is-active': activeMoveId !== null, 'is-pointer-dragging': draggingId !== null }" :aria-hidden="activeMoveId === null ? 'true' : 'false'">
                                    @foreach ($gridSlots as $slot)
                                        <button
                                            type="button"
                                            class="tala-timetable-drop-slot"
                                            data-day="{{ $day['number'] }}"
                                            data-starts-at="{{ $slot['startsAt'] }}"
                                            style="top: {{ $slot['top'] }}%; height: {{ $slot['height'] }}%;"
                                            :tabindex="activeMoveId !== null && isSlotAvailable({{ $day['number'] }}, '{{ $slot['startsAt'] }}') ? 0 : -1"
                                            :aria-disabled="activeMoveId === null || !isSlotAvailable({{ $day['number'] }}, '{{ $slot['startsAt'] }}') ? 'true' : null"
                                            :aria-label="slotAriaLabel({{ $day['number'] }}, {{ \Illuminate\Support\Js::from($day['label']) }}, '{{ $slot['startsAt'] }}', {{ \Illuminate\Support\Js::from($slot['label']) }})"
                                            :class="slotClasses({{ $day['number'] }}, '{{ $slot['startsAt'] }}')"
                                            x-on:dragenter.prevent="onDragOverSlot({{ $day['number'] }}, '{{ $slot['startsAt'] }}', $event)"
                                            x-on:dragover.prevent="onDragOverSlot({{ $day['number'] }}, '{{ $slot['startsAt'] }}', $event)"
                                            x-on:dragleave="onDragLeaveSlot({{ $day['number'] }}, '{{ $slot['startsAt'] }}')"
                                            x-on:mouseenter="if (isKeyboardMoveMode) onHoverMoveSlot({{ $day['number'] }}, '{{ $slot['startsAt'] }}')"
                                            x-on:focus="if (isKeyboardMoveMode) onHoverMoveSlot({{ $day['number'] }}, '{{ $slot['startsAt'] }}')"
                                            x-on:drop.prevent="onDropSlot({{ $day['number'] }}, '{{ $slot['startsAt'] }}', {{ \Illuminate\Support\Js::from($day['label']) }}, {{ \Illuminate\Support\Js::from($slot['label']) }})"
                                            x-on:click="onClickMoveSlot({{ $day['number'] }}, '{{ $slot['startsAt'] }}', {{ \Illuminate\Support\Js::from($day['label']) }}, {{ \Illuminate\Support\Js::from($slot['label']) }})"
                                        >
                                            <span class="tala-timetable-slot-cue" aria-hidden="true" x-show="activeMoveId !== null && dragPreview === null" x-text="slotCueText({{ $day['number'] }}, '{{ $slot['startsAt'] }}', {{ \Illuminate\Support\Js::from($slot['label']) }})"></span>
                                        </button>
                                    @endforeach
                                    <template x-if="activeMoveId !== null && dragPreview !== null && Number(dragPreview.day) === {{ (int) $day['number'] }}">
                                        <div
                                            class="tala-timetable-drop-footprint"
                                            :class="{
                                                'is-valid': dragPreview && dragPreview.valid && !dragPreview.isCurrent,
                                                'is-blocked': dragPreview && !dragPreview.valid,
                                                'is-current': dragPreview && dragPreview.isCurrent,
                                            }"
                                            :style="{ top: dragPreview.top + '%', height: dragPreview.height + '%' }"
                                            aria-hidden="true"
                                        >
                                            <span class="tala-timetable-drop-footprint__pill" x-show="isKeyboardMoveMode" x-text="dragPreview ? dragPreview.pillText : ''"></span>
                                        </div>
                                    </template>
                                </div>
                            @endif

                            @if ($editable)
                                <template x-if="optimisticMove !== null && Number(optimisticMove.day) === {{ (int) $day['number'] }}">
                                    <div
                                        class="tala-timetable-optimistic-tile"
                                        :class="{ 'is-lab': optimisticMove.isLab, 'is-lec': !optimisticMove.isLab }"
                                        :style="{ top: optimisticMove.top + '%', height: optimisticMove.height + '%' }"
                                        aria-hidden="true"
                                    >
                                        <span class="tala-timetable-tile-header">
                                            <span class="tala-timetable-tile-identity">
                                                <span class="tala-timetable-tile-code" x-text="optimisticMove.courseCode"></span>
                                            </span>
                                            <span class="tala-timetable-optimistic-pill">Saving…</span>
                                        </span>
                                        <span class="tala-timetable-tile-body">
                                            <strong class="tala-timetable-course-title" x-text="optimisticMove.courseTitle"></strong>
                                            <span class="tala-timetable-tile-subline">
                                                <span class="tala-timetable-tile-time" x-text="optimisticMove.compactTimeRange"></span>
                                                <template x-if="optimisticMove.room">
                                                    <span x-text="' · ' + optimisticMove.room"></span>
                                                </template>
                                                <template x-if="optimisticMove.faculty">
                                                    <span x-text="' · ' + optimisticMove.faculty"></span>
                                                </template>
                                            </span>
                                        </span>
                                    </div>
                                </template>
                            @endif

                            @foreach ($renderMeetings as $meeting)
                                @if ($meeting['plottable'] && $meeting['day'] === $day['number'])
                                    @php
                                        [$startsAt, $endsAt] = array_pad(explode('–', $meeting['time'], 2), 2, '');
                                        $startMeridiem = \Illuminate\Support\Str::afterLast($startsAt, ' ');
                                        $endMeridiem = \Illuminate\Support\Str::afterLast($endsAt, ' ');
                                        $compactTime = ($startMeridiem !== '' && $startMeridiem === $endMeridiem)
                                            ? \Illuminate\Support\Str::beforeLast($startsAt, ' ').'–'.$endsAt
                                            : $meeting['time'];
                                        $rawRoom = trim((string) ($meeting['room'] ?? ''));
                                        $roomPrimary = str_contains($rawRoom, ' · ')
                                            ? trim(\Illuminate\Support\Str::before($rawRoom, ' · '))
                                            : $rawRoom;
                                        $roomLabel = in_array($rawRoom, ['', 'Room unassigned', 'Room unavailable'], true)
                                            ? ''
                                            : (\Illuminate\Support\Str::length($roomPrimary) > 18
                                                ? \Illuminate\Support\Str::limit($roomPrimary, 16, '…')
                                                : $roomPrimary);
                                        $rawClass = trim((string) ($meeting['class'] ?? ''));
                                        $rawCode = trim((string) ($meeting['courseCode'] ?? ''));
                                        $cleanClass = ($rawClass !== '' && $rawClass !== 'Class unavailable' && strcasecmp($rawClass, $rawCode) !== 0)
                                            ? trim((string) preg_replace('/^'.preg_quote($rawCode, '/').'\s*[·\-:]\s*/iu', '', $rawClass))
                                            : '';
                                        $componentBadge = $meeting['componentBadge'] ?? (($meeting['component'] ?? '') === 'Laboratory' ? 'LAB' : 'LEC');
                                        $courseCompKey = strtoupper(trim((string) ($meeting['courseCode'] ?? $meeting['courseTitle'] ?? '')));
                                        $isMixedComponent = (bool) ($meeting['hasMixedComponents'] ?? (count($courseComponentSets[$courseCompKey] ?? []) > 1));
                                        $isPinned = (bool) ($meeting['isPinned'] ?? false);
                                        $isLateImpact = (bool) ($meeting['isLateImpact'] ?? false);
                                        $hasConflict = ($meeting['status'] ?? '') === 'Conflict recorded' || (bool) ($meeting['offGrid'] ?? false);
                                        $activeSub = is_array($meeting['activeSubstitution'] ?? null) ? $meeting['activeSubstitution'] : null;
                                        $subRole = $activeSub !== null ? (string) ($activeSub['role'] ?? 'observer') : null;
                                        $subName = $activeSub !== null ? trim((string) ($activeSub['substitute_name'] ?? 'Substitute')) : '';
                                        $subOrigName = $activeSub !== null ? trim((string) ($activeSub['original_name'] ?? '')) : '';
                                        $subDateShort = $activeSub !== null ? trim((string) ($activeSub['short_date_range'] ?? $activeSub['date_range'] ?? '')) : '';
                                        $subDateFull = $activeSub !== null ? trim((string) ($activeSub['date_range'] ?? $subDateShort)) : '';
                                        $subBadgeLabel = match ($subRole) {
                                            'substitute' => 'Substituting',
                                            'leaving' => 'Covered by sub',
                                            'observer' => 'Sub',
                                            default => null,
                                        };
                                        $subLine = match ($subRole) {
                                            'substitute' => collect([
                                                $subOrigName !== '' ? 'Substituting for '.$subOrigName : 'Substituting',
                                                $subDateShort !== '' ? $subDateShort : null,
                                            ])->filter()->implode(' · '),
                                            'leaving', 'observer' => collect([
                                                'Sub: '.$subName,
                                                $subDateShort !== '' ? $subDateShort : null,
                                            ])->filter()->implode(' · '),
                                            default => '',
                                        };
                                        $subTooltip = match ($subRole) {
                                            'substitute' => trim('Substituting for '.($subOrigName !== '' ? $subOrigName : 'assigned teacher').($subDateFull !== '' ? ' ('.$subDateFull.')' : '')),
                                            'leaving', 'observer' => trim('Temporary substitute: '.$subName.($subDateFull !== '' ? ' ('.$subDateFull.')' : '')),
                                            default => '',
                                        };
                                        $teacherLabel = filled($meeting['faculty'] ?? null) && ! in_array($meeting['faculty'], ['Faculty unassigned', 'Faculty unavailable'], true)
                                            ? $meeting['faculty']
                                            : null;
                                        $metaSummary = collect([$meeting['time'], $rawRoom !== '' ? $rawRoom : null, $teacherLabel])->filter()->implode(' · ');
                                        $durationMins = (int) (($meeting['end'] ?? 0) - ($meeting['start'] ?? 0));
                                    @endphp
                                    <button
                                        type="button"
                                        wire:key="week-meeting-{{ $meeting['id'] }}"
                                        data-component="{{ $componentBadge }}"
                                        data-meeting-id="{{ $meeting['id'] }}"
                                        data-status="{{ $hasConflict ? 'conflict' : 'ok' }}"
                                        @if ($isLateImpact) data-late-impact="true" @endif
                                        @if ($activeSub !== null) data-substitution="true" data-substitution-role="{{ $subRole }}" @endif
                                        class="tala-timetable-meeting tala-timetable-tile {{ $componentBadge === 'LAB' || ($meeting['component'] ?? '') === 'Laboratory' ? 'tala-timetable-laboratory' : 'tala-timetable-lecture' }} {{ $durationMins > 0 && $durationMins < 60 ? 'tala-timetable-short-meeting' : ($durationMins <= 60 ? 'tala-timetable-compact-meeting' : '') }} {{ $isPinned ? 'is-pinned' : '' }} {{ $hasConflict ? 'is-conflict' : '' }} {{ $isLateImpact ? 'is-late-impact' : '' }} {{ $activeSub !== null ? 'is-substitution is-substitution-'.($subRole === 'substitute' ? 'covering' : 'covered') : '' }}"
                                        style="top: {{ $meeting['top'] }}%; height: {{ $meeting['height'] }}%; inset-inline-start: {{ $meeting['lane'] / $meeting['lanes'] * 100 }}%; width: {{ 100 / $meeting['lanes'] }}%;"
                                        :style="meetingStyle({{ \Illuminate\Support\Js::from($meeting['id']) }}, {{ $meeting['top'] }}, {{ $meeting['height'] }}, {{ $meeting['lane'] }}, {{ $meeting['lanes'] }})"
                                        x-show="matches(meetings.find(meeting => meeting.id === {{ \Illuminate\Support\Js::from($meeting['id']) }}))"
                                        @if ($editable)
                                            draggable="false"
                                            data-tala-draggable="true"
                                            x-on:dragstart.prevent
                                            x-on:pointerdown="onMeetingPointerDown({{ \Illuminate\Support\Js::from($meeting['id']) }}, $event)"
                                            :class="{ 'is-selected': selected === {{ \Illuminate\Support\Js::from($meeting['id']) }}, 'is-dragging': draggingId === {{ \Illuminate\Support\Js::from($meeting['id']) }}, 'is-moving': movingMeetingId === {{ \Illuminate\Support\Js::from($meeting['id']) }}, 'is-optimistic-source': optimisticMove !== null && String(optimisticMove.id) === String({{ \Illuminate\Support\Js::from($meeting['id']) }}), 'is-pinned': isMeetingPinned({{ \Illuminate\Support\Js::from($meeting['id']) }}) }"
                                        @elseif ($interactive)
                                            :class="{ 'is-selected': selected === {{ \Illuminate\Support\Js::from($meeting['id']) }} }"
                                        @endif
                                        @if ($nativeDetails)
                                            wire:click="mountAction('viewMeeting', {}, { table: true, recordKey: '{{ $meeting['id'] }}' })"
                                            aria-haspopup="dialog"
                                        @else
                                            x-on:click="openInspector({{ \Illuminate\Support\Js::from($meeting['id']) }}, $event)"
                                            aria-haspopup="dialog"
                                            aria-controls="{{ $inspectorId }}"
                                            :aria-expanded="inspectorOpen && selected === {{ \Illuminate\Support\Js::from($meeting['id']) }} ? 'true' : 'false'"
                                        @endif
                                        aria-label="{{ $meeting['courseCode'] }}, {{ $meeting['courseTitle'] }}, {{ $meeting['class'] }}, {{ $day['label'] }} {{ $meeting['time'] }}, {{ $meeting['faculty'] }}, {{ $meeting['room'] }}, {{ $meeting['component'] }} ({{ $componentBadge }}), {{ $meeting['modality'] }}{{ $isPinned ? ', Locked' : '' }}{{ $isLateImpact ? ', Late availability impact' : '' }}{{ $activeSub !== null ? ', '.$subTooltip : '' }}{{ $meeting['offGrid'] ? ', outside recorded teaching grid' : '' }}"
                                    >
                                        @php
                                            $coursePrefixPattern = '/^'.preg_quote(str_replace(' ', '', (string) $meeting['courseCode']), '/').'[-_\s]+/i';
                                            $shortSection = $cleanClass !== '' ? trim((string) preg_replace($coursePrefixPattern, '', $cleanClass)) : '';
                                            $shortSection = $shortSection !== '' ? $shortSection : $cleanClass;
                                            $tileSectionLabel = trim((string) ($meeting['sectionDisplay'] ?? ''));
                                            if ($tileSectionLabel === '' && $shortSection !== '') {
                                                $tileSectionLabel = \App\Filament\Pages\TermTimetable::formatSectionDisplayLabel($shortSection);
                                            }
                                            $tileMetaSummary = collect([
                                                $tileSectionLabel !== '' ? $tileSectionLabel : null,
                                                $meeting['time'],
                                                $rawRoom !== '' ? $rawRoom : null,
                                                $hideFaculty ? null : $teacherLabel,
                                            ])->filter()->implode(' · ');
                                        @endphp
                                        <span class="tala-timetable-tile-header">
                                            <span class="tala-timetable-tile-identity">
                                                @if ($editable)
                                                    <span class="tala-timetable-drag-grip" aria-hidden="true">
                                                        <svg viewBox="0 0 12 12" width="12" height="12" fill="currentColor" focusable="false">
                                                            <circle cx="3.5" cy="2.5" r="1.1"/><circle cx="8.5" cy="2.5" r="1.1"/>
                                                            <circle cx="3.5" cy="6" r="1.1"/><circle cx="8.5" cy="6" r="1.1"/>
                                                            <circle cx="3.5" cy="9.5" r="1.1"/><circle cx="8.5" cy="9.5" r="1.1"/>
                                                        </svg>
                                                    </span>
                                                @endif
                                                <span class="tala-timetable-tile-code">{{ $meeting['courseCode'] }}</span>
                                            </span>
                                            <span class="tala-timetable-tile-badges">
                                                <span
                                                    class="tala-timetable-pin-badge"
                                                    title="Locked slot"
                                                    @if (! $isPinned) x-cloak @endif
                                                    x-show="isMeetingPinned({{ \Illuminate\Support\Js::from($meeting['id']) }})"
                                                >
                                                    <x-filament::icon icon="heroicon-m-lock-closed" />
                                                    <span class="sr-only">Locked</span>
                                                </span>
                                                @if ($hasConflict)
                                                    <span class="tala-timetable-status-dot is-conflict" title="Conflict recorded">
                                                        <x-filament::icon icon="heroicon-m-exclamation-triangle" />
                                                        <span class="sr-only">Needs review</span>
                                                    </span>
                                                @elseif ($isLateImpact)
                                                    <span class="tala-timetable-status-dot is-warning" title="Affected by late faculty availability change">
                                                        <x-filament::icon icon="heroicon-m-exclamation-circle" />
                                                        <span class="sr-only">Late impact</span>
                                                    </span>
                                                @endif
                                                @if ($activeSub !== null && $subBadgeLabel !== null)
                                                    <span
                                                        class="tala-timetable-sub-badge {{ $subRole === 'substitute' ? 'is-covering' : 'is-covered' }}"
                                                        title="{{ $subTooltip }}"
                                                    >{{ $subBadgeLabel }}</span>
                                                @endif
                                                @if ($isMixedComponent)
                                                    <span class="tala-timetable-component-badge {{ $componentBadge === 'LAB' ? 'is-lab' : 'is-lec' }}">{{ $componentBadge }}</span>
                                                @endif
                                            </span>
                                        </span>
                                        <span class="tala-timetable-tile-body">
                                            <strong class="tala-timetable-course-title">{{ $meeting['courseTitle'] ?: $meeting['courseCode'] }}</strong>
                                            <span class="tala-timetable-tile-subline" title="{{ $tileMetaSummary }}">
                                                <span class="tala-timetable-tile-time">{{ $compactTime }}</span>
                                                @if ($tileSectionLabel !== '')
                                                    <span
                                                        class="tala-timetable-tile-class"
                                                        @if ($interactive) x-show="viewMode !== 'section'" @endif
                                                        title="{{ $tileSectionLabel }}"
                                                    >{{ $tileSectionLabel }}</span>
                                                @endif
                                                @if ($roomLabel !== '')
                                                    <span
                                                        class="tala-timetable-tile-room"
                                                        @if ($interactive) x-show="viewMode !== 'room'" @endif
                                                    >{{ $roomLabel }}</span>
                                                @endif
                                                @if (! $hideFaculty && $teacherLabel !== null)
                                                    <span
                                                        class="tala-timetable-tile-teacher"
                                                        @if ($interactive) x-show="viewMode !== 'faculty'" @endif
                                                    >{{ $teacherLabel }}</span>
                                                @endif
                                            </span>
                                            @if ($activeSub !== null && $subLine !== '')
                                                <span class="tala-timetable-tile-subnote" title="{{ $subTooltip }}">{{ $subLine }}</span>
                                            @endif
                                        </span>
                                        @if ($meeting['offGrid'])<span class="tala-timetable-attention" title="Outside recorded teaching grid">Outside grid</span>@endif
                                    </button>
                                @endif
                            @endforeach
                        </div>
                    </section>
                @endforeach
                @if ($sharedFullWidthBreaks !== [])
                    <div class="tala-timetable-shared-breaks" aria-hidden="true">
                        <div class="tala-timetable-day-heading is-spacer">&nbsp;</div>
                        <div class="tala-timetable-shared-breaks-body">
                            @foreach ($sharedFullWidthBreaks as $sharedBreak)
                                <div
                                    class="tala-timetable-shared-break"
                                    style="top: {{ $sharedBreak['top'] }}%; height: {{ $sharedBreak['height'] }}%;"
                                    title="{{ $sharedBreak['displayLabel'] }} · {{ $sharedBreak['time'] }}"
                                >
                                    <span class="tala-timetable-shared-break__label">{{ $sharedBreak['displayLabel'] }} · {{ $sharedBreak['compactTime'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        @endif

        <div class="tala-timetable-list" :class="{'tala-timetable-list-active': mode === 'list'}">
            @php
                $listDayTabs = [
                    ['value' => 'all', 'label' => 'All days'],
                    ...collect($presentation['days'] ?? [])->map(fn (array $day): array => [
                        'value' => (int) $day['number'],
                        'label' => \Illuminate\Support\Str::limit((string) ($day['short'] ?? $day['label']), 3, ''),
                        'fullLabel' => (string) $day['label'],
                    ])->all(),
                ];
            @endphp
            <div class="tala-timetable-list-toolbar" x-cloak x-show="mode === 'list'" role="toolbar" aria-label="Filter list by day of week">
                <div class="tala-timetable-day-pills">
                    @foreach ($listDayTabs as $dayTab)
                        <button
                            type="button"
                            class="tala-timetable-day-pill"
                            :class="{ 'is-active': String(selectedListDay) === '{{ $dayTab['value'] }}' }"
                            :aria-pressed="String(selectedListDay) === '{{ $dayTab['value'] }}' ? 'true' : 'false'"
                            x-on:click="selectedListDay = {{ is_int($dayTab['value']) ? $dayTab['value'] : "'all'" }}"
                            @if (! empty($dayTab['fullLabel'])) title="{{ $dayTab['fullLabel'] }}" @endif
                        >
                            {{ $dayTab['label'] }}
                        </button>
                    @endforeach
                </div>
            </div>
            @foreach ($renderMeetings as $meeting)
                @php
                    $componentBadge = $meeting['componentBadge'] ?? (($meeting['component'] ?? '') === 'Laboratory' ? 'LAB' : 'LEC');
                    $courseCompKey = strtoupper(trim((string) ($meeting['courseCode'] ?? $meeting['courseTitle'] ?? '')));
                    $isMixedComponent = (bool) ($meeting['hasMixedComponents'] ?? (count($courseComponentSets[$courseCompKey] ?? []) > 1));
                    $isLab = $componentBadge === 'LAB' || ($meeting['component'] ?? '') === 'Laboratory';
                    $isPinned = (bool) ($meeting['isPinned'] ?? false);
                    $isLateImpact = (bool) ($meeting['isLateImpact'] ?? false);
                    $listActiveSub = is_array($meeting['activeSubstitution'] ?? null) ? $meeting['activeSubstitution'] : null;
                    $listSubRole = $listActiveSub !== null ? (string) ($listActiveSub['role'] ?? 'observer') : null;
                    $listSubName = $listActiveSub !== null ? trim((string) ($listActiveSub['substitute_name'] ?? 'Substitute')) : '';
                    $listSubOrigName = $listActiveSub !== null ? trim((string) ($listActiveSub['original_name'] ?? '')) : '';
                    $listSubDateShort = $listActiveSub !== null ? trim((string) ($listActiveSub['short_date_range'] ?? $listActiveSub['date_range'] ?? '')) : '';
                    $listSubDateFull = $listActiveSub !== null ? trim((string) ($listActiveSub['date_range'] ?? $listSubDateShort)) : '';
                    $listSubBadgeLabel = match ($listSubRole) {
                        'substitute' => 'Substituting',
                        'leaving' => 'Covered by sub',
                        'observer' => 'Sub',
                        default => null,
                    };
                    $listSubLine = match ($listSubRole) {
                        'substitute' => collect([
                            $listSubOrigName !== '' ? 'Substituting for '.$listSubOrigName : 'Substituting',
                            $listSubDateShort !== '' ? $listSubDateShort : null,
                        ])->filter()->implode(' · '),
                        'leaving', 'observer' => collect([
                            'Sub: '.$listSubName,
                            $listSubDateShort !== '' ? $listSubDateShort : null,
                        ])->filter()->implode(' · '),
                        default => '',
                    };
                    $listSubTooltip = match ($listSubRole) {
                        'substitute' => trim('Substituting for '.($listSubOrigName !== '' ? $listSubOrigName : 'assigned teacher').($listSubDateFull !== '' ? ' ('.$listSubDateFull.')' : '')),
                        'leaving', 'observer' => trim('Temporary substitute: '.$listSubName.($listSubDateFull !== '' ? ' ('.$listSubDateFull.')' : '')),
                        default => '',
                    };
                    $rawListClass = trim((string) ($meeting['class'] ?? ''));
                    $rawListCode = trim((string) ($meeting['courseCode'] ?? ''));
                    $cleanListClass = ($rawListClass !== '' && $rawListClass !== 'Class unavailable' && strcasecmp($rawListClass, $rawListCode) !== 0)
                        ? trim((string) preg_replace('/^'.preg_quote($rawListCode, '/').'\s*[·\-:]\s*/iu', '', $rawListClass))
                        : '';
                    $displayListSection = trim((string) ($meeting['sectionDisplay'] ?? ''));
                    if ($displayListSection === '' && $cleanListClass !== '') {
                        $displayListSection = \App\Filament\Pages\TermTimetable::formatSectionDisplayLabel($cleanListClass);
                    }
                @endphp
                @if ($nativeDetails)
                    <div wire:key="list-meeting-{{ $meeting['id'] }}" class="tala-timetable-list-meeting {{ ! $meeting['plottable'] ? 'tala-timetable-unplaced' : '' }}" x-show="matches(meetings.find(meeting => meeting.id === {{ \Illuminate\Support\Js::from($meeting['id']) }}))@if ($interactive) && isListRowOnCurrentPage({{ \Illuminate\Support\Js::from($meeting['id']) }})@endif" :hidden="mode === 'list' && !matchesListDay(meetings.find(meeting => meeting.id === {{ \Illuminate\Support\Js::from($meeting['id']) }}))">
                        <button type="button" aria-haspopup="dialog" class="tala-timetable-mobile-meeting {{ $isLab ? 'is-lab' : 'is-lec' }} {{ $isLateImpact ? 'is-late-impact' : '' }} {{ $listActiveSub !== null ? 'is-substitution is-substitution-'.($listSubRole === 'substitute' ? 'covering' : 'covered') : '' }}" data-component="{{ $componentBadge }}" @if ($isLateImpact) data-late-impact="true" @endif @if ($listActiveSub !== null) data-substitution="true" data-substitution-role="{{ $listSubRole }}" @endif wire:click="mountAction('viewMeeting', {}, { table: true, recordKey: '{{ $meeting['id'] }}' })">
                            <span class="tala-timetable-list-time">
                                <strong class="tala-timetable-list-day">{{ $meeting['dayLabel'] }}</strong>
                                <span class="tala-timetable-list-clock">{{ $meeting['time'] }}</span>
                            </span>
                            <span class="tala-timetable-mobile-course">
                                <span class="tala-timetable-list-primary">
                                    <span class="tala-timetable-tile-code">{{ $meeting['courseCode'] }}</span>
                                    <strong class="tala-timetable-list-course-name">{{ $meeting['courseTitle'] ?: $meeting['courseCode'] }}</strong>
                                    @if ($displayListSection !== '')
                                        <span class="tala-timetable-list-section" @if ($interactive) x-show="viewMode !== 'section'" @endif>· {{ $displayListSection }}</span>
                                    @endif
                                    @if ($isMixedComponent)
                                        <span class="tala-timetable-component-badge {{ $isLab ? 'is-lab' : 'is-lec' }}">{{ $componentBadge }}</span>
                                    @endif
                                    @if ($isLateImpact)
                                        <span class="tala-timetable-late-badge">Late impact</span>
                                    @endif
                                    @if ($listActiveSub !== null && $listSubBadgeLabel !== null)
                                        <span class="tala-timetable-sub-badge {{ $listSubRole === 'substitute' ? 'is-covering' : 'is-covered' }}" title="{{ $listSubTooltip }}">{{ $listSubBadgeLabel }}</span>
                                    @endif
                                    @if ($listActiveSub !== null && $listSubLine !== '')
                                        <span class="tala-timetable-list-subnote">{{ $listSubLine }}</span>
                                    @endif
                                </span>
                            </span>
                            <span class="tala-timetable-meeting-room">
                                <span class="tala-timetable-list-room" @if ($interactive) x-show="viewMode !== 'room'" @endif>{{ $meeting['room'] }}</span>
                                @if (! $hideFaculty)
                                    <span class="tala-timetable-list-teacher" @if ($interactive) x-show="viewMode !== 'faculty'" @endif>{{ $meeting['faculty'] ?? 'View details' }}</span>
                                @endif
                            </span>
                        </button>
                    </div>
                @else
                <div wire:key="list-meeting-{{ $meeting['id'] }}" class="tala-timetable-list-meeting {{ ! $meeting['plottable'] ? 'tala-timetable-unplaced' : '' }}" x-show="matches(meetings.find(meeting => meeting.id === {{ \Illuminate\Support\Js::from($meeting['id']) }}))@if ($interactive) && isListRowOnCurrentPage({{ \Illuminate\Support\Js::from($meeting['id']) }})@endif" :hidden="mode === 'list' && !matchesListDay(meetings.find(meeting => meeting.id === {{ \Illuminate\Support\Js::from($meeting['id']) }}))">
                    <button
                        type="button"
                        class="tala-timetable-mobile-meeting {{ $isLab ? 'is-lab' : 'is-lec' }} {{ $isLateImpact ? 'is-late-impact' : '' }} {{ $listActiveSub !== null ? 'is-substitution is-substitution-'.($listSubRole === 'substitute' ? 'covering' : 'covered') : '' }}"
                        data-component="{{ $componentBadge }}"
                        @if ($isLateImpact) data-late-impact="true" @endif
                        @if ($listActiveSub !== null) data-substitution="true" data-substitution-role="{{ $listSubRole }}" @endif
                        :class="{ 'is-selected': selected === {{ \Illuminate\Support\Js::from($meeting['id']) }} }"
                        aria-haspopup="dialog"
                        aria-controls="{{ $inspectorId }}"
                        :aria-expanded="inspectorOpen && selected === {{ \Illuminate\Support\Js::from($meeting['id']) }} ? 'true' : 'false'"
                        x-on:click="openInspector({{ \Illuminate\Support\Js::from($meeting['id']) }}, $event)"
                    >
                        <span class="tala-timetable-list-time">
                            <strong class="tala-timetable-list-day">{{ $meeting['dayLabel'] }}</strong>
                            <span class="tala-timetable-list-clock">{{ $meeting['time'] }}</span>
                        </span>
                        <span class="tala-timetable-mobile-course">
                            <span class="tala-timetable-list-primary">
                                <span class="tala-timetable-tile-code">{{ $meeting['courseCode'] }}</span>
                                <strong class="tala-timetable-list-course-name">{{ $meeting['courseTitle'] ?: $meeting['courseCode'] }}</strong>
                                @if ($displayListSection !== '')
                                    <span class="tala-timetable-list-section" @if ($interactive) x-show="viewMode !== 'section'" @endif>· {{ $displayListSection }}</span>
                                @endif
                                @if ($isMixedComponent)
                                    <span class="tala-timetable-component-badge {{ $isLab ? 'is-lab' : 'is-lec' }}">{{ $componentBadge }}</span>
                                @endif
                                @if ($isLateImpact)
                                    <span class="tala-timetable-late-badge">Late impact</span>
                                @endif
                                @if ($listActiveSub !== null && $listSubBadgeLabel !== null)
                                    <span class="tala-timetable-sub-badge {{ $listSubRole === 'substitute' ? 'is-covering' : 'is-covered' }}" title="{{ $listSubTooltip }}">{{ $listSubBadgeLabel }}</span>
                                @endif
                                @if ($listActiveSub !== null && $listSubLine !== '')
                                    <span class="tala-timetable-list-subnote">{{ $listSubLine }}</span>
                                @endif
                                <span @if (! $isPinned) x-cloak @endif x-show="isMeetingPinned({{ \Illuminate\Support\Js::from($meeting['id']) }})" class="tala-timetable-pin-inline">· Locked</span>
                            </span>
                        </span>
                        <span class="tala-timetable-meeting-room">
                            <span class="tala-timetable-list-room" @if ($interactive) x-show="viewMode !== 'room'" @endif>{{ $meeting['room'] }}</span>
                            @if (! $hideFaculty)
                                <span class="tala-timetable-list-teacher" @if ($interactive) x-show="viewMode !== 'faculty'" @endif>{{ $meeting['faculty'] ?? 'View details' }}</span>
                            @endif
                        </span>
                    </button>
                </div>
                @endif
            @endforeach
            @if ($interactive)
                <nav
                    class="fi-pagination tala-timetable-list-pagination"
                    aria-label="Pagination navigation"
                    x-cloak
                    x-show="mode === 'list' && filteredListMeetings.length > 25"
                >
                    <span class="fi-pagination-overview">
                        Showing <span x-text="listStartIndex"></span> to <span x-text="listEndIndex"></span> of <span x-text="filteredListMeetings.length"></span> results
                    </span>

                    <div class="fi-pagination-records-per-page-select-ctn">
                        <label class="fi-pagination-records-per-page-select fi-compact">
                            <x-filament::input.wrapper>
                                <x-filament::input.select x-model="listPageSize" aria-label="Per page">
                                    <option value="25">25</option>
                                    <option value="50">50</option>
                                    <option value="all">All</option>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                            <span class="fi-sr-only">Per page</span>
                        </label>

                        <label class="fi-pagination-records-per-page-select">
                            <x-filament::input.wrapper prefix="Per page">
                                <x-filament::input.select x-model="listPageSize" aria-label="Per page">
                                    <option value="25">25</option>
                                    <option value="50">50</option>
                                    <option value="all">All</option>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                    </div>

                    <ol class="fi-pagination-items" x-show="listPageSize !== 'all' && listTotalPages > 1">
                        <li class="fi-pagination-item" x-show="listPage > 1">
                            <button
                                type="button"
                                class="fi-pagination-item-btn"
                                aria-label="Previous"
                                rel="prev"
                                x-on:click="setListPage(listPage - 1)"
                            >
                                <x-filament::icon icon="heroicon-m-chevron-left" class="fi-icon fi-size-md" aria-hidden="true" />
                            </button>
                        </li>

                        <template x-for="(p, pIdx) in listPageNumbers" :key="'pg-' + pIdx + '-' + p">
                            <li
                                class="fi-pagination-item"
                                :class="{ 'fi-active': Number(p) === Number(listPage), 'fi-disabled': p === '…' }"
                            >
                                <button
                                    type="button"
                                    class="fi-pagination-item-btn"
                                    :disabled="p === '…'"
                                    :aria-current="Number(p) === Number(listPage) ? 'page' : null"
                                    x-on:click="if (p !== '…') setListPage(p)"
                                >
                                    <span class="fi-pagination-item-label" x-text="p"></span>
                                </button>
                            </li>
                        </template>

                        <li class="fi-pagination-item" x-show="listPage < listTotalPages">
                            <button
                                type="button"
                                class="fi-pagination-item-btn"
                                aria-label="Next"
                                rel="next"
                                x-on:click="setListPage(listPage + 1)"
                            >
                                <x-filament::icon icon="heroicon-m-chevron-right" class="fi-icon fi-size-md" aria-hidden="true" />
                            </button>
                        </li>
                    </ol>
                </nav>
            @endif
        </div>
        @if (collect($renderMeetings)->contains('plottable', false))
            <p class="tala-timetable-guide">Some meetings have an invalid or missing day or time. They remain visible in the meeting list.</p>
        @endif

        @if ($interactive)
            @php
                $hasDockSlot = isset($draftDock) && trim((string) $draftDock) !== '';
            @endphp
            @if ($editable || $hasDockSlot)
                <div
                    class="tala-studio-draft-dock"
                    role="toolbar"
                    aria-label="Draft timetable actions"
                    :class="{
                        'is-move-mode': activeMoveMeeting !== null || isMovingSlot || moveFeedbackMessage !== '',
                        'is-blocked-hover': activeMoveMeeting !== null && dragPreview !== null && !dragPreview.valid,
                    }"
                    @if (! $hasDockSlot)
                        x-cloak
                        x-show="activeMoveMeeting !== null || isMovingSlot || moveFeedbackMessage !== ''"
                    @endif
                >
                    @if ($editable)
                        <div
                            class="tala-studio-draft-dock__move"
                            :class="{ 'is-feedback': dragPreview !== null && !dragPreview.valid }"
                            x-cloak
                            x-show="activeMoveMeeting !== null"
                        >
                            <template x-if="dragPreview !== null && !dragPreview.valid">
                                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            </template>
                            <template x-if="dragPreview === null || dragPreview.valid">
                                <span class="tala-move-slot-banner__pulse" aria-hidden="true"></span>
                            </template>
                            <span class="tala-studio-draft-dock__move-text">
                                <template x-if="dragPreview !== null && !dragPreview.valid">
                                    <span>
                                        <strong x-text="(dragPreview.dayLabel ? dragPreview.dayLabel.slice(0, 3) + ' ' : '') + dragPreview.compactTimeRange + ' blocked'"></strong>
                                        <span x-text="' · ' + dragPreview.reason"></span>
                                    </span>
                                </template>
                                <template x-if="dragPreview !== null && dragPreview.valid && !dragPreview.isCurrent">
                                    <span>
                                        Drop <strong x-text="activeMoveMeeting?.courseCode || 'class'"></strong>
                                        on <strong x-text="(dragPreview.dayLabel ? dragPreview.dayLabel.slice(0, 3) + ' · ' : '') + dragPreview.compactTimeRange"></strong>
                                        <span class="tala-move-slot-banner__meta" x-text="(activeMoveMeeting?.faculty ? ' · ' + activeMoveMeeting.faculty : '') + (activeMoveMeeting?.room ? ' · ' + activeMoveMeeting.room : '')"></span>
                                    </span>
                                </template>
                                <template x-if="dragPreview === null || dragPreview.isCurrent">
                                    <span>
                                        Moving <strong x-text="(activeMoveMeeting?.courseCode || '') + (activeMoveMeeting?.class ? ' · ' + activeMoveMeeting.class : '')"></strong>
                                        <span class="tala-move-slot-banner__meta">(<span x-text="activeMoveMeeting?.duration"></span> · <span x-text="activeMoveMeeting?.faculty"></span> · <span x-text="activeMoveMeeting?.room"></span>)</span>
                                        · Drop on a green slot
                                    </span>
                                </template>
                            </span>
                            <button type="button" class="tala-move-slot-banner__cancel" x-on:click="cancelMoveMode()">
                                Cancel (Esc)
                            </button>
                        </div>
                        <div class="tala-studio-draft-dock__move is-saving" x-cloak x-show="activeMoveMeeting === null && isMovingSlot" role="status">
                            <x-filament::loading-indicator class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span class="tala-studio-draft-dock__move-text">Saving moved slot…</span>
                        </div>
                        <div class="tala-studio-draft-dock__move is-feedback" x-cloak x-show="activeMoveMeeting === null && !isMovingSlot && moveFeedbackMessage !== ''" role="alert">
                            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span class="tala-studio-draft-dock__move-text" x-text="moveFeedbackMessage"></span>
                            <button type="button" class="tala-move-slot-banner__cancel" x-on:click="moveFeedbackMessage = ''">Dismiss</button>
                        </div>
                    @endif
                    @if ($hasDockSlot)
                        <div class="tala-studio-draft-dock__actions" x-show="activeMoveMeeting === null && !isMovingSlot && moveFeedbackMessage === ''">
                            {{ $draftDock }}
                        </div>
                    @endif
                </div>
            @endif
        </div>
        @endif
        @if (! $nativeDetails)
            <x-tala-meeting-inspector
                :inspector-id="$inspectorId"
                :overview-id="$overviewId"
                :editable="$editable"
                :is-official="$isOfficial"
                :is-term-closed="(bool) ($scheduleContext['isTermClosed'] ?? false)"
                :is-superseded="(bool) ($scheduleContext['isSupersededVersion'] ?? false)"
                :has-availability-data="! empty($scheduleContext['teacherAvailability'])"
                :schedule-context="$scheduleContext"
            />
        @endif
        @if ($editable)
            <template x-teleport="body">
                <div
                    class="tala-timetable-drag-ghost"
                    x-cloak
                    x-show="dragGhost !== null"
                    :class="{
                        'is-lec': dragGhost && !dragGhost.isLab,
                        'is-lab': dragGhost && dragGhost.isLab,
                        'is-valid': dragPreview && dragPreview.valid && !dragPreview.isCurrent,
                        'is-blocked': dragPreview && !dragPreview.valid,
                        'is-current': dragPreview && dragPreview.isCurrent,
                    }"
                    :style="dragGhost ? { left: dragGhost.x + 'px', top: dragGhost.y + 'px', width: dragGhost.width + 'px', minHeight: dragGhost.height + 'px' } : {}"
                    aria-hidden="true"
                >
                    <span class="tala-timetable-drag-ghost__header">
                        <span class="tala-timetable-drag-ghost__identity">
                            <span class="tala-timetable-drag-grip is-active" aria-hidden="true">
                                <svg viewBox="0 0 12 12" width="12" height="12" fill="currentColor" focusable="false">
                                    <circle cx="3.5" cy="2.5" r="1.1"/><circle cx="8.5" cy="2.5" r="1.1"/>
                                    <circle cx="3.5" cy="6" r="1.1"/><circle cx="8.5" cy="6" r="1.1"/>
                                    <circle cx="3.5" cy="9.5" r="1.1"/><circle cx="8.5" cy="9.5" r="1.1"/>
                                </svg>
                            </span>
                            <strong class="tala-timetable-drag-ghost__code" x-text="dragGhost ? dragGhost.courseCode : ''"></strong>
                        </span>
                        <span
                            class="tala-timetable-drag-ghost__status"
                            x-show="dragPreview !== null"
                            x-text="dragPreview ? (dragPreview.isCurrent ? 'Current' : (dragPreview.valid ? (dragPreview.dayLabel ? dragPreview.dayLabel.slice(0, 3) : 'Open') : 'Blocked')) : ''"
                        ></span>
                    </span>
                    <span class="tala-timetable-drag-ghost__body">
                        <span class="tala-timetable-drag-ghost__title" x-text="dragGhost ? dragGhost.courseTitle : ''"></span>
                        <span class="tala-timetable-drag-ghost__subline">
                            <span class="tala-timetable-drag-ghost__time" x-text="dragPreview ? dragPreview.compactTimeRange : (dragGhost ? dragGhost.time : '')"></span>
                            <template x-if="dragGhost && dragGhost.room">
                                <span x-text="' · ' + dragGhost.room"></span>
                            </template>
                            <template x-if="dragGhost && dragGhost.faculty">
                                <span x-text="' · ' + dragGhost.faculty"></span>
                            </template>
                        </span>
                        <span
                            class="tala-timetable-drag-ghost__reason"
                            x-show="dragPreview !== null && !dragPreview.valid && dragPreview.reason"
                            x-text="dragPreview && !dragPreview.valid ? dragPreview.reason : ''"
                        ></span>
                    </span>
                </div>
            </template>
        @endif
    @endif
</section>

@if (! $focused)
    <x-filament::modal footer-actions-alignment="end" :id="$overviewId" width="screen" sticky-header heading="Whole timetable">
        <x-tala-timetable :presentation="$presentation" :focused="true" />
    </x-filament::modal>
@endif
