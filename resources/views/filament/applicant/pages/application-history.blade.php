<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/tala-student-hub.css').'?v='.filemtime(public_path('css/tala-student-hub.css')) }}">
    @endassets
    @php
        $application = $this->currentApplication();
        $applicationCount = $this->applicationCount();
        $projection = $application ? $this->readinessProjection($application) : null;
        $currentDecision = $application ? $application->decisions->firstWhere('id', $projection['decision_id']) : null;
        $format = fn ($instant): ?string => $instant?->timezone(config('app.display_timezone'))->format('M j, Y, g:i A');
        $activity = $application
            ? collect($application->events)->map(fn ($event): array => ['label' => $this->eventLabel($event->event_type), 'at' => $event->occurred_at, 'note' => null])
                ->merge($application->decisions->where('id', '!=', $currentDecision?->id)->map(fn ($decision): array => [
                    'label' => 'Earlier decision: '.str($decision->decision)->headline().' (replaced)',
                    'at' => $decision->decided_at,
                    'note' => $decision->applicant_explanation,
                ]))
                ->sortByDesc(fn (array $row) => $row['at']?->getTimestamp() ?? 0)
                ->values()
            : collect();
    @endphp

    @if (! $application)
        <x-servitech-empty-state
            illustrated
            heading="No receipts or activity yet"
            description="Once you start and submit an application, your receipts, acknowledgments, and timeline appear here."
        >
            @if ($this->admissionsAreOpen())
                <x-filament::button :href="\App\Filament\Applicant\Pages\Application::getUrl(panel: 'applicant')" tag="a" icon="heroicon-m-pencil-square">
                    Start my application
                </x-filament::button>
            @endif
        </x-servitech-empty-state>
    @else
        @php
            $submissions = $application->submissionVersions->sortByDesc('version')->values();
            $submissionCount = $submissions->count();
        @endphp
        <div class="learner-enrollment student-home student-overview-grid tala-applicant-history">
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="tala-history-details-title">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-folder-open" /></span>
                            <h2 id="tala-history-details-title">Application details</h2>
                        </div>
                        <x-filament::badge :color="$this->homeStatusColor($application)" size="sm">{{ $this->homeStatusLabel($application) }}</x-filament::badge>
                    </div>
                    <dl class="student-overview-facts-strip">
                        <div><dt>Application number</dt><dd class="tabular-nums">{{ $application->application_reference ?? 'Assigned after submission' }}</dd></div>
                        <div><dt>Admission cycle</dt><dd>{{ $application->admissionCycle?->label ?? 'Unavailable' }}</dd></div>
                        <div><dt>Applications close</dt><dd class="tabular-nums">{{ $format($application->admissionCycle?->closes_at) ?? 'Unavailable' }}</dd></div>
                        <div><dt>Submitted</dt><dd class="tabular-nums">{{ $application->currentSubmissionVersion?->submitted_at ? $format($application->currentSubmissionVersion->submitted_at) : 'Not submitted' }}</dd></div>
                    </dl>
                </div>
            </section>

            @if ($submissions->isNotEmpty())
                <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone" aria-labelledby="tala-history-receipts-title">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-document-text" /></span>
                                <h2 id="tala-history-receipts-title">Receipts and acknowledgments</h2>
                            </div>
                        </div>
                        <p class="student-tile-meta">View the receipt or print the acknowledgment for each submission.</p>
                        <ul class="tala-doc-tiles">
                            @foreach ($submissions as $submissionVersion)
                                @php
                                    $isCurrentVersion = $application->current_submission_version_id === $submissionVersion->id;
                                    $submittedAtText = $format($submissionVersion->submitted_at);
                                    $submissionLabel = match (true) {
                                        $isCurrentVersion => 'Latest submission',
                                        $submissionCount > 1 && $submissionVersion->version === 1 => 'Original submission',
                                        default => 'Earlier submission',
                                    };
                                @endphp
                                <x-document-tile
                                    :label="$submissionLabel"
                                    :state="$submittedAtText ? 'Submitted '.$submittedAtText : 'Submitted'"
                                    :tone="$isCurrentVersion ? 'success' : 'neutral'"
                                    icon="heroicon-o-document-text"
                                    class="tala-doc-tile--tabular"
                                >
                                    <x-filament::button :href="\App\Filament\Applicant\Pages\SubmissionReceipt::getUrl(['application' => $application->id, 'version' => $submissionVersion->id])" tag="a" size="sm" color="gray" outlined icon="heroicon-m-document-text">View receipt</x-filament::button>
                                    <x-filament::button :href="route('admissions.application.acknowledgment', ['application' => $application, 'version' => $submissionVersion])" tag="a" target="_blank" size="sm" color="gray" outlined icon="heroicon-m-printer">Print acknowledgment<span class="fi-sr-only"> for submission{{ $submittedAtText ? ' on '.$submittedAtText : '' }} (opens in a new tab)</span></x-filament::button>
                                </x-document-tile>
                            @endforeach
                        </ul>
                    </div>
                </section>
            @endif

            {{-- Shared record timeline (x-record-history), the same history pattern staff and Student pages use. --}}
            <x-record-history
                class="tala-task-surface student-overview-card--full"
                heading="Activity"
                heading-tag="h2"
                description="Everything that has happened on this application."
                :has-entries="$activity->isNotEmpty()"
            >
                @foreach ($activity as $row)
                    <x-record-history-item :heading="$row['label']" :date="$row['at']" icon="heroicon-o-clock" heading-tag="h3">
                        @if (filled($row['note']))<p>{{ $row['note'] }}</p>@endif
                    </x-record-history-item>
                @endforeach
                <x-slot:empty>Nothing has happened on this application yet. Activity appears here after you submit.</x-slot:empty>
            </x-record-history>

            @if ($applicationCount > 1)
                <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone tala-applicant-history__applications" aria-labelledby="tala-history-applications-title">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-rectangle-stack" /></span>
                                <h2 id="tala-history-applications-title">All your applications</h2>
                            </div>
                        </div>
                    </div>
                    {{ $this->table }}
                </section>
            @endif
        </div>
    @endif
</x-filament-panels::page>
