<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/tala-student-hub.css').'?v='.filemtime(public_path('css/tala-student-hub.css')) }}">
    @endassets
    @include('filament-actions::components.modals')
    @php $application = $this->application(); @endphp

    @if (! $application || ! $application->currentSubmissionVersion)
        <x-servitech-empty-state
            illustrated
            heading="Your documents appear after you submit"
            description="Upload your copies in the application form. Once you submit, you can follow what the Registrar thinks of each one here."
        >
            <x-filament::button :href="\App\Filament\Applicant\Pages\Application::getUrl(['application' => $application?->id])" tag="a" icon="heroicon-m-pencil-square">
                Open my application
            </x-filament::button>
        </x-servitech-empty-state>
    @else
        @php
            $tz = config('app.display_timezone');
            $rows = $this->preliminaryRows($application);
            $onSiteItems = $this->onSiteItems($application);
            $isClosed = app(\App\Queries\Admissions\AdmissionDeadlineStatus::class)->for($application)['status'] === \App\Queries\Admissions\AdmissionDeadlineStatus::Closed;
            $activeCorrection = $isClosed
                ? null
                : $application->correctionRequests->where('state', \App\Models\ApplicationCorrectionRequest::StateActive)->sortByDesc('sequence')->first();
            $hasEvidenceCorrection = $activeCorrection?->items
                ->where('scope_type', \App\Models\ApplicationCorrectionItem::ScopeEvidence)
                ->isNotEmpty() ?? false;
            $projection = app(\App\Queries\Admissions\ReadyApplicantProjectionQuery::class)->forApplication($application);
            $clearance = $application->enrollmentClearances->firstWhere('id', $projection['clearance_id']);
            $isAdmitted = $application->application_state === \App\Models\AdmissionApplication::StateAdmitted;
            $clearanceTone = ! $isAdmitted ? 'neutral' : ($projection['clearance_result'] === 'Cleared' ? 'success' : 'warning');
            $clearanceNote = $isAdmitted
                ? collect($projection['blockers'])->where('source', 'Registrar enrollment clearance')->pluck('recovery')->filter()->implode(' ')
                    .($clearance ? ' Recorded by '.($clearance->recorder?->getFilamentName() ?? 'Registrar').' on '.$clearance->recorded_at->timezone($tz)->format('M j, Y, g:i A').'.' : '')
                : 'Nothing to do yet. Your receipt keeps the instructions you were given when you submitted.';
        @endphp

        <div class="learner-enrollment student-home student-overview-grid tala-docs">
            @if ($activeCorrection)
                <x-servitech-task-state
                    class="student-overview-card--full"
                    :heading="$activeCorrection->isOverdue()
                        ? 'Corrections are still open'
                        : ($hasEvidenceCorrection ? 'Please replace the marked copy' : 'Field correction requested')"
                    :description="$hasEvidenceCorrection
                        ? ($activeCorrection->isOverdue() ? 'The due date has passed. You can still resubmit your correction.' : 'Open your application, replace only the copy marked below, and send it back.')
                        : ($activeCorrection->isOverdue() ? 'The due date has passed. You can still resubmit your updates in the application form.' : 'The Registrar asked you to update details in your application form. No document replacement was requested.')"
                    icon="heroicon-o-exclamation-triangle"
                    attention
                    eyebrow=""
                    :badge="$hasEvidenceCorrection ? 'Your turn' : 'Action needed'"
                    badge-color="warning"
                    note-label="The Registrar says"
                    :note="$activeCorrection->applicant_instruction"
                >
                    @if ($activeCorrection->due_at)
                        <p class="student-tile-meta tabular-nums">Due {{ $activeCorrection->due_at->timezone($tz)->format('l, M j, Y · g:i A') }}</p>
                    @endif
                    <x-slot:footer>
                        <x-filament::button tag="a" :href="\App\Filament\Applicant\Pages\Application::getUrl(['application' => $application->id])" icon="heroicon-m-arrow-right" icon-position="after">
                            {{ $hasEvidenceCorrection ? 'Fix my application' : 'Open my application' }}
                        </x-filament::button>
                    </x-slot:footer>
                </x-servitech-task-state>
            @endif

            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="tala-docs-uploaded">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-paper-clip" /></span>
                            <h2 id="tala-docs-uploaded">Copies you uploaded</h2>
                        </div>
                    </div>
                    <p class="student-tile-meta">The Registrar checks each one. If a copy needs fixing, it is marked here.</p>
                    @if ($rows === [])
                        <p class="student-tile-meta">Your application did not need any uploads.</p>
                    @else
                        <ul class="tala-doc-tiles">
                            @foreach ($rows as $row)
                                <x-document-tile
                                    :label="$row['requirement']->label"
                                    :state="$this->resultLabel($row['result']).($row['updated_at'] ? ' · '.$row['updated_at']->timezone($tz)->format('M j, Y') : '')"
                                    :tone="$this->resultTone($row['result'])"
                                    :note="collect([filled($row['instruction']) ? (($row['result'] === \App\Models\PreliminaryEvidenceReview::ResultActionNeeded ? 'Registrar: ' : '').$row['instruction']) : null, $row['action'] ?: null])->filter()->implode(' ') ?: null"
                                    :icon="str_contains(strtolower($row['requirement']->label), 'photo') ? 'heroicon-o-photo' : 'heroicon-o-document-text'"
                                    class="tala-doc-tile--tabular"
                                >
                                    @if ($row['evidence'] instanceof \App\Models\DocumentEvidence)
                                        @if (\App\Support\AdmissionEvidenceViewer::canView($row['evidence']))
                                            {{ ($this->viewEvidenceAction)(['evidence' => $row['evidence']->id]) }}
                                        @endif
                                        <x-filament::button tag="a" size="sm" color="gray" outlined icon="heroicon-m-arrow-down-tray" :href="route('admissions.evidence.download', ['evidence' => $row['evidence']])" :aria-label="'Download '.$row['requirement']->label.' private copy'">Download</x-filament::button>
                                    @endif
                                </x-document-tile>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>

            <div class="student-overview-bento-row tala-docs-secondary-row">
                @if ($onSiteItems !== [])
                    <section class="student-overview-card tala-task-surface student-card--two-tone" aria-labelledby="tala-docs-onsite">
                        <div class="student-card__body">
                            <div class="student-overview-card__head">
                                <div class="student-overview-card__title-group">
                                    <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-building-office-2" /></span>
                                    <h2 id="tala-docs-onsite">Papers to bring in person</h2>
                                </div>
                            </div>
                            <p class="student-tile-meta">Bring these to the Registrar's office. They are checked by hand, not uploaded.</p>
                            <ul class="tala-doc-tiles">
                                @foreach ($onSiteItems as $item)
                                    <x-document-tile
                                        :label="$item['label']"
                                        :state="$item['state']"
                                        :tone="match ($item['color']) { 'success' => 'success', 'warning' => 'warning', default => 'neutral' }"
                                        :note="$item['due'].(filled($item['instructions']) ? ' · '.$item['instructions'] : '')"
                                        in-person
                                    />
                                @endforeach
                            </ul>
                        </div>
                    </section>
                @endif

                <x-servitech-task-state
                    heading="Registrar enrollment clearance"
                    :description="! $isAdmitted
                        ? 'After admission, the Registrar checks your papers and clears you for enrollment.'
                        : ($projection['clearance_result'] === 'Cleared'
                            ? 'You are cleared by the Registrar for enrollment.'
                            : ($projection['clearance_result'] === 'ActionNeeded'
                                ? 'The Registrar needs something before completing your enrollment clearance.'
                                : 'The Registrar is reviewing your papers for enrollment clearance.'))"
                    :icon="$clearanceTone === 'success' ? 'heroicon-o-check-badge' : 'heroicon-o-clipboard-document-check'"
                    :attention="$clearanceTone === 'warning'"
                    :success="$clearanceTone === 'success'"
                    eyebrow=""
                    :badge="! $isAdmitted ? 'After admission' : ($projection['clearance_result'] === 'Cleared' ? 'Cleared' : ($projection['clearance_result'] === 'ActionNeeded' ? 'Action needed' : 'Pending'))"
                    :badge-color="match ($clearanceTone) { 'success' => 'success', 'warning' => 'warning', default => 'gray' }"
                    :note="trim($clearanceNote) ?: null"
                />
            </div>

            @if ($application->credentialResults->isNotEmpty())
                <x-supporting-details summary="Earlier paper checks" icon="heroicon-o-clock" class="student-overview-card--full">
                    <ul class="tala-applicant-history-list">
                        @foreach ($application->credentialResults->sortByDesc('recorded_at') as $result)
                            <li><span>{{ $result->requirement->label }} · {{ $this->resultLabel($result->result) }}</span><span class="tabular-nums">{{ $result->recorded_at?->timezone($tz)->format('M j, Y, g:i A') }}</span></li>
                        @endforeach
                    </ul>
                </x-supporting-details>
            @endif
        </div>
    @endif
</x-filament-panels::page>
