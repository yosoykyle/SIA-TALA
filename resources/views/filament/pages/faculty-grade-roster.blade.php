<x-filament-panels::page
    x-data="{
        spaBoundaryHandler: null,
        init() {
            this.spaBoundaryHandler = (event) => {
                const url = event.detail?.url;
                if (! (url instanceof URL) || url.origin !== window.location.origin || url.pathname !== window.location.pathname) {
                    return;
                }
                const currentHasRoster = new URLSearchParams(window.location.search).has('roster');
                const nextHasRoster = url.searchParams.has('roster');
                if (currentHasRoster !== nextHasRoster) {
                    event.preventDefault();
                    window.location.assign(url.href);
                }
            };
            document.addEventListener('livewire:navigate', this.spaBoundaryHandler);
        },
        destroy() {
            if (this.spaBoundaryHandler) {
                document.removeEventListener('livewire:navigate', this.spaBoundaryHandler);
            }
        }
    }"
>
    @assets @vite('resources/css/tala-enrollment.css') @endassets
    @php
        $roster = $membership['roster'] ?? null;
        $designated = $roster !== null && (int) $roster->teachingAssignment?->faculty_user_id === (int) auth()->id();
        $designatedName = $roster?->teachingAssignment?->faculty?->name ?? $roster?->faculty?->name ?? 'assigned';
        $changesRequested = $roster !== null && \App\Support\FacultyGradeWork::hasChangesRequested($roster);
    @endphp

    <div wire:key="faculty-roster-modals">
        <x-filament-actions::modals />
    </div>

    @if ($roster === null)
        <section wire:key="faculty-roster-index" class="faculty-class-worklist tala-faculty-workflow" aria-label="Subjects and sections">
            @if (filled($scopeTitle) || filled($scopeMeta))
                <x-record-scope-bar class="tala-faculty-term-card"
                    :scope-title="$scopeTitle"
                    :scope-meta="$scopeMeta"
                    icon="heroicon-o-calendar-days"
                />
            @endif

            {{ $this->table }}
        </section>
    @elseif (!$membership['isCurrent'])
        <section wire:key="faculty-roster-stale-{{ $roster->id }}" class="faculty-membership-message" role="status">
            <h2>Class membership needs an update</h2>
            <p>Ask the Registrar to refresh this class list, then reload this page. Student list and exports will be available once the Registrar updates the class list.</p>
        </section>
    @else
        <div wire:key="faculty-roster-detail-{{ $roster->id }}" class="faculty-roster-detail-shell">
            @if (! $designated)
                <div class="faculty-class-handoff">
                    <x-servitech-task-state
                        heading="View-only access"
                        :description="'You are assigned as co-faculty for this class. View-only · Designated faculty: '.$designatedName.'. Only the designated faculty member can enter or submit grades.'"
                        scope="Class access"
                        :office="'Designated faculty: '.$designatedName"
                        icon="heroicon-o-lock-closed"
                        badge="View-only"
                        badge-color="gray"
                    />
                </div>
            @elseif ($changesRequested && ($entryWindow['is_open'] ?? false))
                <div class="faculty-class-handoff">
                    <x-servitech-task-state
                        heading="Changes requested by Registrar"
                        description='Only students marked "Changes requested" below can be edited; all other results stay locked and unchanged. Update returned rows and submit again.'
                        scope="Current responsibility and next step"
                        office="You · Designated faculty"
                        icon="heroicon-o-arrow-uturn-left"
                        :attention="true"
                        :badge="trans_choice('{1} :count student returned|[2,*] :count students returned', $workspace['returned'])"
                        badge-color="warning"
                        :note="filled($roster->return_reason) ? $roster->return_reason : null"
                        note-label="Registrar note"
                    />
                </div>
            @elseif ($roster->state === \App\Models\GradeRoster::StateSubmitted)
                <div class="faculty-class-handoff">
                    <x-servitech-task-state
                        heading="Submitted for Registrar review"
                        description="Results are locked while the Registrar reviews this class. You will be notified if any student is returned for changes."
                        scope="Current responsibility and next step"
                        office="Registrar · Review"
                        icon="heroicon-o-clock"
                        badge="Awaiting Registrar"
                        badge-color="info"
                    />
                </div>
            @elseif (! ($entryWindow['is_open'] ?? false) && $roster->state !== \App\Models\GradeRoster::StateReleased)
                @php
                    $opensAt = $entryWindow['opens_at'] ?? null;
                    $entryClosedDescription = match (true) {
                        ($entryWindow['basis'] ?? '') === 'Term is closed' => 'This term is closed. Grades can no longer be changed here.',
                        ($entryWindow['basis'] ?? '') === 'Grade Entry dates not configured' => 'Grade entry has not opened yet. The Registrar sets the dates; you will be notified when it opens.',
                        $opensAt !== null && now()->lt($opensAt) => 'Grade entry opens '.$opensAt->copy()->timezone('Asia/Manila')->format('M j, Y').'. You will be notified when it opens.',
                        default => 'Grade entry has closed. If you still need to enter or update results, request grade reopening above and the Registrar will notify you once reopened.',
                    };
                @endphp
                <div class="faculty-class-handoff">
                    <x-servitech-task-state
                        :heading="$changesRequested ? 'Grade entry closed · Changes requested' : 'Grade entry closed'"
                        :description="$entryClosedDescription"
                        scope="Current responsibility and next step"
                        office="Registrar · Grade entry dates"
                        icon="heroicon-o-lock-closed"
                        :blocked="true"
                        badge="Window closed"
                        badge-color="warning"
                        :note="$changesRequested && filled($roster->return_reason) ? $roster->return_reason : null"
                        note-label="Registrar note"
                    />
                </div>
            @endif

            @if ($designated && $openReopeningRequest instanceof \App\Models\GradeChangeRequest)
                <div class="faculty-class-handoff">
                    <x-servitech-task-state
                        heading="Grade reopening requested"
                        description="Your request has been sent to the Registrar. You will be notified as soon as grade entry is reopened or returned for updates."
                        scope="Pending Registrar review"
                        office="Registrar · Class grades"
                        icon="heroicon-o-clock"
                        :attention="true"
                        badge="Pending Registrar"
                        badge-color="warning"
                        :note="$openReopeningRequest->reason"
                        note-label="Your request"
                    />
                </div>
            @elseif ($designated && $latestReopeningRequest instanceof \App\Models\GradeChangeRequest && $latestReopeningRequest->outcome === \App\Models\GradeChangeRequest::OutcomeDeclined && $roster->state !== \App\Models\GradeRoster::StateReleased)
                <div class="faculty-class-handoff">
                    <x-servitech-task-state
                        heading="Previous reopening request declined"
                        description="The Registrar reviewed your earlier request and kept the current class status. You may submit a new request if circumstances changed."
                        scope="Registrar response"
                        office="Registrar · Class grades"
                        icon="heroicon-o-information-circle"
                        badge="Declined"
                        badge-color="gray"
                        :note="$latestReopeningRequest->reply"
                        note-label="Registrar reply"
                    />
                </div>
            @endif

            @if ($draftSaveBlocked)
                <div class="faculty-membership-message" role="alert">
                    <h2>Your latest change wasn’t saved</h2>
                    <p>{{ $draftSaveError }}</p>
                    <x-filament::button tag="a" color="primary" icon="heroicon-m-arrow-path" :href="$this->reloadUrl()">Reload class</x-filament::button>
                </div>
            @endif

            {{-- #110: Full-width inline grade sheet table (no <form> wrapper so Filament action modals remain independent). --}}
            <div role="form" class="faculty-result-workspace" aria-label="Class result workspace"
                x-on:keydown.enter="if ($event.target.closest('[data-grade-field]') && ! $event.target.closest('.fi-modal')) { $event.preventDefault(); $wire.saveDraft() }"
                x-data="{
                    pending: false,
                    editRevision: 0,
                    transportFailed: false,
                    unsubscribe: null,
                    init() {
                        this.unsubscribe = $wire.interceptRequest(({ request, onFailure, onError, onSuccess }) => {
                            const isDraftSave = Array.from(request?.messages ?? []).some((message) => {
                                if (message?.component?.id !== $wire.$id) {
                                    return false;
                                }
                                const callsSaveDraft = (message.calls ?? []).some((call) => call.method === 'saveDraft');
                                const updatesRows = Object.keys(message.updates ?? {}).some((path) => path.startsWith('data.rows.'));
                                return callsSaveDraft || updatesRows;
                            });
                            if (! isDraftSave) {
                                return;
                            }
                            const revision = this.editRevision;
                            onFailure(() => { if (this.pending) this.transportFailed = true; });
                            onError(() => { if (this.pending) this.transportFailed = true; });
                            onSuccess(() => {
                                if (this.editRevision === revision && ! $wire.draftSaveError) {
                                    this.pending = false;
                                    this.transportFailed = false;
                                }
                            });
                        });
                    },
                    destroy() { this.unsubscribe?.(); }
                }"
                x-on:input="if ($event.target.closest('[data-grade-field]')) { pending = true; editRevision++ }"
                x-on:change="if ($event.target.closest('[data-grade-field]')) { pending = true; editRevision++ }"
                x-on:roster-draft-saved.window="pending = false; transportFailed = false"
                x-on:beforeunload.window="if ($el.isConnected && ! $wire.draftSaveBlocked && (pending || transportFailed || Boolean($wire.draftSaveError))) { $event.preventDefault(); $event.returnValue = ''; }"
            >
                {{ $this->table }}

                <footer class="tala-task-surface faculty-grade-sheet-footer" aria-label="Submission status and actions">
                    @php
                        $missingFinalResults = (int) ($workspace['missingFinalResults'] ?? 0);
                        $missingIncNotes = (int) ($workspace['missingIncNotes'] ?? 0);
                        $rosterReadyToSubmit = $missingFinalResults === 0 && $missingIncNotes === 0 && ($workspace['total'] ?? 0) > 0;
                        $readinessParts = collect([
                            $missingFinalResults > 0 ? $missingFinalResults.' missing '.str('result')->plural($missingFinalResults) : null,
                            $missingIncNotes > 0 ? $missingIncNotes.' missing INC '.str('note')->plural($missingIncNotes) : null,
                        ])->filter();
                    @endphp
                    <div class="faculty-result-progress-copy">
                        <strong>{{ $workspace['recorded'] }} of {{ $workspace['total'] }} results recorded</strong>
                        @if ($this->canEditSelectedRoster())
                            <p role="status" aria-live="polite" @class(['faculty-result-readiness-note', 'is-ready' => $rosterReadyToSubmit])>
                                {{ $rosterReadyToSubmit ? 'Ready to submit' : $readinessParts->implode(' · ') }}
                            </p>
                        @endif
                        @if ($workspace['returned'] > 0 || ! $designated)
                            <p>{{ $workspace['returned'] > 0 ? trans_choice('{1} :count result returned for changes|[2,*] :count results returned for changes', $workspace['returned']) : '' }}{{ $workspace['returned'] > 0 && ! $designated ? ' · ' : '' }}{{ ! $designated ? 'View-only access · Designated faculty: '.$designatedName : '' }}</p>
                        @endif
                    </div>

                    @if ($this->canEditSelectedRoster())
                        <div class="faculty-result-footer-actions">
                            <div role="status" aria-live="polite" class="faculty-result-save-state">
                                <span wire:offline>Offline · Changes are not saved. Keep this page open.</span>
                                <div wire:offline.class="hidden">
                                    <span x-cloak x-show="transportFailed || $wire.draftSaveError">
                                        <span x-text="transportFailed ? 'Save not confirmed' : 'Not saved'"></span> · <span x-text="transportFailed ? 'Check your connection and retry.' : $wire.draftSaveError"></span>
                                    </span>
                                    <span x-show="!transportFailed && !$wire.draftSaveError" class="faculty-result-save-confirmation">
                                        <x-filament::icon icon="heroicon-m-check-circle" class="size-4" x-show="!pending" aria-hidden="true" />
                                        <span x-cloak x-show="pending">Saving draft…</span>
                                        <span x-show="!pending">{{ $workspace['hasUnsavedChanges'] ? 'Changes are not saved' : 'Draft saved' }}</span>
                                    </span>
                                    @if ($draftSaveBlocked)
                                        <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-m-arrow-path" :href="$this->reloadUrl()">Reload</x-filament::button>
                                    @else
                                        <x-filament::button type="button" color="gray" size="sm" x-cloak x-show="transportFailed || $wire.draftSaveError" wire:click="saveDraft" wire:loading.attr="disabled" wire:target="saveDraft">Retry save</x-filament::button>
                                    @endif
                                </div>
                            </div>
                            {{ $this->submitAction }}
                        </div>
                        @if ($isStudentListFiltered)
                            <p class="faculty-result-submission-scope">Submission includes all {{ $workspace['total'] }} students, including those outside this view.</p>
                        @endif
                    @endif
                </footer>
            </div>
        </div>
    @endif
</x-filament-panels::page>
