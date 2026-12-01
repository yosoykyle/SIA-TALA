<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/tala-student-hub.css').'?v='.filemtime(public_path('css/tala-student-hub.css')) }}">
    @endassets
    @include('filament-actions::components.modals')
    @php
        $application = $this->currentApplication();
        $stages = $this->journeyStages($application);
        $stepNumber = $this->journeyStepNumber($stages);
        $prompt = $this->nextPrompt($application);
        $visual = $this->statusVisual($application);
        $identity = $this->applicantIdentity($application);
        $profile = $this->applicantProfileFacts($application);
        $documents = $this->documentTiles($application);
        $leaves = $this->dateLeaves($application);
        $checklist = $this->requirementChecklist($application);
        $announcements = $this->schoolAnnouncements();
        $support = $this->supportContact($application);
        $failedNotification = $this->failedNotification();
        $activeCorrection = $application?->correctionRequests->where('state', \App\Models\ApplicationCorrectionRequest::StateActive)->sortByDesc('sequence')->first();
        $projection = $application ? $this->readinessProjection($application) : null;
        $currentDecision = $application ? $application->decisions->firstWhere('id', $projection['decision_id']) : null;
        $stageIcons = ['heroicon-o-document-text', 'heroicon-o-paper-clip', 'heroicon-o-magnifying-glass', 'heroicon-o-check-badge', 'heroicon-o-academic-cap'];
        $steps = collect($stages)->map(fn (array $stage, int $index): array => [...$stage, 'icon' => $stageIcons[$index]])->all();
        $tz = config('app.display_timezone');
        $officialReferences = $this->officialReferences();
        $showEmptyJourneyCards = $application instanceof \App\Models\AdmissionApplication || $this->admissionsAreOpen();
        $historyUrl = \App\Filament\Applicant\Pages\ApplicationHistory::getUrl(
            $this->sourceApplicationId !== null ? ['application' => $this->sourceApplicationId] : [],
            panel: 'applicant',
        );
    @endphp

    <div class="learner-enrollment student-home student-review-home tala-status">
        @if ($failedNotification)
            <x-filament::callout color="warning" icon="heroicon-o-envelope" role="status">
                <x-slot name="heading">Admissions email could not be delivered</x-slot>
                <x-slot name="description">
                    <p>The latest admissions email could not be delivered. This page is always current.</p>
                </x-slot>
                <x-slot name="controls">
                    {{ $this->resendFailedNotificationAction }}
                </x-slot>
            </x-filament::callout>
        @endif

        {{-- Student Overview pattern (#94): full-width identity hero, then a full-width two-tone lead task card. --}}
        <div class="student-overview-hero">
            <x-record-identity
                :name="$identity['name']"
                :number="$application?->application_reference"
                number-label="Application number"
                :program="$identity['program']"
                :initials="$identity['initials']"
                :photo-url="$identity['photoUrl']"
                role="group"
                aria-label="Applicant identity"
            >
                <x-slot:status>
                    <x-filament::badge :color="$application ? $this->homeStatusColor($application) : 'gray'" size="sm"><span class="sr-only">Application status: </span>{{ $application ? $this->homeStatusLabel($application) : 'Not started' }}</x-filament::badge>
                </x-slot:status>
                <x-slot:supporting>
                    <div class="student-overview-hero__pills" aria-label="Applicant details">
                        @if ($application)
                            @if (filled($application->application_path))
                                <span class="student-overview-pill student-overview-pill--brand">
                                    <x-filament::icon :icon="\App\Models\AdmissionCycle::studentTypeIcon($application->application_path)" aria-hidden="true" />
                                    <span>{{ \App\Models\AdmissionCycle::studentTypeLabel($application->application_path) }}</span>
                                </span>
                            @endif
                            @if (filled($profile['qualification']))
                                <span class="student-overview-pill"><x-filament::icon icon="heroicon-o-academic-cap" aria-hidden="true" /><span>{{ $profile['qualification'] }}</span></span>
                            @endif
                            @if (filled($identity['term']))
                                <span class="student-overview-pill"><x-filament::icon icon="heroicon-o-calendar-days" aria-hidden="true" /><span>{{ $identity['term'] }}</span></span>
                            @endif
                            @if ($profile['isMinor'])
                                <span class="student-overview-pill tala-status-pill--attention"><x-filament::icon icon="heroicon-o-user-group" aria-hidden="true" /><span>Under 18 · Parent or guardian: {{ $profile['guardian'] ?? 'not added yet' }}</span></span>
                            @endif
                            @if (filled($profile['priorCollege']))
                                <span class="student-overview-pill"><x-filament::icon icon="heroicon-o-building-library" aria-hidden="true" /><span>Previous college: {{ $profile['priorCollege'] }}</span></span>
                            @endif
                        @else
                            <span class="student-overview-pill"><x-filament::icon icon="heroicon-o-document-plus" aria-hidden="true" /><span>No application yet</span></span>
                        @endif
                    </div>
                </x-slot:supporting>
            </x-record-identity>
        </div>

        @php
            $registrarNote = match (true) {
                $activeCorrection !== null => ['label' => 'The Registrar says', 'text' => $activeCorrection->applicant_instruction],
                ($projection['clearance_result'] ?? null) === 'ActionNeeded' => ['label' => 'The Registrar says', 'text' => collect($projection['blockers'])->firstWhere('source', 'Registrar enrollment clearance')['recovery'] ?? null],
                filled($currentDecision?->applicant_explanation) && $visual['tone'] !== 'danger' => ['label' => 'Admission decision remarks', 'text' => $currentDecision->applicant_explanation],
                default => null,
            };
        @endphp
        <x-servitech-task-state
            class="servitech-task-state--lead student-overview-card--full"
            :heading="$prompt['title']"
            :description="$prompt['body']"
            :icon="$visual['icon']"
            :attention="$visual['tone'] === 'warning'"
            :blocked="$visual['tone'] === 'danger'"
            :success="$visual['tone'] === 'success'"
            eyebrow=""
            :badge="$prompt['badge']"
            :badge-color="$prompt['badgeColor']"
            :note-label="$registrarNote && filled($registrarNote['text']) ? $registrarNote['label'] : null"
            :note="$registrarNote && filled($registrarNote['text']) ? $registrarNote['text'] : null"
        >
            @if ($activeCorrection?->due_at)
                <p class="student-tile-meta tabular-nums">Due {{ $activeCorrection->due_at->timezone($tz)->format('l, M j, Y · g:i A') }}{{ $activeCorrection->isOverdue() ? ' · the date has passed, but you can still send it' : '' }}</p>
            @endif
            @if ($prompt['action'])
                <x-slot:footer>
                    <x-filament::button tag="a" :href="$prompt['action']['url']" :color="$prompt['open'] ? 'primary' : 'gray'" :outlined="! $prompt['open']" icon="heroicon-m-arrow-right" icon-position="after">
                        {{ $prompt['action']['label'] }}
                    </x-filament::button>
                </x-slot:footer>
            @endif
        </x-servitech-task-state>

        @if ($showEmptyJourneyCards)
            {{-- Shared two-tone card + shared progress steps. --}}
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone tala-status-card" aria-labelledby="tala-steps-title">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-map" /></span>
                            <h2 id="tala-steps-title">Your steps</h2>
                        </div>
                        <x-filament::badge color="gray" size="sm" class="tabular-nums">Step {{ $stepNumber }} of {{ count($stages) }}</x-filament::badge>
                    </div>
                    <x-progress-steps :steps="$steps" label="Application journey" />
                </div>
            </section>

            <div class="student-overview-bento-row">
                <section class="student-overview-card tala-task-surface student-card--two-tone tala-status-card" aria-labelledby="tala-docs-title">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-paper-clip" /></span>
                                <h2 id="tala-docs-title">Documents</h2>
                            </div>
                            @if ($documents !== [])<x-filament::badge color="gray" size="sm" class="tabular-nums">{{ collect($documents)->where('tone', 'success')->count() }} of {{ count($documents) }} done</x-filament::badge>@endif
                        </div>
                        @if (! $application)
                            <p class="student-tile-meta">Your required documents appear here once you start.</p>
                        @elseif ($documents === [])
                            <p class="student-tile-meta">No documents are needed for this application.</p>
                        @else
                            <ul class="tala-doc-tiles">
                                @foreach ($documents as $doc)
                                    <x-document-tile
                                        :label="$doc['label']"
                                        :state="$doc['state']"
                                        :tone="$doc['tone']"
                                        :note="$doc['note']"
                                        :in-person="$doc['onsite']"
                                        :icon="str_contains(strtolower($doc['label']), 'photo') ? 'heroicon-o-photo' : 'heroicon-o-document-text'"
                                    >
                                        @if ($doc['evidence'] && \App\Support\AdmissionEvidenceViewer::canView($doc['evidence']))
                                            {{ ($this->viewEvidenceAction)(['evidence' => $doc['evidence']->id]) }}
                                        @endif
                                    </x-document-tile>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    @if ($application && $checklist['url'])
                        <div class="student-card__footer">
                            <x-filament::link :href="$checklist['url']" icon="heroicon-m-arrow-right" icon-position="after">{{ $checklist['linkLabel'] }}</x-filament::link>
                        </div>
                    @endif
                </section>

                <section class="student-overview-card tala-task-surface student-card--two-tone tala-status-card" aria-labelledby="tala-dates-title">
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-calendar-days" /></span>
                                <h2 id="tala-dates-title">Important dates</h2>
                            </div>
                        </div>
                        @if ($leaves === [])
                            <p class="student-tile-meta">Dates appear here once you start an application for an open admission period.</p>
                        @else
                            <ul class="tala-leaves">
                                @foreach ($leaves as $leaf)
                                    @php $local = $leaf['at']->timezone($tz); @endphp
                                    <li @class(['tala-leaves__item', 'tala-leaves__item--past' => $leaf['past'], 'tala-leaves__item--next' => $loop->first && ! $leaf['past']])>
                                        {{-- Shared calendar leaf from the public academic calendar, compact size. --}}
                                        <x-public-date-leaf :date="$local" month-format="M" class="calendar-leaf--compact" />
                                        <span class="tala-leaves__text">
                                            <span class="tala-leaves__label">{{ $leaf['label'] }}</span>
                                            <span class="tala-leaves__when tabular-nums">{{ $local->format('l, M j, Y · g:i A') }}@if ($leaf['past']) · passed @endif</span>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <div class="student-card__footer"><span class="student-tile-meta">All times are Philippine time.</span></div>
                </section>
            </div>
        @endif

        @if ($announcements->isNotEmpty())
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone tala-status-card" aria-labelledby="tala-news-title">
                <div class="student-card__body">
                    <div class="student-overview-card__head">
                        <div class="student-overview-card__title-group">
                            <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-megaphone" /></span>
                            <h2 id="tala-news-title">Announcements</h2>
                        </div>
                    </div>
                    <div class="tala-announcements">
                        @foreach ($announcements as $notice)
                            <article class="tala-announcement">
                                <h3 class="tala-announcement__title">{{ $notice->title }}</h3>
                                @if ($notice->published_at)<p class="tala-announcement__date tabular-nums">Posted {{ $notice->postedAt()->timezone($tz)->format('M j, Y') }}</p>@endif
                                <p class="tala-announcement__message">{{ str($notice->message)->limit(180) }}</p>
                                @if ($notice->link_url && $notice->link_label)<x-filament::link :href="$notice->link_url">{{ $notice->link_label }}</x-filament::link>@endif
                            </article>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        @if ($support || $application?->current_submission_version_id || $this->canWithdraw())
            <section class="student-overview-card student-overview-card--full tala-task-surface student-card--two-tone tala-status-card" @if ($support) aria-labelledby="tala-help-title" @else aria-label="More about your application" @endif>
                @if ($support)
                    <div class="student-card__body">
                        <div class="student-overview-card__head">
                            <div class="student-overview-card__title-group">
                                <span class="student-overview-card__icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-lifebuoy" /></span>
                                <h2 id="tala-help-title">Need help?</h2>
                            </div>
                            <x-filament::button color="gray" size="sm" icon="heroicon-m-chat-bubble-left-right" x-on:click="$dispatch('open-modal', { id: 'applicant-support-contact' })">Contact support</x-filament::button>
                        </div>
                        <p class="student-tile-meta">Questions about your application? Admissions support can help.</p>
                    </div>
                @endif
                @if ($application?->current_submission_version_id || $this->canWithdraw())
                    <div class="student-card__footer">
                        @if ($application?->current_submission_version_id)
                            <x-filament::link :href="$historyUrl" icon="heroicon-o-clock">Receipts and activity</x-filament::link>
                        @endif
                        @if ($this->canWithdraw())
                            {{ $this->withdrawApplicationAction }}
                        @endif
                    </div>
                @endif
            </section>
        @endif
    </div>

    <x-filament::modal id="applicant-support-contact" width="lg" icon="heroicon-o-lifebuoy" icon-color="primary">
        <x-slot name="heading">Contact admissions support</x-slot>

        @if ($support && preg_match('/[\pL\pN]/u', $support['text']))
            @if ($support['href'] === route('home', ['modal' => 'support']))
                <p>Admissions support for your application: <strong>{{ $support['text'] }}</strong></p>
            @else
                <p>Admissions support for your application: <x-filament::link :href="$support['href']">{{ $support['text'] }}</x-filament::link></p>
            @endif
        @endif
        <p>You can also reach Servitech through its public channels.</p>

        <div class="tala-support-modal__actions">
            @if ($officialReferences['support'])
                <x-filament::button :href="$officialReferences['support']" target="_blank" tag="a" color="gray" icon="heroicon-o-chat-bubble-left-right">
                    Open Servitech Facebook
                </x-filament::button>
            @endif
            <x-filament::button :href="$officialReferences['support_phone_uri']" tag="a" color="gray" icon="heroicon-o-phone">
                Call {{ $officialReferences['support_phone'] }}
            </x-filament::button>
        </div>

        <x-slot:footer>
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'applicant-support-contact' })">Close</x-filament::button>
        </x-slot:footer>
    </x-filament::modal>
</x-filament-panels::page>
