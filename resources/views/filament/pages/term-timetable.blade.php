<x-filament-panels::page class="tala-term-workspace tala-timetable-workspace">
    @include('filament.pages.partials.term-workspace-header')
    @if ($term)
        @php
            $resolvedStepState = (isset($stepState) && is_array($stepState))
                ? $stepState
                : \App\Support\TermPlanningStepState::evaluate($term, (bool) ($readOnly ?? false));
            $timetableStep = $resolvedStepState['steps']['timetable'] ?? null;
            $isTimetableLocked = is_array($timetableStep) && (bool) ($timetableStep['locked'] ?? false);
        @endphp
        @if ($isTimetableLocked)
            @include('filament.pages.partials.term-step-locked', ['step' => $timetableStep, 'term' => $term])
        @else
        @php
            $isTermClosed = $this->isTermClosed();
            $workingRun = $allRuns->first(fn ($run) => in_array($run->status, [
                \App\Models\ScheduleGenerationRun::StatusUnderReview,
                \App\Models\ScheduleGenerationRun::StatusQueued,
                \App\Models\ScheduleGenerationRun::StatusDispatching,
            ], true) && ! in_array($run->candidate_state, ['Rejected', 'Stale', 'Superseded'], true));
            $reviewEvidence = $activeRun?->reviewEvidence();
            $hasTimetableRecord = $activeRun || ($showOfficial && $selectedVersion);
            $pendingGeneration = ! $showOfficial && $activeRun && in_array($activeRun->status, [\App\Models\ScheduleGenerationRun::StatusQueued, \App\Models\ScheduleGenerationRun::StatusDispatching], true);
            $isOfficialPublished = $showOfficial && $selectedVersion && $selectedVersion->state === \App\Models\PublishedTimetableVersion::StatePublished;
            $isOfficialSuperseded = $showOfficial && $selectedVersion && $selectedVersion->state !== \App\Models\PublishedTimetableVersion::StatePublished;
            $isEditableDraft = (bool) ($interactiveContext['editable'] ?? false);
            $isStaleLatestDraft = ! $showOfficial && ! $pendingGeneration && (bool) ($isLatestStaleDraft ?? ($interactiveContext['isStaleDraft'] ?? false));
            $isPastAttempt = ! $showOfficial && $activeRun && ! $pendingGeneration && ! $isEditableDraft && ! $isStaleLatestDraft;
            $publishedVersionNumber = $selectedVersion?->version ?: ($activeRun?->publication_version ?: 1);
            $isExternallyArrangedVersion = $showOfficial
                && $selectedVersion instanceof \App\Models\PublishedTimetableVersion
                && $selectedVersion->schedule_run_id === null
                && (($selectedVersion->source_versions['mode'] ?? null) === \App\Actions\Scheduling\OpenExternallyArrangedClasses::SourceModeExternallyArrangedOnly
                    || ($scopeMeetingCount === 0 && ! empty($allExternallyArranged)));
            $workspaceStatusLabel = $showOfficial && $selectedVersion
                ? ($isExternallyArrangedVersion
                    ? ($isOfficialPublished
                        ? ($isTermClosed
                            ? "Official Rev {$publishedVersionNumber} · Archived · Externally arranged"
                            : "Official Rev {$publishedVersionNumber} · Open for enrollment · Externally arranged")
                        : "Official Rev {$publishedVersionNumber} · Historical · Externally arranged")
                    : ($isOfficialPublished
                        ? ($isTermClosed
                            ? "Official Rev {$publishedVersionNumber} · Archived · {$scopeMeetingCount} ".\Illuminate\Support\Str::plural('meeting', $scopeMeetingCount)
                            : "Official Rev {$publishedVersionNumber} · Active · {$scopeMeetingCount} ".\Illuminate\Support\Str::plural('meeting', $scopeMeetingCount))
                        : "Official Rev {$publishedVersionNumber} · Historical · {$scopeMeetingCount} ".\Illuminate\Support\Str::plural('meeting', $scopeMeetingCount)))
                : ($pendingGeneration
                    ? 'Generating · Attempt #'.$activeRun->id
                    : (! $showOfficial && $activeRun && $isEditableDraft
                        ? 'Draft #'.$activeRun->id.' · Ready to publish'
                        : ($isStaleLatestDraft
                            ? 'Sources changed · Regeneration needed'
                            : ($isPastAttempt ? 'Past attempt · Read-only' : null))));
            $timetableStateLabel = $workspaceStatusLabel ?? ($showOfficial ? 'Official timetable' : 'Draft timetable');
            $isPostEnrollmentLocked = (bool) ($hasOfficialEnrollmentsBlockingRegen ?? false);
            $hasActiveDraft = ! empty($activeDraftOptions);
            $activeDraftOption = $hasActiveDraft ? $activeDraftOptions[0] : null;
            $stableOverviewId = 'timetable-overview-'.($showOfficial ? 'official-'.$selectedVersion?->id : 'draft-'.$term->id);
            $canReviseOfficial = $showOfficial && $selectedVersion && $this->canReviseOfficialSchedule();
            $hasSolverIssue = ! $showOfficial && ($solverFailure || ! empty($solverOutcome['message']) || in_array($reviewEvidence['outcome'] ?? '', ['Infeasible', 'Unknown', 'ModelInvalid', 'TechnicalFailure'], true));
            $plainFailure = $hasSolverIssue ? $this->plainSolverFailureSummary($solverFailure ?? [], $solverOutcome ?? [], $reviewEvidence) : null;
            $canPublishDraft = ! $readOnly && ! $isTermClosed && ! $isPostEnrollmentLocked && $activeRun && ! $showOfficial && $this->canPublishActiveRun();
            $canRegenerateStaleDraft = $isStaleLatestDraft && ! $readOnly && ! $isTermClosed && ! $isPostEnrollmentLocked && $this->regenerateTimetableAction->isVisible();
            $showToolbarNewDraft = ! $readOnly && ! $isTermClosed && ($canStartNewDraftAttempt ?? false)
                && $isPastAttempt && $scopeMeetingCount > 0;
        @endphp
        @php
            $activeSubstitutionsList = $activeSubstitutions ?? collect();
            $activeSubstitutionsCount = $activeSubstitutionsList->count();
        @endphp
        <div
            class="tala-timetable-studio"
            x-data="{
                isFullscreen: false,
                setFullscreen(val) {
                    this.isFullscreen = val;
                    document.documentElement.classList.toggle('overflow-hidden', val);
                },
                toggleFullscreen() {
                    this.setFullscreen(!this.isFullscreen);
                },
            }"
            x-on:keydown.escape.window="if (isFullscreen) setFullscreen(false)"
            x-bind:class="{ 'is-fullscreen': isFullscreen }"
        >
            <div @class(['tala-timetable-toolbar flex items-center justify-between gap-3', 'is-quiet' => $pendingGeneration || ! $hasTimetableRecord]) aria-label="Timetable workspace controls">
                <div class="tala-timetable-toolbar__status flex items-center gap-2">
                    @if ($hasTimetableRecord)
                        <div class="tala-guide-filter tala-studio-source">
                            <label for="timetable-source" class="tala-studio-source__label">Record:</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="timetable-source" wire:change="chooseTimetable($event.target.value)" :disabled="$pendingGeneration">
                                    @if ($versions->isNotEmpty())
                                        <optgroup label="Official schedule">
                                            @foreach ($versions as $version)
                                                <option value="official:{{ $version->id }}" @selected($showOfficial && $selectedVersion?->id === $version->id)>{{ $version->state === 'Published' ? ($isTermClosed ? 'Official timetable (Archived · Rev '.$version->version.')' : ($versions->count() > 1 ? 'Official timetable (Live · Rev '.$version->version.')' : 'Official timetable (Live)')) : 'Historical official · Rev '.$version->version }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                    @if (! empty($activeDraftOptions))
                                        <optgroup label="Active draft">
                                            @foreach ($activeDraftOptions as $option)
                                                <option value="draft:{{ $option['id'] }}" @selected(! $showOfficial && $activeRun?->id === $option['id'])>{{ $option['label'] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                    @if (! empty($pastAttemptOptions))
                                        <optgroup label="Recent past attempts">
                                            @foreach ($pastAttemptOptions as $option)
                                                <option value="draft:{{ $option['id'] }}" @selected(! $showOfficial && $activeRun?->id === $option['id'])>{{ $option['label'] }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endif
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        @if ($workspaceStatusLabel)
                            <span
                                @class([
                                    'tala-timetable-status-pill',
                                    'is-official' => $isOfficialPublished && ! $isTermClosed,
                                    'is-archived' => ($isOfficialPublished && $isTermClosed) || $isOfficialSuperseded || $isPastAttempt,
                                    'is-draft' => $pendingGeneration || (! $showOfficial && $activeRun && $isEditableDraft),
                                    'is-check is-warn' => $isStaleLatestDraft,
                                ])
                            >
                                @if ($isOfficialPublished && ! $isTermClosed)
                                    <x-filament::icon icon="heroicon-m-lock-closed" aria-hidden="true" />
                                @elseif (($isOfficialPublished && $isTermClosed) || $isOfficialSuperseded)
                                    <x-filament::icon icon="heroicon-m-archive-box" aria-hidden="true" />
                                @elseif ($isStaleLatestDraft)
                                    <x-filament::icon icon="heroicon-m-exclamation-triangle" aria-hidden="true" />
                                @elseif (! $showOfficial && $activeRun && $isEditableDraft)
                                    <x-filament::icon icon="heroicon-m-pencil-square" aria-hidden="true" />
                                @else
                                    <x-filament::icon icon="heroicon-m-clock" aria-hidden="true" />
                                @endif
                                <span>{{ $workspaceStatusLabel }}</span>
                            </span>
                        @endif

                        @if (! $showOfficial && $activeRun && $isEditableDraft && ! $pendingGeneration)
                            @php
                                $draftValidated = ($reviewEvidence['validated'] ?? false) === true;
                                $draftConflictCount = (int) ($activeRun->publicationSummary()['conflicts'] ?? 0);
                            @endphp
                            <button
                                type="button"
                                class="tala-timetable-status-pill is-check is-interactive {{ $draftValidated ? 'is-pass' : 'is-warn' }}"
                                title="Click to inspect verification checks"
                                x-on:click="$dispatch('open-modal', { id: 'timetable-review-details' })"
                            >
                                <x-filament::icon :icon="$draftValidated ? 'heroicon-m-check-circle' : 'heroicon-m-exclamation-triangle'" aria-hidden="true" />
                                <span>{{ $draftValidated ? 'Verified · 0 conflicts' : ($draftConflictCount > 0 ? $draftConflictCount.' '.\Illuminate\Support\Str::plural('conflict', $draftConflictCount) : 'Needs check') }}</span>
                            </button>
                        @endif
                    @elseif (! empty($allExternallyArranged))
                        <span @class([
                            'tala-timetable-status-pill',
                            'is-official' => ! empty($allExternallyArrangedOpened),
                            'is-archived' => empty($allExternallyArrangedOpened),
                        ])>
                            <x-filament::icon :icon="! empty($allExternallyArrangedOpened) ? 'heroicon-m-check-circle' : 'heroicon-o-academic-cap'" aria-hidden="true" />
                            <span>{{ ! empty($allExternallyArrangedOpened) ? 'Open for enrollment' : 'No weekly timetable needed' }}</span>
                        </span>
                    @else
                        <span class="tala-timetable-status-pill is-archived">
                            <x-filament::icon icon="heroicon-o-table-cells" aria-hidden="true" />
                            <span>No timetable yet</span>
                        </span>
                    @endif
                </div>

                @if ($hasTimetableRecord)
                    <div class="tala-studio-viewing">
                        @if ($canPublishDraft)
                            {{ $this->publishOfficialTimetableAction->size('sm') }}
                        @elseif ($canRegenerateStaleDraft)
                            {{ $this->regenerateTimetableAction->color('primary')->size('sm') }}
                        @elseif (! $readOnly && ! $isTermClosed && $activeRun && ! $showOfficial && $this->canRetryActiveRun() && $scopeMeetingCount > 0)
                            {{ $this->retrySolverRunAction->size('sm') }}
                        @elseif ($canReviseOfficial)
                            {{ $this->revisePublishedScheduleAction->size('sm') }}
                        @endif

                        @if ($showToolbarNewDraft)
                            <x-filament::button
                                type="button"
                                color="primary"
                                size="sm"
                                icon="heroicon-o-sparkles"
                                wire:click="openGenerateFromDetails"
                            >
                                New draft
                            </x-filament::button>
                        @endif

                        @if ($showOfficial && $selectedVersion && $scopeMeetingCount > 0 && $activeSubstitutionsCount > 0)
                            <x-filament::button
                                type="button"
                                color="warning"
                                size="sm"
                                icon="heroicon-o-user-group"
                                x-on:click="$dispatch('open-modal', { id: 'timetable-substitutions' })"
                                title="View active temporary teacher substitutions"
                            >
                                Substitutions ({{ $activeSubstitutionsCount }})
                            </x-filament::button>
                        @endif

                        @if (($showOfficial && $selectedVersion && $scopeMeetingCount > 0) || (! $showOfficial && $activeRun && ! $pendingGeneration && $scopeMeetingCount > 0))
                            <x-filament::button
                                type="button"
                                color="gray"
                                size="sm"
                                icon="heroicon-o-printer"
                                x-on:click="$dispatch('tala-open-print-options'); $dispatch('open-modal', { id: 'timetable-print-options' })"
                                :title="$showOfficial ? 'Choose print scope and filters' : 'Print draft copy for internal review'"
                            >
                                {{ $showOfficial ? 'Print' : 'Print draft' }}<span class="sr-only"> timetable options</span>
                            </x-filament::button>
                            <x-filament::button
                                type="button"
                                color="gray"
                                size="sm"
                                icon="heroicon-o-arrows-pointing-out"
                                x-show="!isFullscreen"
                                x-on:click="toggleFullscreen()"
                                aria-label="Enter full screen"
                                title="Full screen"
                            />
                            <x-filament::button
                                type="button"
                                color="gray"
                                size="sm"
                                icon="heroicon-o-arrows-pointing-in"
                                x-cloak
                                x-show="isFullscreen"
                                x-on:click="toggleFullscreen()"
                                title="Exit full screen (Esc)"
                            >
                                Exit full screen
                            </x-filament::button>
                        @endif

                        <x-filament::dropdown placement="bottom-end" width="xs" teleport>
                            <x-slot name="trigger">
                                <x-filament::button color="gray" size="sm" icon="heroicon-o-ellipsis-vertical" aria-label="More timetable actions" title="More timetable actions" />
                            </x-slot>
                            <x-filament::dropdown.list>
                                @if ($showOfficial && $selectedVersion && $scopeMeetingCount > 0 && ($activeSubstitutionsCount > 0 || $canReviseOfficial))
                                    @if ($activeSubstitutionsCount > 0)
                                        <x-filament::dropdown.list.item
                                            icon="heroicon-o-user-group"
                                            color="warning"
                                            x-on:click="close(); $dispatch('open-modal', { id: 'timetable-substitutions' })"
                                        >
                                            Temporary substitutions ({{ $activeSubstitutionsCount }})
                                        </x-filament::dropdown.list.item>
                                    @else
                                        <x-filament::dropdown.list.item
                                            icon="heroicon-o-user-group"
                                            wire:click="mountAction('recordFacultySubstitution')"
                                            x-on:click="close()"
                                        >
                                            Temporary substitutions
                                        </x-filament::dropdown.list.item>
                                    @endif
                                @endif
                                @if ($showOfficial && $selectedVersion && $selectedVersion->schedule_run_id !== null)
                                    <x-filament::dropdown.list.item
                                        tag="a"
                                        icon="heroicon-o-document-text"
                                        :href="$this->timetableReviewUrl($selectedVersion->schedule_run_id)"
                                    >
                                        Solver report
                                    </x-filament::dropdown.list.item>
                                @elseif ($activeRun)
                                    <x-filament::dropdown.list.item
                                        tag="a"
                                        icon="heroicon-o-document-text"
                                        :href="$this->timetableReviewUrl($activeRun->id)"
                                    >
                                        Solver report
                                    </x-filament::dropdown.list.item>
                                @endif
                                @if (! $pendingGeneration)
                                    <x-filament::dropdown.list.item
                                        icon="heroicon-o-clipboard-document-check"
                                        x-on:click="close(); $dispatch('open-modal', { id: 'timetable-review-details' })"
                                    >
                                        Verification &amp; history
                                    </x-filament::dropdown.list.item>
                                @endif
                                @if ($canReviseOfficial)
                                    <x-filament::dropdown.list.item
                                        icon="heroicon-o-x-circle"
                                        color="danger"
                                        wire:click="mountAction('cancelPublishedClass')"
                                        x-on:click="close()"
                                    >
                                        Cancel class
                                    </x-filament::dropdown.list.item>
                                @endif
                                @if (! $readOnly && ! $isTermClosed && $activeRun && ! $showOfficial && $this->canReviewActiveRun())
                                    <x-filament::dropdown.list.item
                                        icon="heroicon-o-x-circle"
                                        color="danger"
                                        wire:click="mountAction('rejectCandidate')"
                                        x-on:click="close()"
                                    >
                                        Discard draft
                                    </x-filament::dropdown.list.item>
                                @endif
                                @if (! $readOnly && ! $isTermClosed && $activeRun && ! $showOfficial && $this->canRetryActiveRun() && $canPublishDraft)
                                    <x-filament::dropdown.list.item
                                        icon="heroicon-o-arrow-path"
                                        wire:click="mountAction('retrySolverRun')"
                                        x-on:click="close()"
                                    >
                                        Retry generation
                                    </x-filament::dropdown.list.item>
                                @endif
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    </div>
                @endif
            </div>

            @if ($hasTimetableRecord && ! $pendingGeneration)

                @if ($isEditableDraft && $isPostEnrollmentLocked)
                    <section class="tala-studio-context-strip is-warning" aria-label="Whole-term publication locked">
                        <div class="tala-studio-context-strip__body">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" />
                            <span>Whole-term publishing and regeneration are locked because students are officially enrolled. Use <strong>Revise official schedule</strong> on the official timetable for approved changes.</span>
                        </div>
                        @if ($currentVersion)
                            <x-filament::button color="gray" size="sm" wire:click="chooseTimetable('official:{{ $currentVersion->id }}')">View official</x-filament::button>
                        @endif
                    </section>
                @elseif ($isEditableDraft && $currentVersion)
                    <section class="tala-studio-context-strip is-neutral" aria-label="Draft editing notice">
                        <div class="tala-studio-context-strip__body">
                            <x-filament::icon icon="heroicon-o-information-circle" aria-hidden="true" />
                            <span>Editing unpublished draft: <strong>Official Rev {{ $currentVersion->version }}</strong> stays live until you publish.</span>
                        </div>
                        <x-filament::button color="gray" size="sm" wire:click="chooseTimetable('official:{{ $currentVersion->id }}')">View official</x-filament::button>
                    </section>
                @elseif ($isOfficialPublished && ! $isTermClosed && $isPostEnrollmentLocked && ! $isExternallyArrangedVersion)
                    <section class="tala-studio-context-strip is-neutral" aria-label="Whole-term draft generation locked">
                        <div class="tala-studio-context-strip__body">
                            <x-filament::icon icon="heroicon-o-lock-closed" aria-hidden="true" />
                            <span>Whole-term draft generation is locked because active student enrollments exist for this term. Use <strong>Revise official schedule</strong> for approved changes.</span>
                        </div>
                    </section>
                @elseif ($isOfficialPublished && ! $isTermClosed && ! $isPostEnrollmentLocked && $activeDraftOption !== null)
                    <section class="tala-studio-context-strip is-warning" aria-label="Unpublished draft in progress">
                        <div class="tala-studio-context-strip__body">
                            <x-filament::icon icon="heroicon-o-pencil-square" aria-hidden="true" />
                            <span>Unpublished draft (<strong>Attempt #{{ $activeDraftOption['id'] }}</strong>) is in progress. Official stays live until published.</span>
                        </div>
                        <x-filament::button color="gray" size="sm" wire:click="chooseTimetable('draft:{{ $activeDraftOption['id'] }}')">Open draft</x-filament::button>
                    </section>
                @elseif ($isOfficialPublished && ! $isTermClosed && ! $isPostEnrollmentLocked && ! $hasActiveDraft && ($canStartNewDraftAttempt ?? false) && ! $isExternallyArrangedVersion && empty($allExternallyArranged))
                    <section class="tala-studio-context-strip is-neutral" aria-label="Pre-enrollment draft option">
                        <div class="tala-studio-context-strip__body">
                            <x-filament::icon icon="heroicon-o-sparkles" aria-hidden="true" />
                            <span>No active student enrollments yet. Start a new whole-term draft anytime without affecting the live schedule until you publish.</span>
                        </div>
                        <x-filament::button
                            type="button"
                            color="gray"
                            size="sm"
                            icon="heroicon-o-sparkles"
                            wire:click="openGenerateFromDetails"
                        >
                            New draft
                        </x-filament::button>
                    </section>
                @elseif ($isStaleLatestDraft && $scopeMeetingCount > 0)
                    <section class="tala-studio-context-strip is-warning" aria-label="Stale draft notice">
                        <div class="tala-studio-context-strip__body">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" />
                            <span>Term inputs changed after <strong>Attempt #{{ $activeRun->id }}</strong> was generated. Regenerate draft to apply the latest classes, rooms, calendar, and faculty availability.</span>
                        </div>
                        @if ($currentVersion)
                            <x-filament::button color="gray" size="sm" wire:click="chooseTimetable('official:{{ $currentVersion->id }}')">View official</x-filament::button>
                        @endif
                    </section>
                @elseif ($isPastAttempt && $scopeMeetingCount > 0)
                    <section class="tala-studio-context-strip is-neutral" aria-label="Past attempt notice">
                        <div class="tala-studio-context-strip__body">
                            <x-filament::icon icon="heroicon-o-clock" aria-hidden="true" />
                            <span>Viewing a past attempt (<strong>Attempt #{{ $activeRun->id }}</strong> · {{ $this->plainAttemptStatusLabel($activeRun) }}). Past attempts are read-only and cannot be published.</span>
                        </div>
                        @if ($activeDraftOption !== null)
                            <x-filament::button color="gray" size="sm" wire:click="chooseTimetable('draft:{{ $activeDraftOption['id'] }}')">Open draft</x-filament::button>
                        @elseif ($currentVersion)
                            <x-filament::button color="gray" size="sm" wire:click="chooseTimetable('official:{{ $currentVersion->id }}')">View official</x-filament::button>
                        @endif
                    </section>
                @endif
            @endif

            @if ($showOfficial && $selectedVersion && ($pendingDraftRevision ?? null))
                <section class="tala-studio-pending-revision" aria-label="Pending schedule revision">
                    <div class="tala-studio-pending-revision__body">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" />
                        <div>
                            <strong>Pending schedule revision #{{ $pendingDraftRevision->id }} awaiting publication</strong>
                            <p>The current official timetable remains active until affected student enrollment reviews are resolved and this revision is published.</p>
                        </div>
                    </div>
                    @if ($canReviseOfficial)
                        {{ $this->publishPendingRevisionAction->size('sm') }}
                    @elseif ($selectedVersion->schedule_run_id !== null)
                        <x-filament::button
                            tag="a"
                            size="sm"
                            color="gray"
                            icon="heroicon-o-document-text"
                            :href="$this->timetableReviewUrl($selectedVersion->schedule_run_id)"
                        >
                            View audit record
                        </x-filament::button>
                    @endif
                </section>
            @endif

            @php
                $unresolvedLateImpacts = is_array($availabilityProjection['unresolved_late_impacts'] ?? null)
                    ? $availabilityProjection['unresolved_late_impacts']
                    : [];
                $lateImpactCount = (int) ($availabilityProjection['late_impact_count'] ?? count($unresolvedLateImpacts));
            @endphp
            @if ($isOfficialPublished && ! $isTermClosed && $lateImpactCount > 0 && ! empty($unresolvedLateImpacts))
                <section class="tala-late-impact-banner" role="region" aria-label="Late faculty availability changes affecting the official timetable">
                    <div class="tala-late-impact-banner__head">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" />
                        <div>
                            <strong>{{ $lateImpactCount }} late availability {{ \Illuminate\Support\Str::plural('change', $lateImpactCount) }} {{ $lateImpactCount === 1 ? 'affects' : 'affect' }} the official timetable</strong>
                            <p class="tala-late-impact-banner__meta">Affected classes are highlighted on the timetable below. Revise each teacher's impacted classes without regenerating the whole term.</p>
                        </div>
                    </div>
                    <div class="tala-late-impact-list">
                        @foreach ($unresolvedLateImpacts as $impact)
                            @php
                                $impactModeLabel = match ((string) ($impact['mode_label'] ?? '')) {
                                    'Choose teaching times' => \App\Models\FacultyAvailabilityDeclaration::canonicalModeLabel(\App\Models\FacultyAvailabilityDeclaration::ModeWindows),
                                    'Cannot teach this Term', 'Cannot teach this term' => \App\Models\FacultyAvailabilityDeclaration::canonicalModeLabel(\App\Models\FacultyAvailabilityDeclaration::ModeCannotTeach),
                                    'Available any approved school hours' => \App\Models\FacultyAvailabilityDeclaration::canonicalModeLabel(\App\Models\FacultyAvailabilityDeclaration::ModeAnyApproved),
                                    default => (string) ($impact['mode_label'] ?? ''),
                                };
                                $impactMeetingIds = array_values(array_map('intval', $impact['affected_meeting_ids'] ?? []));
                            @endphp
                            <div class="tala-late-impact-item">
                                <p>
                                    <strong>{{ $impact['faculty_name'] }}</strong> ({{ $impactModeLabel }})
                                    @if (! empty($impact['reason'])) · Reason: “{{ $impact['reason'] }}” @endif
                                    @if (! empty($impact['affected_meetings']))
                                        : {{ collect($impact['affected_meetings'])->map(fn (array $m): string => trim(($m['course_code'] ?? '').' '.($m['section_code'] ?? '').' ('.($m['day_label'] ?? '').' '.($m['time_label'] ?? '').')'))->implode('; ') }}
                                    @endif
                                </p>
                                @if ($canReviseOfficial && $impactMeetingIds !== [])
                                    <x-filament::button
                                        type="button"
                                        size="sm"
                                        color="primary"
                                        icon="heroicon-o-pencil-square"
                                        wire:click="mountAction('revisePublishedSchedule', { section_meeting_ids: {{ \Illuminate\Support\Js::from($impactMeetingIds) }} })"
                                    >
                                        Revise affected classes
                                    </x-filament::button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            @php
                $isEmptyFailedDraft = ! $showOfficial && $activeRun && ! $pendingGeneration && ! ($timetablePresentation && $scopeMeetingCount);
                $isCancelledRun = ! $showOfficial && $activeRun && (
                    strtoupper((string) ($solverFailure['code'] ?? '')) === 'CANCELLED_BY_REGISTRAR'
                    || strtolower((string) data_get($activeRun->diagnostics, 'solver_dispatch.status', '')) === 'cancelled'
                );
                $failureOutcome = (string) ($reviewEvidence['outcome'] ?? '');
                $failureTechnical = (string) ($plainFailure['technical'] ?? '');
                $failureRawLower = strtolower($failureTechnical.' '.($solverFailure['code'] ?? '').' '.($solverOutcome['solver_status'] ?? ''));
                $isConnectionFailure = ! $isCancelledRun && (str_contains($failureRawLower, 'request failed')
                    || str_contains($failureRawLower, 'authentication failed')
                    || str_contains($failureRawLower, 'not configured')
                    || str_contains($failureRawLower, 'probe failed')
                    || str_contains($failureRawLower, 'timed out')
                    || str_contains($failureRawLower, 'timeout')
                    || str_contains($failureRawLower, '503')
                    || str_contains($failureRawLower, 'unavailable')
                    || str_contains($failureRawLower, 'transport')
                    || str_contains($failureRawLower, 'connection'));
                $isErrorSeverity = ! $isCancelledRun && ($isConnectionFailure
                    || ($activeRun?->status === \App\Models\ScheduleGenerationRun::StatusFailed)
                    || in_array($failureOutcome, ['TechnicalFailure', 'ModelInvalid'], true));
                $failureAlertTitle = match (true) {
                    $isCancelledRun => 'Generation cancelled',
                    $isConnectionFailure => 'Scheduling service unavailable',
                    $failureOutcome === 'Infeasible' => 'No valid timetable found',
                    $failureOutcome === 'ModelInvalid' => 'Schedule data could not be processed',
                    $failureOutcome === 'Unknown' => 'Timetable search did not finish',
                    default => 'Timetable could not be generated',
                };
            @endphp

            @if ($hasTimetableRecord)
                @php
                    $resolvedConflictDiagnosis = is_array($conflictDiagnosis ?? null)
                        ? $conflictDiagnosis
                        : ['has_conflicts' => false, 'summary' => '', 'items' => []];
                    $hasConflictGuideItems = ! $showOfficial && ! $pendingGeneration && (bool) ($resolvedConflictDiagnosis['has_conflicts'] ?? false) && ! empty($resolvedConflictDiagnosis['items']);
                    $hasDraftValidationWarning = $activeRun && ! $showOfficial && ! $pendingGeneration && ! $isEmptyFailedDraft && ! ($reviewEvidence['validated'] ?? false);
                    $showTopFailureCard = $plainFailure !== null && ! $pendingGeneration && ! $isEmptyFailedDraft;
                    $showTopConflictGuide = $hasConflictGuideItems && ! $isEmptyFailedDraft;
                    $hasVisibleStatusStrip = $hasDraftValidationWarning || $showTopFailureCard || $showTopConflictGuide;
                @endphp
                <div wire:loading.delay.long wire:target="chooseTimetable,showTimetableView,showTimetableFormat,viewFilter,programFilter,yearFilter,tableSearch,clearViewFilters,moveCandidateMeeting,togglePinMeeting,undoLastChangeFromNotification" class="tala-studio-status"><p class="tala-studio-message"><x-filament::loading-indicator aria-hidden="true" />Updating timetable…</p></div>
                @if ($hasVisibleStatusStrip)
                    <section class="tala-studio-status" aria-label="Timetable result">
                        @if ($showTopFailureCard)
                            <div @class(['tala-studio-alert-card', 'is-error' => $isErrorSeverity, 'is-warning' => ! $isErrorSeverity]) role="alert">
                                <div class="tala-studio-alert-card__body">
                                    <span class="tala-studio-alert-card__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                                    </span>
                                    <div class="tala-studio-alert-card__copy">
                                        <p class="tala-studio-alert-card__title">{{ $failureAlertTitle }}</p>
                                        <p class="tala-studio-alert-card__text">{{ $plainFailure['explanation'] }} {{ $plainFailure['nextStep'] }}</p>
                                    </div>
                                </div>
                                @if ($failureTechnical !== '')
                                    <div class="tala-studio-alert-card__footer">
                                        <span class="tala-studio-alert-card__ref-label">Error reference:</span>
                                        <code class="tala-studio-alert-card__ref">{{ $failureTechnical }}</code>
                                    </div>
                                @endif
                            </div>
                        @elseif ($hasDraftValidationWarning && ! $showTopConflictGuide)
                            <div class="tala-studio-alert-card is-warning">
                                <div class="tala-studio-alert-card__body">
                                    <span class="tala-studio-alert-card__icon" aria-hidden="true">
                                        <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                                    </span>
                                    <div class="tala-studio-alert-card__copy">
                                        <p class="tala-studio-alert-card__title">{{ \Illuminate\Support\Str::before($reviewEvidence['coverage'], ' independently validated at the recorded check') }} · {{ $reviewEvidence['conflicts'] }}.</p>
                                        <p class="tala-studio-alert-card__text">{{ $reviewEvidence['outcome'] }}. <button type="button" class="tala-studio-alert-card__link" x-on:click="$dispatch('open-modal', { id: 'timetable-review-details' })">View evidence</button></p>
                                    </div>
                                </div>
                            </div>
                        @endif

                        @if ($showTopConflictGuide)
                            <section class="tala-conflict-guide" aria-label="Conflict resolution guide">
                                <header class="tala-conflict-guide__head">
                                    <h2>{{ count($resolvedConflictDiagnosis['items']) === 1 ? 'How to resolve this scheduling issue' : 'How to resolve these scheduling issues' }}</h2>
                                    @if (($resolvedConflictDiagnosis['summary'] ?? '') !== '')
                                        <p class="tala-conflict-guide__summary">{{ $resolvedConflictDiagnosis['summary'] }}</p>
                                    @endif
                                </header>
                                @foreach ($resolvedConflictDiagnosis['items'] as $conflictItem)
                                    <article @class([
                                        'tala-conflict-card',
                                        'is-danger' => ($conflictItem['severity'] ?? 'danger') === 'danger',
                                        'is-warning' => ($conflictItem['severity'] ?? '') === 'warning',
                                    ])>
                                        <header class="tala-conflict-card__head">
                                            <h3>{{ $conflictItem['title'] }}</h3>
                                            <x-filament::badge :color="($conflictItem['severity'] ?? 'danger') === 'danger' ? 'danger' : 'warning'" size="sm">{{ $conflictItem['category'] }}</x-filament::badge>
                                        </header>
                                        @if (! empty($conflictItem['involved']))
                                            <ul class="tala-conflict-card__chips" aria-label="Involved people, classes, rooms, or times">
                                                @foreach ($conflictItem['involved'] as $entityChip)
                                                    <li class="tala-conflict-card__chip">{{ $entityChip }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        <p class="tala-conflict-card__why"><strong>Why:</strong> {{ $conflictItem['why'] }}</p>
                                        @if (! empty($conflictItem['how_to_fix']))
                                            <ul class="tala-conflict-card__fixes" aria-label="What you can do">
                                                @foreach ($conflictItem['how_to_fix'] as $fixStep)
                                                    <li>@if ($loop->first)<strong>What you can do:</strong> @endif{{ $fixStep }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        @if (! empty($conflictItem['action_url']) && ! empty($conflictItem['action_label']))
                                            <div class="tala-conflict-card__action">
                                                <x-filament::button
                                                    tag="a"
                                                    size="sm"
                                                    :color="($conflictItem['severity'] ?? 'danger') === 'danger' ? 'primary' : 'gray'"
                                                    icon="heroicon-m-arrow-right"
                                                    icon-position="after"
                                                    :href="$conflictItem['action_url']"
                                                >
                                                    {{ $conflictItem['action_label'] }}
                                                </x-filament::button>
                                            </div>
                                        @endif
                                    </article>
                                @endforeach
                            </section>
                        @endif
                    </section>
                @endif
            @endif

            @php
                $hasDraftConflictBanner = ($hasVisibleStatusStrip ?? false);
            @endphp
            <section class="tala-studio-board" aria-label="Scheduled meetings">
                <div class="tala-studio-stage">
                    @php
                        $readiness = $generationReadiness ?? $this->generationReadiness();
                        $readinessBlockers = $readiness['blockers'] ?? [];
                        $canStartFreshAttempt = ! $activeRun
                            || in_array($activeRun->status, [
                                \App\Models\ScheduleGenerationRun::StatusFailed,
                                \App\Models\ScheduleGenerationRun::StatusBlocked,
                                \App\Models\ScheduleGenerationRun::StatusSuperseded,
                            ], true)
                            || in_array($activeRun->candidate_state, ['Rejected', 'Stale', 'Superseded'], true);
                        $isRejectedFeasibleOutcome = $activeRun instanceof \App\Models\ScheduleGenerationRun
                            && $activeRun->candidate_state === 'Rejected'
                            && in_array($reviewEvidence['outcome'] ?? '', ['Optimal', 'Feasible', 'Local adjustment'], true);
                        $showGridLayer = ! $pendingGeneration && $timetablePresentation && $scopeMeetingCount > 0;
                        $isDraftEmptyHero = (bool) ($activeRun && ! $showOfficial && ! $showGridLayer);
                        $isInPlaceSolverError = ! $pendingGeneration && $isDraftEmptyHero && ! $isCancelledRun && (
                            $isErrorSeverity
                            || $hasSolverIssue
                            || $activeRun->status === \App\Models\ScheduleGenerationRun::StatusFailed
                            || ($activeRun->status === \App\Models\ScheduleGenerationRun::StatusBlocked && ! $isRejectedFeasibleOutcome)
                        );
                        $showSolverStatusLayer = $pendingGeneration
                            || (! empty($justCompletedSolverRun) && $showGridLayer && $activeRun)
                            || $isInPlaceSolverError;
                        $emptyDescription = $isDraftEmptyHero
                            ? ($plainFailure['explanation'] ?? $reviewEvidence['meaning'] ?? 'Inspect the recorded findings and adjust the inputs before trying again.')
                            : (! empty($allExternallyArranged)
                                ? (! empty($allExternallyArrangedOpened)
                                    ? 'All confirmed classes in this term are externally arranged (OJT / practicum) and are open for student enrollment without weekly classroom slots.'
                                    : 'All confirmed classes in this term are externally arranged (OJT / practicum) and do not require a weekly classroom timetable. Open these classes now so students and the Registrar can enroll.')
                                : ($readiness['ready']
                                    ? 'All term inputs are ready for timetable generation.'
                                    : (count($readinessBlockers) > 1
                                        ? 'Resolve '.count($readinessBlockers).' remaining prerequisites below before generating a whole-term timetable.'
                                        : ($readiness['reason'] ?? 'Complete the remaining prerequisite before generating a timetable.'))));
                        $stageFailureMessage = $isInPlaceSolverError
                            ? trim($emptyDescription.' '.(($plainFailure !== null && ($plainFailure['nextStep'] ?? '') !== '' && ! str_contains($emptyDescription, (string) $plainFailure['nextStep'])) ? $plainFailure['nextStep'] : ''))
                            : null;
                        $showDockRegenerate = ($isEditableDraft || $isStaleLatestDraft) && ! $readOnly && ! $isTermClosed && ! $isPostEnrollmentLocked
                            && $this->regenerateTimetableAction->isVisible();
                        $showDraftDockActions = ! $readOnly && ! $isTermClosed && $activeRun && ! $showOfficial
                            && ($this->canUndoLastChange() || $this->canResetToSolverDraft() || $showDockRegenerate);
                        $hasDraftDock = $showDraftDockActions;
                    @endphp

                    @if ($showGridLayer)
                        <div
                            @class(['tala-studio-stage__layer', 'is-grid', 'tala-studio-canvas', 'is-week' => $timetableFormat === 'week', 'has-draft-dock' => $hasDraftDock])
                            wire:key="timetable-board-grid-{{ $term?->id ?? '0' }}-{{ $showOfficial ? 'official-'.($selectedVersion?->id ?? '0') : 'draft-'.($isEditableDraft ? 'editable' : 'ro') }}"
                        >
                            <x-tala-timetable
                                :presentation="$timetablePresentation"
                                :interactive="true"
                                :editable="$isEditableDraft"
                                :is-official="$showOfficial"
                                :schedule-context="$interactiveContext ?? []"
                                :initial-view="$timetableView"
                                :initial-format="$timetableFormat"
                                :initial-entity="$viewFilter ?? ''"
                                :initial-program="$programFilter ?? ''"
                                :initial-year="$yearFilter ?? ''"
                                :initial-search="$tableSearch ?? ''"
                                :server-filter-sync-version="$serverFilterSyncVersion ?? 0"
                                :overview-id="$stableOverviewId"
                                focused
                                controlled
                                embedded
                                :show-window="false"
                                wire:key="guide-week-{{ $term?->id ?? '0' }}-{{ $showOfficial ? 'official-'.$selectedVersion?->id : 'draft-'.($isEditableDraft ? 'editable' : 'ro') }}"
                            >
                                @if ($showDraftDockActions)
                                    <x-slot name="draftDock">
                                        @if ($this->canUndoLastChange())
                                            {{ $this->undoLastChangeAction->size('sm')->extraAttributes(['class' => 'tala-dock-btn tala-dock-btn--neutral']) }}
                                        @endif
                                        @if ($this->canResetToSolverDraft())
                                            {{ $this->resetToSolverDraftAction->size('sm')->extraAttributes(['class' => 'tala-dock-btn tala-dock-btn--warning']) }}
                                        @endif
                                        @if ($showDockRegenerate)
                                            {{ $this->regenerateTimetableAction->size('sm')->extraAttributes(['class' => 'tala-dock-btn tala-dock-btn--neutral']) }}
                                        @endif
                                    </x-slot>
                                @endif
                            </x-tala-timetable>
                        </div>
                    @endif

                    @if ($showSolverStatusLayer)
                        @php
                            $canRetryHero = ! $readOnly && ! $isTermClosed && $this->canRetryActiveRun();
                            $solverErrorHeadline = $isErrorSeverity ? ($failureAlertTitle ?? 'Generation failed') : 'Needs review';
                        @endphp
                        <div
                            @class([
                                'tala-studio-stage__layer',
                                'is-status',
                                'tala-studio-canvas',
                                'is-generating',
                                'is-settling' => ! empty($justCompletedSolverRun) && ! $pendingGeneration && ! $isInPlaceSolverError,
                                'is-error-stage' => $isInPlaceSolverError,
                            ])
                            wire:key="timetable-solver-stage-{{ $activeRun->id }}"
                            x-data="{}"
                            x-on:tala:solver-settled="
                                $el.classList.add('is-settled');
                                $el.setAttribute('hidden', 'hidden');
                                $el.setAttribute('aria-hidden', 'true');
                                if ($wire && typeof $wire.acknowledgeSolverSettled === 'function' && ! ($wire.mountedActions && $wire.mountedActions.length)) {
                                    $wire.acknowledgeSolverSettled({{ (int) $activeRun->id }});
                                }
                            "
                        >
                            <x-tala-operation-status
                                :run="$activeRun"
                                in-canvas
                                :poll="$pendingGeneration"
                                :just-completed="! empty($justCompletedSolverRun) && ! $pendingGeneration && ! $isInPlaceSolverError"
                                :meeting-count="$scopeMeetingCount"
                                :failure-title="$isInPlaceSolverError ? $solverErrorHeadline : null"
                                :failure-heading="$isInPlaceSolverError ? 'No timetable was created' : null"
                                :failure-message="$stageFailureMessage"
                                :error-ref="$isInPlaceSolverError && $failureTechnical !== '' ? $failureTechnical : null"
                            >
                                <x-slot name="actions">
                                    @if ($pendingGeneration)
                                        @if ($this->cancelActiveRunAction->isVisible())
                                            {{ $this->cancelActiveRunAction }}
                                        @endif
                                    @elseif ($isInPlaceSolverError)
                                        @if ($canRetryHero)
                                            {{ $this->retrySolverRunAction }}
                                        @elseif ($canStartFreshAttempt && ! $readOnly && ! $this->isTermClosed() && $readiness['ready'])
                                            {{ $this->generateTimetableAction }}
                                        @endif
                                        <x-filament::button tag="a" color="gray" icon="heroicon-o-document-text" :href="$this->timetableReviewUrl($activeRun->id)">Open solver report</x-filament::button>
                                    @endif
                                </x-slot>

                                @if ($isInPlaceSolverError && ($hasConflictGuideItems ?? false))
                                    <x-slot name="afterCard">
                                        <section class="tala-conflict-guide" aria-label="Conflict resolution guide">
                                            <header class="tala-conflict-guide__head">
                                                <h2>{{ count($resolvedConflictDiagnosis['items']) === 1 ? 'Conflict found and how to fix it' : 'Conflicts found and how to fix them' }}</h2>
                                                @if (($resolvedConflictDiagnosis['summary'] ?? '') !== '')
                                                    <p class="tala-conflict-guide__summary">{{ $resolvedConflictDiagnosis['summary'] }}</p>
                                                @endif
                                            </header>
                                            @foreach ($resolvedConflictDiagnosis['items'] as $conflictItem)
                                                <article @class([
                                                    'tala-conflict-card',
                                                    'is-danger' => ($conflictItem['severity'] ?? 'danger') === 'danger',
                                                    'is-warning' => ($conflictItem['severity'] ?? '') === 'warning',
                                                ])>
                                                    <header class="tala-conflict-card__head">
                                                        <h3>{{ $conflictItem['title'] }}</h3>
                                                        <x-filament::badge :color="($conflictItem['severity'] ?? 'danger') === 'danger' ? 'danger' : 'warning'" size="sm">{{ $conflictItem['category'] }}</x-filament::badge>
                                                    </header>
                                                    @if (! empty($conflictItem['involved']))
                                                        <ul class="tala-conflict-card__chips" aria-label="Involved people, classes, rooms, or times">
                                                            @foreach ($conflictItem['involved'] as $entityChip)
                                                                <li class="tala-conflict-card__chip">{{ $entityChip }}</li>
                                                            @endforeach
                                                        </ul>
                                                    @endif
                                                    <p class="tala-conflict-card__why"><strong>Why:</strong> {{ $conflictItem['why'] }}</p>
                                                    @if (! empty($conflictItem['how_to_fix']))
                                                        <ul class="tala-conflict-card__fixes" aria-label="What you can do">
                                                            @foreach ($conflictItem['how_to_fix'] as $fixStep)
                                                                <li>@if ($loop->first)<strong>What you can do:</strong> @endif{{ $fixStep }}</li>
                                                            @endforeach
                                                        </ul>
                                                    @endif
                                                    @if (! empty($conflictItem['action_url']) && ! empty($conflictItem['action_label']))
                                                        <div class="tala-conflict-card__action">
                                                            <x-filament::button
                                                                tag="a"
                                                                size="sm"
                                                                :color="($conflictItem['severity'] ?? 'danger') === 'danger' ? 'primary' : 'gray'"
                                                                icon="heroicon-m-arrow-right"
                                                                icon-position="after"
                                                                :href="$conflictItem['action_url']"
                                                            >
                                                                {{ $conflictItem['action_label'] }}
                                                            </x-filament::button>
                                                        </div>
                                                    @endif
                                                </article>
                                            @endforeach
                                        </section>
                                    </x-slot>
                                @endif
                            </x-tala-operation-status>
                        </div>
                    @endif

                    @if (! $showGridLayer && ! $showSolverStatusLayer)
                        @php
                            $emptyHeroTone = $isDraftEmptyHero ? 'neutral' : 'default';
                            $emptyStageMood = 'calm';
                            $solverJsPath = public_path('js/tala-solver-stage.js');
                            $solverJsUrl = asset('js/tala-solver-stage.js').'?v='.(is_file($solverJsPath) ? filemtime($solverJsPath) : '1');
                            $emptyHeroHeading = $isDraftEmptyHero
                                ? ($isCancelledRun ? 'Generation was cancelled' : 'No timetable was created')
                                : (! empty($allExternallyArranged)
                                    ? (! empty($allExternallyArrangedOpened) ? 'Classes are open for enrollment' : 'No weekly timetable needed')
                                    : 'No timetable yet');
                        @endphp
                        <div
                            class="tala-studio-stage__layer is-empty tala-guide-empty-work tala-timetable-empty-stage"
                            wire:key="timetable-board-empty-{{ $activeRun?->id ?? 'none' }}"
                            data-tala-ambient-stage
                            data-stage-mood="{{ $emptyStageMood }}"
                            data-script-url="{{ $solverJsUrl }}"
                            x-data="{
                                init() {
                                    if (window.talaAmbientStageMount) {
                                        window.talaAmbientStageMount(this.$el);
                                        return;
                                    }
                                    if (!document.querySelector('script[data-tala-solver-stage-loader]')) {
                                        const script = document.createElement('script');
                                        script.src = this.$el.dataset.scriptUrl;
                                        script.dataset.talaSolverStageLoader = 'true';
                                        script.onload = () => window.talaAmbientStageMount && window.talaAmbientStageMount(this.$el);
                                        document.head.appendChild(script);
                                    }
                                }
                            }"
                        >
                            <x-tala-ambient-backdrop variant="stage" wire:ignore />
                            <div class="tala-timetable-empty-stage__content">
                                @if ($isDraftEmptyHero)
                                    @php
                                        $canRetryHero = ! $readOnly && ! $isTermClosed && $this->canRetryActiveRun();
                                        $heroKickerLabel = $isCancelledRun
                                            ? 'Attempt #'.$activeRun->id.' · Cancelled'
                                            : 'Attempt #'.$activeRun->id.' · '.$this->plainAttemptStatusLabel($activeRun);
                                        $heroCombinedBody = trim($emptyDescription.' '.(($plainFailure !== null && ($plainFailure['nextStep'] ?? '') !== '' && ! str_contains($emptyDescription, (string) $plainFailure['nextStep'])) ? $plainFailure['nextStep'] : ''));
                                    @endphp
                                    <div class="tala-error-stage">
                                        <div class="tala-error-stage__icon" aria-hidden="true">
                                            <x-filament::icon icon="heroicon-o-clock" />
                                        </div>
                                        <p class="tala-error-stage__kicker">{{ $heroKickerLabel }}</p>
                                        <h2 class="tala-error-stage__heading">{{ $emptyHeroHeading }}</h2>
                                        <p class="tala-error-stage__body">{{ $heroCombinedBody }}</p>
                                        <div class="tala-error-stage__actions">
                                            @if ($canRetryHero)
                                                {{ $this->retrySolverRunAction }}
                                            @elseif ($canStartFreshAttempt && ! $readOnly && ! $this->isTermClosed() && $readiness['ready'])
                                                {{ $this->generateTimetableAction }}
                                            @endif
                                            <x-filament::button tag="a" color="gray" icon="heroicon-o-document-text" :href="$this->timetableReviewUrl($activeRun->id)">Open solver report</x-filament::button>
                                        </div>
                                        @if ($plainFailure !== null && ($failureTechnical ?? '') !== '')
                                            <p class="tala-error-stage__ref">
                                                <span class="tala-error-stage__ref-label">{{ $isCancelledRun ? 'Details' : 'Error reference' }}</span>
                                                <code class="tala-error-stage__ref-code">{{ $failureTechnical }}</code>
                                            </p>
                                        @endif
                                    </div>
                                @else
                                    <x-servitech-empty-state
                                        :illustrated="true"
                                        :heading="$emptyHeroHeading"
                                        :description="$emptyDescription"
                                    >
                                        @if (! empty($allExternallyArranged))
                                            @if (! empty($allExternallyArrangedOpened))
                                                <x-filament::button
                                                    tag="a"
                                                    color="primary"
                                                    icon="heroicon-o-clipboard-document-list"
                                                    :href="\App\Filament\Resources\Enrollments\EnrollmentResource::getUrl()"
                                                >
                                                    Open enrollments
                                                </x-filament::button>
                                            @elseif (! $readOnly && ! $this->isTermClosed() && $this->openExternallyArrangedClassesAction->isVisible())
                                                {{ $this->openExternallyArrangedClassesAction }}
                                            @endif
                                        @elseif ($canStartFreshAttempt && ! $readOnly && ! $this->isTermClosed() && $readiness['ready'])
                                            {{ $this->generateTimetableAction }}
                                        @endif
                                    </x-servitech-empty-state>
                                @endif

                                @if ($canStartFreshAttempt && ! $readOnly && ! $this->isTermClosed() && ! $readiness['ready'] && $readinessBlockers !== [] && empty($allExternallyArranged))
                                    @php
                                        $groupedBlockers = collect($readinessBlockers)
                                            ->groupBy(fn (array $blocker): string => ($blocker['code'] ?? $blocker['label']).'|'.($blocker['url'] ?? ''))
                                            ->map(function ($group): array {
                                                $first = $group->first();

                                                return [
                                                    'label' => $first['label'],
                                                    'url' => $first['url'],
                                                    'reasons' => $group->pluck('reason')->unique()->values()->all(),
                                                ];
                                            })
                                            ->values();
                                    @endphp
                                    <div class="tala-timetable-prerequisites" aria-label="Timetable prerequisites checklist">
                                        <div class="tala-timetable-prerequisites__head">
                                            <h2>{{ count($readinessBlockers) === 1 ? '1 prerequisite remaining' : count($readinessBlockers).' prerequisites remaining' }}</h2>
                                            <p>Complete each step below before generating a whole-term timetable.</p>
                                        </div>
                                        <ul class="tala-guide-history" aria-label="Timetable prerequisites">
                                            @foreach ($groupedBlockers as $blockerGroup)
                                                @php
                                                    $blockerStepLabel = match ($blockerGroup['label']) {
                                                        'Term Calendar', 'Term calendar' => 'Calendar',
                                                        'Classes', 'Classes & sections', 'Sections & classes' => 'Sections & classes',
                                                        'Resources', 'Faculty & rooms' => 'Faculty & rooms',
                                                        'Timetable' => 'Timetable',
                                                        default => $blockerGroup['label'],
                                                    };
                                                @endphp
                                                <li data-blocker-label="{{ $blockerGroup['label'] }}">
                                                    @if (count($blockerGroup['reasons']) === 1)
                                                        <span>{{ $blockerGroup['reasons'][0] }}</span>
                                                    @else
                                                        <div class="grid gap-1">
                                                            <strong>{{ count($blockerGroup['reasons']) }} items in {{ $blockerStepLabel }}</strong>
                                                            <ul class="list-disc ps-4 text-xs text-[var(--tala-muted)] grid gap-0.5">
                                                                @foreach ($blockerGroup['reasons'] as $reasonLine)
                                                                    <li>{{ $reasonLine }}</li>
                                                                @endforeach
                                                            </ul>
                                                        </div>
                                                    @endif
                                                    <x-filament::button
                                                        tag="a"
                                                        size="sm"
                                                        :color="$loop->first ? 'primary' : 'gray'"
                                                        :icon="match ($blockerGroup['label']) { 'Classes', 'Classes & sections', 'Sections & classes' => 'heroicon-o-rectangle-group', 'Resources', 'Faculty & rooms' => 'heroicon-o-users', 'Timetable' => 'heroicon-o-table-cells', default => 'heroicon-o-calendar' }"
                                                        :href="$blockerGroup['url']"
                                                    >
                                                        {{ $blockerStepLabel }}
                                                    </x-filament::button>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </div>
                        </div>
                        <script src="{{ $solverJsUrl }}" data-navigate-once></script>
                    @endif
                </div>
            </section>

            @php
                $postPublishLinks = ($showOfficial && $selectedVersion && $selectedVersion->state === \App\Models\PublishedTimetableVersion::StatePublished && ! $this->isTermClosed())
                    ? $this->postPublishHandoffLinks()
                    : [];
            @endphp
            @if ($postPublishLinks !== [])
                <nav class="tala-timetable-next-strip" aria-label="Next steps after timetable publication">
                    <span class="tala-timetable-next-strip__lead">
                        <x-filament::icon icon="heroicon-m-check-circle" aria-hidden="true" />
                        <strong>Next up:</strong>
                        <span>Prepare operational windows and student intake</span>
                    </span>
                    <div class="tala-timetable-next-strip__links">
                        @foreach ($postPublishLinks as $nextLink)
                            <a {{ \Filament\Support\generate_href_html($nextLink['url']) }} class="tala-timetable-next-strip__link">
                                <x-filament::icon :icon="$nextLink['icon']" aria-hidden="true" />
                                <span>{{ $nextLink['label'] }}</span>
                                <span class="tala-timetable-next-strip__arrow" aria-hidden="true">&rarr;</span>
                            </a>
                        @endforeach
                    </div>
                </nav>
            @endif

            @if ($hasTimetableRecord)
                <x-filament::modal footer-actions-alignment="end" id="timetable-review-details" width="4xl" teleport="body">
                    <x-slot name="heading">Verification &amp; history</x-slot>
                    <div class="tala-studio-details">
                        @php
                            $evidenceRun = $showOfficial && $selectedVersion ? $selectedVersion->scheduleRun : $activeRun;
                            $evidenceSummary = $evidenceRun ? $evidenceRun->reviewEvidence() : $reviewEvidence;
                            $outcomeCode = $pendingGeneration ? 'In progress' : ($evidenceSummary['outcome'] ?? 'Unknown');
                            $hardChecksPassed = ($showOfficial && $selectedVersion) || (($evidenceSummary['validated'] ?? false) === true);
                            $needsCurrentSources = ! $showOfficial
                                && ! $hardChecksPassed
                                && ! $pendingGeneration
                                && $evidenceRun
                                && (
                                    in_array($evidenceRun->candidate_state, ['Stale', 'Superseded'], true)
                                    || $evidenceRun->status === \App\Models\ScheduleGenerationRun::StatusSuperseded
                                    || in_array($outcomeCode, ['Optimal', 'Feasible', 'Local adjustment'], true)
                                );
                            $verificationStateLabel = $hardChecksPassed
                                ? 'Verified'
                                : ($pendingGeneration ? 'Pending' : ($needsCurrentSources ? 'Needs current sources' : match ($outcomeCode) {
                                    'Infeasible' => 'Conflicting inputs',
                                    'TechnicalFailure' => 'Attempt failed',
                                    'ModelInvalid' => 'Model invalid',
                                    default => 'Needs current sources',
                                }));
                            $verificationStateColor = $hardChecksPassed
                                ? 'success'
                                : ($pendingGeneration ? 'gray' : (in_array($outcomeCode, ['Infeasible', 'TechnicalFailure', 'ModelInvalid'], true) ? 'danger' : 'warning'));
                            $outcomeBadgeLabel = $hardChecksPassed ? match ($outcomeCode) {
                                'Local adjustment' => 'Edited draft',
                                'Optimal' => 'Solver optimal',
                                'Feasible' => 'Solver feasible',
                                default => null,
                            } : null;
                            $outcomeExplainer = $pendingGeneration
                                ? 'Timetable generation is still running. Constraint verification checks will complete automatically once the solver finishes.'
                                : ($isExternallyArrangedVersion
                                    ? 'All confirmed classes in this term are externally arranged (OJT / practicum) and were opened for student enrollment without weekly classroom meetings.'
                                    : ($hardChecksPassed
                                        ? match ($outcomeCode) {
                                            'Optimal' => 'Optimal means every hard rule passed (zero teacher, room, or section overlaps) and the solver proved no cleaner arrangement exists for minimizing student idle gaps and mode switches.',
                                            'Feasible' => 'Feasible means every hard rule passed with zero overlaps, though the solver stopped before proving whether an even tighter arrangement exists.',
                                            'Local adjustment' => 'Manually adjusted schedule verified against all hard rules (zero overlaps, valid rooms, and qualified teachers).',
                                            default => 'Issued official schedule verified against recorded term teaching hours, rooms, and faculty assignments.',
                                        }
                                        : ($needsCurrentSources
                                            ? 'Term inputs changed after this attempt was recorded, or a newer timetable attempt superseded it. Revalidate against current term sources before publishing.'
                                            : match ($outcomeCode) {
                                                'Infeasible' => 'Infeasible means at least two recorded requirements conflict (for example, more classes than eligible teacher units or rooms). Fix the flagged source and generate again.',
                                                default => 'This attempt does not establish a conflict-free whole-term schedule under current term sources.',
                                            })));
                            $runtimeLabel = match (true) {
                                $evidenceRun?->runtime_ms === null => 'Not measured',
                                $evidenceRun->runtime_ms < 1000 => $evidenceRun->runtime_ms.' ms (< 1 second)',
                                $evidenceRun->runtime_ms < 60000 => number_format($evidenceRun->runtime_ms / 1000, 1).' seconds',
                                default => floor($evidenceRun->runtime_ms / 60000).'m '.floor(($evidenceRun->runtime_ms % 60000) / 1000).'s',
                            };
                            $completenessText = $isExternallyArrangedVersion
                                ? 'Externally arranged term · no weekly classroom meetings required.'
                                : ($showOfficial && $selectedVersion
                                    ? $scopeMeetingCount.' official '.\Illuminate\Support\Str::plural('meeting', $scopeMeetingCount).' issued for this term.'
                                    : (str_contains($evidenceSummary['coverage'] ?? '', 'not established')
                                        ? \App\Actions\Scheduling\TimetableFailureLanguage::meetingCompletenessNotEstablished()
                                        : ($evidenceSummary['coverage'] ?? 'Not established for current term sources.')));
                            $conflictStatusText = str_contains($evidenceSummary['conflicts'] ?? '', 'not established')
                                ? \App\Actions\Scheduling\TimetableFailureLanguage::conflictChecksNotEstablished()
                                : ($evidenceSummary['conflicts'] ?? 'Revalidate with current term sources before publishing.');
                            $canGenerateInline = ! $readOnly
                                && ! $isTermClosed
                                && ! $isPostEnrollmentLocked
                                && ! $hasActiveDraft
                                && ! $pendingGeneration
                                && ! $isExternallyArrangedVersion
                                && empty($allExternallyArranged)
                                && ! $this->retainedCandidateNextStep()
                                && ($activeRun || $versions->isNotEmpty() || ($generationReadiness ?? $this->generationReadiness())['ready']);
                        @endphp
                        <section class="tala-studio-evidence" aria-label="Timetable result and next action">
                            <div class="tala-evidence-title">
                                <x-filament::icon :icon="$showOfficial ? 'heroicon-o-check-badge' : 'heroicon-o-document-text'" />
                                <div>
                                    <h2>{{ $timetableStateLabel }}</h2>
                                    <p class="tala-work-footnote">
                                        @if ($showOfficial)
                                            Issued timetable{{ $selectedVersion?->published_at ? ' · '.$selectedVersion->published_at->timezone('Asia/Manila')->format('M j, Y g:i A') : '' }}
                                        @else
                                            Attempt #{{ $activeRun?->id ?? '-' }} · Not official
                                        @endif
                                        @if ($evidenceRun?->runtime_ms !== null)
                                            · Solved in {{ $runtimeLabel }}
                                        @endif
                                    </p>
                                </div>
                            </div>

                            <section class="tala-evidence-surface" aria-label="Plain-language verification checks">
                                <div class="tala-evidence-outcome-row">
                                    <div>
                                        <h3>Verification summary</h3>
                                        <p class="tala-work-footnote">{{ $outcomeExplainer }}</p>
                                    </div>
                                    <div class="tala-evidence-outcome-badge">
                                        <x-filament::badge :color="$verificationStateColor" size="sm">
                                            {{ $verificationStateLabel }}
                                        </x-filament::badge>
                                        @if ($outcomeBadgeLabel !== null)
                                            <x-filament::badge color="gray" size="sm">
                                                {{ $outcomeBadgeLabel }}
                                            </x-filament::badge>
                                        @endif
                                    </div>
                                </div>
                                <ul class="tala-evidence-checklist">
                                    @if ($isExternallyArrangedVersion)
                                        <li class="is-pass">
                                            <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Externally arranged delivery:</strong> All confirmed classes are OJT / practicum offerings opened for enrollment without weekly classroom slots.</span>
                                        </li>
                                        <li class="is-pass">
                                            <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Meeting completeness:</strong> {{ $completenessText }}</span>
                                        </li>
                                    @elseif ($hardChecksPassed)
                                        <li class="is-pass">
                                            <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Zero teacher overlaps:</strong> No faculty member is scheduled for two classes at the same time.</span>
                                        </li>
                                        <li class="is-pass">
                                            <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Zero room &amp; section conflicts:</strong> Every on-campus meeting fits its room capacity and type with no double-booking.</span>
                                        </li>
                                        <li class="is-pass">
                                            <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Faculty availability &amp; unit limits:</strong> Assigned classes respect declared teaching hours and term load caps.</span>
                                        </li>
                                        <li class="is-pass">
                                            <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Meeting completeness:</strong> {{ $completenessText }}</span>
                                        </li>
                                    @elseif ($pendingGeneration)
                                        <li class="is-neutral">
                                            <x-filament::icon icon="heroicon-o-clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Conflict &amp; capacity verification:</strong> Teacher, room, and student-section checks run automatically when solving finishes.</span>
                                        </li>
                                        <li class="is-neutral">
                                            <x-filament::icon icon="heroicon-o-clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Meeting completeness:</strong> Verifies every required class meeting is placed once the solver completes.</span>
                                        </li>
                                    @else
                                        <li class="is-pending">
                                            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Current-term revalidation required:</strong> {{ $needsCurrentSources ? 'Term sources changed after this attempt was generated, or a newer attempt superseded it.' : 'Hard-rule conflict and completeness checks were not established for this attempt.' }}</span>
                                        </li>
                                        <li class="is-neutral">
                                            <x-filament::icon icon="heroicon-o-calendar" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Meeting completeness:</strong> {{ $completenessText }}</span>
                                        </li>
                                        <li class="is-neutral">
                                            <x-filament::icon icon="heroicon-o-shield-exclamation" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Independent conflict status:</strong> {{ $conflictStatusText }}</span>
                                        </li>
                                    @endif
                                    @if (! $isExternallyArrangedVersion)
                                        <li class="is-neutral">
                                            <x-filament::icon icon="heroicon-o-clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <span><strong>Solver runtime:</strong> {{ $runtimeLabel }}</span>
                                        </li>
                                    @endif
                                </ul>
                            </section>

                            @if ($timetablePresentation['synthetic'] ?? false)<p class="tala-work-footnote">Preview dataset · Synthetic review data</p>@endif
                            @if ($showOfficial && $selectedVersion)
                                <section class="tala-evidence-surface" aria-label="Publication facts">
                                    <h3>Official record <x-filament::badge :color="$selectedVersion->state === 'Published' ? 'success' : 'gray'">{{ $selectedVersion->state }}</x-filament::badge></h3>
                                    <dl class="tala-evidence-facts">
                                        <div><dt>Published</dt><dd>{{ $selectedVersion->published_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }}</dd></div>
                                        @if ($selectedVersion->authority_reference)<div><dt>Approval note / memo</dt><dd>{{ $selectedVersion->authority_reference }}</dd></div>@endif
                                    </dl>
                                    <p class="tala-work-footnote">Changes are prepared and reviewed separately so active student enrollments stay protected.</p>
                                </section>
                                @if (! $isExternallyArrangedVersion || $selectedVersion->schedule_run_id !== null || $canGenerateInline)
                                    <div class="tala-evidence-actions">
                                        @if (! $isExternallyArrangedVersion)
                                            <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-o-printer" :href="route('timetable.version.print', ['version' => $selectedVersion, 'timetableView' => $timetableView, 'timetableFormat' => $timetableFormat, 'viewFilter' => $viewFilter, 'programFilter' => $programFilter, 'yearFilter' => $yearFilter, 'tableSearch' => $tableSearch])" target="_blank">Print whole term</x-filament::button>
                                        @endif
                                        @if ($selectedVersion->schedule_run_id !== null)
                                            <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-o-arrow-top-right-on-square" :href="$this->timetableReviewUrl($selectedVersion->schedule_run_id)">Open solver report</x-filament::button>
                                        @endif
                                        @if ($canGenerateInline)
                                            <x-filament::button color="gray" size="sm" icon="heroicon-o-sparkles" wire:click="openGenerateFromDetails">New draft</x-filament::button>
                                        @endif
                                    </div>
                                @endif
                            @elseif ($activeRun)
                                <div class="tala-evidence-actions">
                                    <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-o-arrow-top-right-on-square" :href="$this->timetableReviewUrl($activeRun->id)">
                                        Open solver report
                                    </x-filament::button>
                                    @if ($canGenerateInline)
                                        <x-filament::button color="gray" size="sm" icon="heroicon-o-sparkles" wire:click="openGenerateFromDetails">New draft</x-filament::button>
                                    @endif
                                </div>
                            @endif
                            @if ($showOfficial && $workingRun)
                                <div class="tala-evidence-source-switch"><div><h3>Active draft (Attempt #{{ $workingRun->id }})</h3><p class="tala-work-footnote">Review unpublished changes separately from the official timetable.</p></div><x-filament::button color="gray" size="sm" icon="heroicon-o-pencil-square" wire:click="chooseTimetable('draft:{{ $workingRun->id }}')" x-on:click="$dispatch('close-modal', { id: 'timetable-review-details' })">Open draft</x-filament::button></div>
                            @elseif (! $showOfficial && $currentVersion)
                                <div class="tala-evidence-source-switch"><div><h3>Current official timetable</h3><p class="tala-work-footnote">The published timetable stays live until replaced.</p></div><x-filament::button color="gray" size="sm" wire:click="chooseTimetable('official:{{ $currentVersion->id }}')" x-on:click="$dispatch('close-modal', { id: 'timetable-review-details' })">View official</x-filament::button></div>
                            @endif
                        </section>
                        @if ($activeRun && ! $showOfficial && ! $readOnly && ! $isTermClosed && $this->retainedCandidateNextStep())
                            <p class="tala-work-footnote">{{ $this->retainedCandidateNextStep() }}</p>
                        @endif
                        @if ($activeRun && ! $showOfficial)
                            <section class="tala-evidence-surface" aria-label="Result measures">
                                <h3>Result measures</h3>
                                <p class="tala-work-footnote">Attempt runtime: {{ $activeRun->runtime_ms === null ? 'Not measured' : number_format($activeRun->runtime_ms).' ms' }}</p>
                                <dl class="tala-evidence-facts">@foreach ($activeRun->qualityPresentation() as $measure)<div><dt>{{ $measure['label'] }}</dt><dd>{{ $measure['value'] }}</dd></div>@endforeach</dl>
                                <p class="tala-work-footnote">Faculty load imbalance includes every eligible teacher captured by the attempt, including teachers with no assignments.</p>
                            </section>
                        @endif
                        @php
                            $historyRuns = ($nonPublishedRuns ?? $allRuns->where('status', '!=', 'published')
                                ->filter(fn ($run) => ($activeRun?->id === $run->id) || ! \App\Actions\Scheduling\RevertCandidateRun::isIntermediateAdjustmentSnapshot($run)))
                                ->values();
                        @endphp
                        @if ($historyRuns->count() > 1 || $versions->count() > 1)
                            <section class="tala-evidence-surface" aria-label="Earlier timetable history">
                                <h3>Earlier timetable history</h3>
                                <p class="tala-work-footnote">Opening an earlier result does not change the official timetable.</p>
                                <ul class="tala-guide-history">@foreach ($historyRuns->take(10) as $run)<li><span><strong>Attempt #{{ $run->id }}</strong> · {{ $run->created_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} · {{ $this->plainAttemptStatusLabel($run) }}</span><x-filament::button color="gray" size="sm" wire:click="chooseTimetable('draft:{{ $run->id }}')" x-on:click="$dispatch('close-modal', { id: 'timetable-review-details' })" :disabled="! $showOfficial && $activeRun?->id === $run->id">{{ ! $showOfficial && $activeRun?->id === $run->id ? 'Viewing this attempt' : 'Open attempt' }}</x-filament::button></li>@endforeach
                                @foreach ($versions as $version)<li><span><strong>{{ $version->state }} v{{ $version->version }}</strong> · {{ $version->published_at?->timezone('Asia/Manila')->format('M j, Y') }}</span><x-filament::button color="gray" size="sm" wire:click="chooseTimetable('official:{{ $version->id }}')" x-on:click="$dispatch('close-modal', { id: 'timetable-review-details' })" :disabled="$showOfficial && $selectedVersion?->id === $version->id">{{ $showOfficial && $selectedVersion?->id === $version->id ? 'Viewing this version' : 'Open version' }}</x-filament::button></li>@endforeach</ul>
                                @if ($historyRuns->count() > 10)
                                    <p class="tala-work-footnote">
                                        Showing latest 10 attempts of {{ $historyRuns->count() }}.
                                        <a class="fi-link" {{ \Filament\Support\generate_href_html(\App\Filament\Resources\ScheduleGenerationRuns\ScheduleGenerationRunResource::getUrl('index', ['termId' => $term?->id])) }}>View full solver history</a>
                                    </p>
                                @endif
                            </section>
                        @endif
                    </div>
                    <x-slot name="footerActions"><x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'timetable-review-details' })">Close</x-filament::button></x-slot>
                </x-filament::modal>

                @php
                    $printMeetingsPayload = collect($timetablePresentation['allMeetings'] ?? $timetablePresentation['meetings'] ?? [])
                        ->map(fn (array $m): array => [
                            'id' => (string) ($m['id'] ?? ''),
                            'class' => (string) ($m['class'] ?? ''),
                            'sectionDisplay' => (string) ($m['sectionDisplay'] ?? ''),
                            'faculty' => (string) ($m['faculty'] ?? ''),
                            'room' => (string) ($m['room'] ?? ''),
                            'courseCode' => (string) ($m['courseCode'] ?? ''),
                            'courseTitle' => (string) ($m['courseTitle'] ?? ''),
                            'dayLabel' => (string) ($m['dayLabel'] ?? ''),
                            'time' => (string) ($m['time'] ?? ''),
                            'component' => (string) ($m['component'] ?? ''),
                            'componentBadge' => (string) ($m['componentBadge'] ?? ''),
                            'sections' => array_values(array_map(
                                fn (array $s): array => [
                                    'id' => (string) ($s['id'] ?? ''),
                                    'label' => (string) ($s['label'] ?? ''),
                                    'program' => (string) ($s['program'] ?? ''),
                                    'years' => array_values(is_array($s['years'] ?? null) ? $s['years'] : []),
                                ],
                                is_array($m['sections'] ?? null) ? $m['sections'] : [],
                            )),
                        ])
                        ->values()
                        ->all();
                    $printBaseUrl = ($showOfficial && $selectedVersion)
                        ? route('timetable.version.print', ['version' => $selectedVersion])
                        : ((! $showOfficial && $activeRun && $scopeMeetingCount > 0)
                            ? route('timetable.draft.print', ['run' => $activeRun])
                            : '');
                @endphp
                <x-filament::modal id="timetable-print-options" width="lg" teleport="body">
                    <x-slot name="heading">{{ $showOfficial ? 'Print official timetable' : 'Print draft timetable' }}</x-slot>
                    <x-slot name="description">{{ $showOfficial ? 'Choose which classes and layout to include in your official printout.' : 'Opens a formatted draft review document stamped DRAFT · NOT OFFICIAL.' }}</x-slot>

                    <div
                        wire:key="print-options-{{ $showOfficial ? 'official-'.($selectedVersion?->id ?? '0') : 'draft-'.($activeRun?->id ?? '0') }}-{{ count($printMeetingsPayload) }}"
                        class="space-y-4"
                        x-data="{
                            isOfficial: {{ \Illuminate\Support\Js::from((bool) ($showOfficial && $selectedVersion)) }},
                            printBaseUrl: {{ \Illuminate\Support\Js::from($printBaseUrl) }},
                            meetings: {{ \Illuminate\Support\Js::from($printMeetingsPayload) }},
                            sectionOptions: {{ \Illuminate\Support\Js::from($interactiveContext['sectionOptions'] ?? []) }},
                            facultyOptions: {{ \Illuminate\Support\Js::from($interactiveContext['facultyOptions'] ?? []) }},
                            roomOptions: {{ \Illuminate\Support\Js::from($interactiveContext['roomOptions'] ?? []) }},
                            programOptions: {{ \Illuminate\Support\Js::from($interactiveContext['programOptions'] ?? []) }},
                            yearOptions: {{ \Illuminate\Support\Js::from($interactiveContext['yearOptions'] ?? []) }},
                            scope: {{ \Illuminate\Support\Js::from(in_array($timetableView, ['whole', 'section', 'faculty', 'room'], true) ? $timetableView : 'section') }},
                            entity: {{ \Illuminate\Support\Js::from((string) ($viewFilter ?? '')) }},
                            program: {{ \Illuminate\Support\Js::from((string) ($programFilter ?? '')) }},
                            year: {{ \Illuminate\Support\Js::from((string) ($yearFilter ?? '')) }},
                            subject: '',
                            format: {{ \Illuminate\Support\Js::from($timetableFormat === 'list' ? 'list' : 'week') }},
                            search: {{ \Illuminate\Support\Js::from((string) ($tableSearch ?? '')) }},
                            get subjectOptions() {
                                const seen = new Map();
                                for (const m of (this.meetings || [])) {
                                    const code = String(m.courseCode || '').trim();
                                    if (!code || seen.has(code)) continue;
                                    const title = String(m.courseTitle || '').trim();
                                    seen.set(code, { code, label: title && title !== code ? `${code} · ${title}` : code });
                                }
                                return Array.from(seen.values()).sort((a, b) => a.code.localeCompare(b.code));
                            },
                            syncFromActiveView(state = null) {
                                const src = state || window.__talaTimetableFilterState;
                                if (!src || typeof src !== 'object') return;
                                this.scope = ['whole', 'section', 'faculty', 'room'].includes(src.viewMode) ? src.viewMode : 'section';
                                this.program = (this.scope === 'section' || this.scope === 'whole') ? String(src.programFilter || '') : '';
                                this.year = (this.scope === 'section' || this.scope === 'whole') ? String(src.yearFilter || '') : '';
                                this.entity = this.scope === 'whole' ? '' : String(src.entityFilter || '');
                                this.onProgramOrYearChange();
                                this.format = (src.format === 'list' || src.mode === 'list') ? 'list' : 'week';
                                this.search = String(src.searchQuery || '');
                            },
                            onScopeChange() {
                                this.entity = '';
                                this.program = '';
                                this.year = '';
                                if (this.scope === 'whole') {
                                    this.format = 'list';
                                } else {
                                    this.format = 'week';
                                }
                                if (this.scope === 'section' && this.filteredSectionOptions.length > 0) {
                                    this.entity = String(this.filteredSectionOptions[0].id);
                                }
                            },
                            get canSelectSection() {
                                return true;
                            },
                            get filteredSectionOptions() {
                                return (this.sectionOptions || []).filter(sec => {
                                    const progOk = !this.program || sec.program === this.program;
                                    const yearOk = !this.year || (Array.isArray(sec.years) && sec.years.includes(this.year));
                                    return progOk && yearOk;
                                });
                            },
                            onProgramOrYearChange() {
                                if (this.scope !== 'section') return;
                                const opts = this.filteredSectionOptions;
                                if (opts.length === 0) {
                                    this.entity = '';
                                    return;
                                }
                                if (this.entity !== '') {
                                    const stillValid = opts.some(sec => String(sec.id) === String(this.entity));
                                    if (!stillValid) {
                                        this.entity = String(opts[0].id);
                                    }
                                }
                            },
                            matchesMeeting(m) {
                                if (!m) return false;
                                if (this.scope === 'section' && this.entity !== '') {
                                    const secMatch = (m.sections || []).some(s => String(s.id) === String(this.entity) || s.label === this.entity)
                                        || m.class === this.entity;
                                    if (!secMatch) return false;
                                } else if (this.scope === 'faculty' && this.entity !== '') {
                                    if (m.faculty !== this.entity) return false;
                                } else if (this.scope === 'room' && this.entity !== '') {
                                    if (m.room !== this.entity) return false;
                                }
                                if ((this.scope === 'section' || this.scope === 'whole') && (this.program !== '' || this.year !== '')) {
                                    const progYearMatch = (m.sections || []).some(s => {
                                        const pOk = !this.program || s.program === this.program;
                                        const yOk = !this.year || (s.years || []).includes(this.year);
                                        return pOk && yOk;
                                    });
                                    if (!progYearMatch) return false;
                                }
                                if (this.subject !== '') {
                                    if (String(m.courseCode || '').trim().toLowerCase() !== String(this.subject).trim().toLowerCase()) {
                                        return false;
                                    }
                                }
                                const q = (this.search || '').trim().toLowerCase();
                                if (q !== '') {
                                    const haystack = [
                                        m.courseCode,
                                        m.courseTitle,
                                        m.class,
                                        m.sectionDisplay,
                                        m.faculty,
                                        m.room,
                                        m.dayLabel,
                                        m.time,
                                        m.component,
                                        m.componentBadge,
                                    ].filter(Boolean).join(' ').toLowerCase();
                                    if (!haystack.includes(q)) return false;
                                }
                                return true;
                            },
                            get totalCount() {
                                return (this.meetings || []).length;
                            },
                            get matchingCount() {
                                return (this.meetings || []).filter(m => this.matchesMeeting(m)).length;
                            },
                            buildPrintUrl() {
                                if (!this.printBaseUrl) return '#';
                                const params = new URLSearchParams();
                                params.set('timetableView', this.scope);
                                params.set('timetableFormat', this.format);
                                params.set('applyFilters', '1');
                                if (this.scope !== 'whole' && this.entity !== '') {
                                    params.set('viewFilter', this.entity);
                                }
                                if ((this.scope === 'section' || this.scope === 'whole') && this.program !== '') {
                                    params.set('programFilter', this.program);
                                }
                                if ((this.scope === 'section' || this.scope === 'whole') && this.year !== '') {
                                    params.set('yearFilter', this.year);
                                }
                                if (this.subject !== '') {
                                    params.set('subjectFilter', this.subject);
                                }
                                if ((this.search || '').trim() !== '') {
                                    params.set('tableSearch', this.search.trim());
                                }
                                const sep = this.printBaseUrl.includes('?') ? '&' : '?';
                                return this.printBaseUrl + sep + params.toString();
                            },
                            executePrint() {
                                if (this.matchingCount === 0 || !this.printBaseUrl) return;
                                window.open(this.buildPrintUrl(), '_blank', 'noopener');
                                this.$dispatch('close-modal', { id: 'timetable-print-options' });
                            },
                        }"
                        x-on:tala-open-print-options.window="syncFromActiveView()"
                        x-on:tala-timetable-filter-sync.window="syncFromActiveView($event.detail)"
                    >
                        @if (! $showOfficial)
                            <div class="flex items-start gap-2.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2.5 text-xs leading-relaxed text-amber-900 dark:border-amber-500/40 dark:bg-amber-950/40 dark:text-amber-200" role="note">
                                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                <span><strong>Draft review copy:</strong> Prints with a <strong>DRAFT · NOT OFFICIAL</strong> watermark for internal review. Publish the timetable before issuing official schedules.</span>
                            </div>
                        @endif

                        <div class="grid gap-1.5">
                            <label for="print-opt-scope" class="text-sm font-medium text-zinc-800 dark:text-zinc-200">View by</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="print-opt-scope" x-model="scope" x-on:change="onScopeChange()">
                                    <option value="section">By student section</option>
                                    <option value="faculty">By teacher</option>
                                    <option value="room">By room</option>
                                    <option value="whole">All classes (whole term)</option>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2" x-cloak x-show="(scope === 'section' || scope === 'whole') && (programOptions.length > 0 || yearOptions.length > 0)">
                            <div class="grid gap-1.5" x-show="programOptions.length > 0">
                                <label for="print-opt-program" class="text-sm font-medium text-zinc-800 dark:text-zinc-200">Program</label>
                                <x-filament::input.wrapper>
                                    <x-filament::input.select id="print-opt-program" x-model="program" x-on:change="onProgramOrYearChange()">
                                        <option value="">All programs</option>
                                        <template x-for="prog in programOptions" :key="prog">
                                            <option :value="prog" x-text="prog"></option>
                                        </template>
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                            </div>

                            <div class="grid gap-1.5" x-show="yearOptions.length > 0">
                                <label for="print-opt-year" class="text-sm font-medium text-zinc-800 dark:text-zinc-200">Year level</label>
                                <x-filament::input.wrapper>
                                    <x-filament::input.select id="print-opt-year" x-model="year" x-on:change="onProgramOrYearChange()">
                                        <option value="">All years</option>
                                        <template x-for="yr in yearOptions" :key="yr">
                                            <option :value="yr" x-text="yr"></option>
                                        </template>
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                            </div>
                        </div>

                        <div class="grid gap-1.5" x-cloak x-show="scope === 'section'">
                            <label for="print-opt-section" class="text-sm font-medium text-zinc-800 dark:text-zinc-200">Student section</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="print-opt-section" x-model="entity">
                                    <option value="" x-text="filteredSectionOptions.length === 0 ? 'No sections match selection' : 'All matching sections'"></option>
                                    <template x-for="sec in filteredSectionOptions" :key="sec.id">
                                        <option :value="sec.id" x-text="sec.label"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="grid gap-1.5" x-cloak x-show="scope === 'faculty'">
                            <label for="print-opt-faculty" class="text-sm font-medium text-zinc-800 dark:text-zinc-200">Teacher</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="print-opt-faculty" x-model="entity">
                                    <option value="">All teachers</option>
                                    <template x-for="fac in facultyOptions" :key="fac">
                                        <option :value="fac" x-text="fac"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="grid gap-1.5" x-cloak x-show="scope === 'room'">
                            <label for="print-opt-room" class="text-sm font-medium text-zinc-800 dark:text-zinc-200">Room</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="print-opt-room" x-model="entity">
                                    <option value="">All rooms</option>
                                    <template x-for="rm in roomOptions" :key="rm">
                                        <option :value="rm" x-text="rm"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="grid gap-1.5" x-cloak x-show="subjectOptions.length > 0">
                            <label for="print-opt-subject" class="text-sm font-medium text-zinc-800 dark:text-zinc-200">Subject (optional)</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="print-opt-subject" x-model="subject">
                                    <option value="">All subjects</option>
                                    <template x-for="subj in subjectOptions" :key="subj.code">
                                        <option :value="subj.code" x-text="subj.label"></option>
                                    </template>
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>

                        <div class="grid gap-1.5">
                            <span class="text-sm font-medium text-zinc-800 dark:text-zinc-200">Layout format</span>
                            <x-tala-navigation compact stretch label="Print layout format" class="tala-print-format-tabs">
                                <x-filament::tabs.item
                                    icon="heroicon-o-calendar-days"
                                    alpine-active="format === 'week'"
                                    x-bind:aria-pressed="format === 'week' ? 'true' : 'false'"
                                    x-on:click="format = 'week'"
                                >
                                    Weekly grid
                                </x-filament::tabs.item>
                                <x-filament::tabs.item
                                    icon="heroicon-o-list-bullet"
                                    alpine-active="format === 'list'"
                                    x-bind:aria-pressed="format === 'list' ? 'true' : 'false'"
                                    x-on:click="format = 'list'"
                                >
                                    List view
                                </x-filament::tabs.item>
                            </x-tala-navigation>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400" x-cloak x-show="((scope === 'whole' || (scope === 'section' && entity === '') || (scope === 'faculty' && entity === '') || (scope === 'room' && entity === '')) && format === 'week')">
                                <span x-show="scope === 'faculty' && entity === ''">Prints 1 landscape weekly schedule per teacher (multi-page batch packet).</span>
                                <span x-show="scope === 'room' && entity === ''">Prints 1 landscape weekly schedule per room (multi-page batch packet).</span>
                                <span x-show="scope === 'whole' || (scope === 'section' && entity === '')">Prints 1 landscape weekly calendar per student section (multi-page batch packet).</span>
                            </p>
                        </div>

                        <div
                            class="flex items-center gap-2 rounded-lg border px-3 py-2.5 text-sm tabular-nums"
                            :class="matchingCount > 0
                                ? 'border-zinc-200 bg-zinc-50 text-zinc-700 dark:border-white/10 dark:bg-zinc-900/60 dark:text-zinc-200'
                                : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-500/40 dark:bg-amber-950/40 dark:text-amber-200'"
                        >
                            <template x-if="matchingCount > 0">
                                <span class="flex items-center gap-2">
                                    <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0 text-[var(--tala-brand)]" aria-hidden="true" />
                                    <span>Prints <strong x-text="matchingCount"></strong> of <strong x-text="totalCount"></strong> scheduled <span x-text="totalCount === 1 ? 'meeting' : 'meetings'"></span></span>
                                </span>
                            </template>
                            <template x-if="matchingCount === 0">
                                <span class="flex items-center gap-2">
                                    <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    <span>No scheduled meetings match these filters. Adjust your selection before printing.</span>
                                </span>
                            </template>
                        </div>

                        <div class="flex items-center justify-end gap-3 border-t border-zinc-200 pt-4 dark:border-white/10">
                            <x-filament::button
                                type="button"
                                color="gray"
                                x-on:click="$dispatch('close-modal', { id: 'timetable-print-options' })"
                            >
                                Cancel
                            </x-filament::button>
                            <x-filament::button
                                type="button"
                                color="primary"
                                icon="heroicon-o-printer"
                                x-bind:disabled="matchingCount === 0 || !printBaseUrl"
                                x-on:click="executePrint()"
                            >
                                {{ $showOfficial ? 'Print schedule' : 'Print draft copy' }}
                            </x-filament::button>
                        </div>
                    </div>
                </x-filament::modal>
            @endif

            @if ($showOfficial && $selectedVersion && $scopeMeetingCount > 0)
                <x-filament::modal
                    id="timetable-substitutions"
                    width="4xl"
                    teleport="body"
                    :heading="'Temporary teacher substitutions'"
                    :description="'Date-ranged relief coverage overlaid on Official Rev '.$publishedVersionNumber.'. Original grading ownership stays intact and schedules revert automatically after the end date.'"
                >
                    <div class="space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-sm text-zinc-600 dark:text-zinc-400">
                                {{ $activeSubstitutionsCount === 0 ? 'No active or upcoming temporary substitutions.' : $activeSubstitutionsCount.' active or upcoming '.\Illuminate\Support\Str::plural('substitution', $activeSubstitutionsCount).' recorded.' }}
                            </p>
                            @if ($canReviseOfficial)
                                <x-filament::button
                                    type="button"
                                    color="primary"
                                    size="sm"
                                    icon="heroicon-o-user-plus"
                                    x-on:click="$dispatch('close-modal', { id: 'timetable-substitutions' })"
                                    wire:click="mountAction('recordFacultySubstitution')"
                                >
                                    Record substitution
                                </x-filament::button>
                            @endif
                        </div>

                        @if ($activeSubstitutionsList->isNotEmpty())
                            <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-white dark:divide-white/10 dark:border-white/10 dark:bg-zinc-900">
                                @foreach ($activeSubstitutionsList as $sub)
                                    @php
                                        $subSpec = $sub->section?->courseRevision ?? $sub->section?->termOffering?->curriculumEntry?->courseSpecification;
                                        $subCourseCode = $subSpec?->course?->code ?? 'Subject';
                                        $subCourseTitle = trim((string) ($subSpec?->title ?? ''));
                                        $subSectionCode = $sub->section?->code ?? '#'.$sub->section_id;
                                        $isActiveNow = $sub->isCurrentlyActive();
                                    @endphp
                                    <div class="flex flex-wrap items-start justify-between gap-3 p-4">
                                        <div class="min-w-0 flex-1 space-y-1">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-semibold text-zinc-950 dark:text-white">{{ $subCourseCode }}{{ $subCourseTitle !== '' ? ' · '.$subCourseTitle : '' }} ({{ $subSectionCode }})</span>
                                                <x-filament::badge :color="$isActiveNow ? 'warning' : 'gray'" size="sm">
                                                    {{ $isActiveNow ? 'Active now' : 'Scheduled' }}
                                                </x-filament::badge>
                                                <span class="text-xs font-medium text-zinc-600 tabular-nums dark:text-zinc-400">{{ $sub->dateRangeLabel() }}</span>
                                            </div>
                                            <p class="text-sm text-zinc-700 dark:text-zinc-300">
                                                <strong>{{ $sub->originalFaculty?->name ?? 'Original' }}</strong>
                                                &rarr;
                                                <strong class="text-emerald-700 dark:text-emerald-400">{{ $sub->substituteFaculty?->name ?? 'Substitute' }}</strong>
                                                @if ($sub->overload_confirmed)
                                                    <span class="ml-1 text-xs text-amber-700 dark:text-amber-300">(Temporary overload confirmed)</span>
                                                @endif
                                            </p>
                                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Reason: {{ $sub->reason }}</p>
                                        </div>
                                        @if ($canReviseOfficial)
                                            <div class="flex shrink-0 flex-wrap items-center gap-1.5">
                                                <x-filament::button
                                                    type="button"
                                                    color="gray"
                                                    size="xs"
                                                    icon="heroicon-o-arrows-right-left"
                                                    x-on:click="$dispatch('close-modal', { id: 'timetable-substitutions' })"
                                                    wire:click="mountAction('replaceFacultySubstitution', { substitutionId: {{ $sub->id }} })"
                                                >
                                                    Replace
                                                </x-filament::button>
                                                <x-filament::button
                                                    type="button"
                                                    color="primary"
                                                    size="xs"
                                                    icon="heroicon-o-arrow-right-circle"
                                                    x-on:click="$dispatch('close-modal', { id: 'timetable-substitutions' })"
                                                    wire:click="mountAction('convertSubstitutionToTakeover', { substitutionId: {{ $sub->id }} })"
                                                >
                                                    Make permanent
                                                </x-filament::button>
                                                <x-filament::button
                                                    type="button"
                                                    color="warning"
                                                    size="xs"
                                                    icon="heroicon-o-stop-circle"
                                                    x-on:click="$dispatch('close-modal', { id: 'timetable-substitutions' })"
                                                    wire:click="mountAction('endFacultySubstitution', { substitutionId: {{ $sub->id }} })"
                                                >
                                                    End now
                                                </x-filament::button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="rounded-xl border border-dashed border-zinc-300 px-4 py-8 text-center dark:border-white/15">
                                <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100">No active substitute coverage</p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    Use <strong>Record substitution</strong> for temporary date-ranged absences. For permanent takeovers that transfer grade-encoding ownership, use <strong>Revise official schedule</strong>.
                                </p>
                            </div>
                        @endif
                    </div>
                </x-filament::modal>
            @endif
            @include('filament.pages.partials.timetable-generation-failure-modal')
        </div>
        @endif
    @else
        <section class="tala-task-surface" aria-label="Term timetable">
            <x-servitech-empty-state
                :illustrated="false"
                icon="heroicon-o-table-cells"
                heading="Choose a term"
                description="Open Term Planning to select a term and view or generate its timetable."
            >
                <x-filament::button
                    tag="a"
                    :href="\App\Filament\Pages\TermOverview::getUrl()"
                    color="primary"
                    size="sm"
                    icon="heroicon-m-arrow-right"
                    icon-position="after"
                >
                    Open Term Planning
                </x-filament::button>
            </x-servitech-empty-state>
        </section>
    @endif
    <x-filament-actions::modals />
</x-filament-panels::page>
