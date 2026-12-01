<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/tala-student-hub.css').'?v='.filemtime(public_path('css/tala-student-hub.css')) }}">
    @endassets
    @php
        $receipt = $this->receipt();
        $snapshot = $receipt->snapshot;
        $application = $receipt->application;
        $isCurrent = $receipt->id === $application->current_submission_version_id;
        $isClosed = app(\App\Queries\Admissions\AdmissionDeadlineStatus::class)->for($application)['status'] === \App\Queries\Admissions\AdmissionDeadlineStatus::Closed;
        $notRecorded = 'Not recorded for this submission.';
        $receivedCopies = collect($snapshot['requirements'] ?? [])->filter(fn (array $requirement): bool => filled($requirement['evidence'] ?? null));
        $programName = filled($snapshot['program']['name'] ?? null)
            ? \App\Models\Program::applicantName((string) $snapshot['program']['name'])
            : $notRecorded;
    @endphp

    {{-- Calm, spacious full-width single-flow official receipt (#94). --}}
    <div class="learner-enrollment student-home student-overview-grid tala-receipt-page">
        <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="tala-receipt-title">
            <div class="student-card__body">
                <div class="student-overview-card__head">
                    <div class="student-overview-card__title-group">
                        <span class="student-overview-card__icon student-overview-card__icon--success" aria-hidden="true"><x-filament::icon icon="heroicon-o-document-check" /></span>
                        <h2 id="tala-receipt-title">{{ $isCurrent ? 'Application received' : 'Earlier submission' }}</h2>
                    </div>
                    <x-filament::badge :color="$isCurrent ? 'success' : 'gray'" size="sm">{{ $isCurrent ? 'Latest' : 'Earlier' }}</x-filament::badge>
                </div>

                <p class="student-tile-meta tabular-nums">Received {{ $receipt->submitted_at->timezone(config('app.display_timezone'))->format('l, F j, Y · g:i A') }}</p>

                <div class="tala-receipt-reference">
                    <div class="tala-receipt-reference__meta">
                        <span class="tala-receipt-reference-label">Application number</span>
                        <span class="tala-receipt-reference-caption">Keep this for any question to the Registrar.</span>
                    </div>
                    <x-application-reference filament :value="$snapshot['application_reference'] ?? $application->application_reference" />
                </div>

                <dl class="student-overview-facts-strip tala-receipt-facts-strip">
                    <div><dt>Applicant</dt><dd>{{ collect([$snapshot['first_name'] ?? null, $snapshot['middle_name'] ?? null, $snapshot['last_name'] ?? null, $snapshot['extension_name'] ?? null])->filter()->implode(' ') ?: $notRecorded }}</dd></div>
                    <div><dt>Program</dt><dd>{{ $programName }}</dd></div>
                    <div><dt>Student type</dt><dd>{{ \App\Models\AdmissionCycle::studentTypeLabel($snapshot['application_path'] ?? null) ?: $notRecorded }}</dd></div>
                    <div><dt>Term</dt><dd>{{ $snapshot['term']['label'] ?? $notRecorded }}</dd></div>
                </dl>

                @if ($receivedCopies->isNotEmpty())
                    <div class="tala-receipt-copies-section">
                        <div class="student-overview-card__head">
                            <h3 class="tala-receipt-copies-heading">Copies received</h3>
                            <x-filament::badge color="gray" size="sm" class="tabular-nums">{{ $receivedCopies->count() }}</x-filament::badge>
                        </div>
                        <ul class="tala-doc-tiles tala-doc-tiles--grid">
                            @foreach ($receivedCopies as $requirement)
                                <x-document-tile :label="$requirement['label'] ?? 'Requirement'" state="Received" tone="success" :icon="str_contains(strtolower($requirement['label'] ?? ''), 'photo') ? 'heroicon-o-photo' : 'heroicon-o-document-text'" />
                            @endforeach
                        </ul>
                    </div>
                @endif

                <p class="student-tile-meta">This receipt confirms what you submitted. Admission and enrollment clearance are recorded separately by the Registrar.</p>
            </div>

            <div class="student-card__footer tala-receipt-footer">
                <span class="student-tile-meta">{{ $isCurrent ? 'The Registrar reviews your application next.' : 'This is an earlier submission. Follow your latest submission for anything you need to do.' }}</span>
                <div class="tala-receipt-footer__actions">
                    <x-filament::button tag="a" color="gray" outlined target="_blank" :href="route('admissions.application.acknowledgment', ['application' => $application, 'version' => $receipt])" icon="heroicon-o-printer">
                        Print acknowledgment<span class="fi-sr-only"> (opens in a new tab)</span>
                    </x-filament::button>
                    @if ($application->allowsSubmittedEdit() && ! $isClosed)
                        <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Applicant\Pages\Application::getUrl(['application' => $application->id])" icon="heroicon-o-pencil-square">Change my answers</x-filament::button>
                    @endif
                    <x-filament::button tag="a" color="gray" :href="\App\Filament\Applicant\Pages\Dashboard::getUrl(['application' => $application->id])" icon="heroicon-m-arrow-left">Back to application status</x-filament::button>
                </div>
            </div>
        </section>
    </div>
</x-filament-panels::page>
