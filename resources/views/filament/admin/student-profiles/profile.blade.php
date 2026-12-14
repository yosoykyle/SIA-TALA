@php
    $profile = $this->academicProfile;
    $student = $profile['student'];
    $context = $profile['context'];
    $tab = $this->activeRecordTab();
    $name = collect([$student->first_name, $student->middle_name, $student->last_name])->filter()->implode(' ');
    $initials = mb_substr($student->first_name, 0, 1).mb_substr($student->last_name, 0, 1);
    $activationStatus = $this->isRegistrarActor()
        ? \App\Actions\StudentProfiles\StudentAccountActivation::statusLabel($student)
        : null;
    $showPriorRecordGuidance = $this->showPriorRecordGuidance();
    $showMissingIrregularOriginGuidance = $this->showMissingIrregularOriginGuidance();
    $hasSecondaryActions = $this->upsertPriorCreditAction->isVisible()
        || $this->recordCorrectionAction->isVisible()
        || $this->resendActivationAction->isVisible()
        || $this->correctActivationEmailAction->isVisible();
@endphp
<div class="tala-student-profile">
    <x-record-identity :name="$name" :number="$student->student_number" :program="$student->program?->name"
        :initials="$initials" :photo-url="$student->adminPhotoUrl()" heading-level="h1">
        <x-slot:status>
            <x-filament::badge :color="$student->lifecycle_status === \App\Models\StudentProfile::LifecycleActive ? 'success' : 'gray'">{{ \App\Models\StudentProfile::lifecycleStatusLabel($student->lifecycle_status) }} student</x-filament::badge>
        </x-slot:status>
        <x-slot:supporting>
            @if ($activationStatus !== null && \App\Actions\StudentProfiles\StudentAccountActivation::canResendActivation($student))
                <p class="tala-profile-muted">Account status: {{ $activationStatus }}</p>
            @endif
        </x-slot:supporting>
        <x-slot:aside>
            <dl class="tala-identity-facts" aria-label="Student record summary">
                <div>
                    <dt>Standing</dt>
                    <dd>{{ app(\App\Actions\Academics\IrregularStudentReasons::class)->standingBadgeLabel($student) }}</dd>
                </div>
                <div>
                    <dt>Curriculum</dt>
                    <dd>{{ \App\Filament\Resources\StudentProfiles\StudentProfileResource::curriculumAndBatchLabel($student) ?? 'Not assigned' }}</dd>
                </div>
            </dl>
        </x-slot:aside>
        <x-slot:actions>
            @if ($this->recordPriorSubjectsAction->isVisible() && ! $showPriorRecordGuidance)
                {{ $this->recordPriorSubjectsAction }}
            @endif
            @if ($hasSecondaryActions)
                <x-filament::dropdown placement="bottom-end" width="xs">
                    <x-slot name="trigger">
                        <x-filament::button color="gray" size="sm" icon="heroicon-o-chevron-down" icon-position="after">
                            More actions
                        </x-filament::button>
                    </x-slot>
                    <x-filament::dropdown.list>
                        @if ($this->upsertPriorCreditAction->isVisible())
                            <x-filament::dropdown.list.item
                                icon="heroicon-o-plus-circle"
                                wire:click="mountAction('upsertPriorCredit')"
                                x-on:click="close"
                            >
                                Record or edit prior grade
                            </x-filament::dropdown.list.item>
                        @endif
                        @if ($this->recordCorrectionAction->isVisible())
                            <x-filament::dropdown.list.item
                                icon="heroicon-o-pencil-square"
                                wire:click="mountAction('recordCorrection')"
                                x-on:click="close"
                            >
                                Record factual correction
                            </x-filament::dropdown.list.item>
                        @endif
                        @if ($this->resendActivationAction->isVisible())
                            <x-filament::dropdown.list.item
                                icon="heroicon-o-envelope"
                                wire:click="mountAction('resendActivation')"
                                x-on:click="close"
                            >
                                Send / Resend activation email
                            </x-filament::dropdown.list.item>
                        @endif
                        @if ($this->correctActivationEmailAction->isVisible())
                            <x-filament::dropdown.list.item
                                icon="heroicon-o-at-symbol"
                                wire:click="mountAction('correctActivationEmail')"
                                x-on:click="close"
                            >
                                Correct email &amp; resend
                            </x-filament::dropdown.list.item>
                        @endif
                    </x-filament::dropdown.list>
                </x-filament::dropdown>
            @endif
        </x-slot:actions>
    </x-record-identity>
    <x-tala-navigation label="Student record views" stretch>
        @foreach (['overview' => 'Summary', 'academic' => 'Academic record', 'enrollment' => 'Enrollment', 'requirements' => 'Requirements', 'history' => 'History'] as $key => $label)
            <x-filament::tabs.item :active="$tab === $key" :icon="['overview' => 'heroicon-o-document-text', 'academic' => 'heroicon-o-book-open', 'enrollment' => 'heroicon-o-clipboard-document-list', 'requirements' => 'heroicon-o-clipboard-document-check', 'history' => 'heroicon-o-clock'][$key]" wire:click="selectRecordTab('{{ $key }}')" wire:loading.attr="disabled" wire:target="selectRecordTab">{{ $label }}</x-filament::tabs.item>
        @endforeach
    </x-tala-navigation>
    <div class="tala-content-region" wire:loading.attr="aria-busy" wire:target="selectRecordTab">
    <x-content-progress label="Loading student record" wire:loading.delay.short.block wire:target="selectRecordTab" />
    @if ($tab === 'overview')
        @include('filament.admin.student-profiles.prior-record-guidance-alert')
        @if ($profile['handoff'])
            <div class="tala-profile-handoff">
                <p class="tala-profile-muted">Current enrollment · {{ $profile['termLabel'] }}</p>
                <x-workflow-handoff :current-owner="$profile['handoff']['currentOwner']" :current-task="$profile['handoff']['currentTask']" :next-owner="$profile['handoff']['nextOwner']" :next-task="$profile['handoff']['nextTask']" />
            </div>
        @endif
        <div @class(['tala-profile-overview', 'tala-profile-overview--without-enrollment' => ! $context])>
            <x-filament::section icon="heroicon-o-academic-cap" icon-color="primary" compact>
                <x-slot:heading>Current enrollment</x-slot:heading>
                @if ($context)
                    <x-enrollment-context :context="$context" :term-label="$profile['termLabel']" :official="$profile['enrollment']->canonical_outcome === \App\Models\Enrollment::OutcomeOfficiallyEnrolled" />
                    @if ($profile['enrollmentUrl'])
                        <x-slot:footer><x-filament::button tag="a" :href="$profile['enrollmentUrl']" icon="heroicon-o-arrow-top-right-on-square" class="tala-profile-full-action">Open enrollment</x-filament::button></x-slot:footer>
                    @endif
                @else
                    <x-servitech-empty-state illustrated heading="No current enrollment" description="No active term enrollment is recorded for this student yet." heading-tag="h3" />
                    <x-slot:footer><x-filament::button color="gray" outlined wire:click="selectRecordTab('enrollment')" class="tala-profile-full-action">View enrollments</x-filament::button></x-slot:footer>
                @endif
            </x-filament::section>
            <div class="tala-profile-aside">
                <x-filament::section icon="heroicon-o-shield-check" icon-color="primary" compact>
                    <x-slot:heading>Academic guidance</x-slot:heading>
                    <x-slot:description>Academic standing and restrictions.</x-slot:description>
                    @php $irregularOverview = $this->irregularReview; @endphp
                    <div class="tala-profile-summary-block">
                        <p class="tala-profile-summary-block__eyebrow">{{ $profile['effect']['scope_label'] }}</p>
                        <p class="tala-profile-summary-block__title">{{ $profile['guidance'] }}</p>
                        @if ($profile['effect']['needs_attention'])<p class="tala-profile-muted">{{ $profile['effect']['student_reason'] }}</p>@endif
                        @if (! empty($irregularOverview['failure_origins']))
                            <x-irregular-origin-chips :origins="$irregularOverview['failure_origins']" :limit="3" />
                        @elseif (($irregularOverview['has_missing_prior_history'] ?? false) && ! $showPriorRecordGuidance)
                            <p class="tala-profile-muted">Prior academic history from earlier academic years has not been encoded yet.</p>
                        @endif
                        <p class="tala-profile-muted">Payment clearance is separate.</p>
                    </div>
                    <x-slot:footer><x-filament::button color="gray" outlined icon="heroicon-o-book-open" wire:click="selectRecordTab('academic')" class="tala-profile-full-action">View academic record</x-filament::button></x-slot:footer>
                </x-filament::section>
                <x-filament::section icon="heroicon-o-clipboard-document-check" icon-color="primary" compact>
                    <x-slot:heading>Requirements &amp; follow-up</x-slot:heading>
                    <x-slot:description>Documents and office follow-up.</x-slot:description>
                    @php $papers = $this->admissionPapers; @endphp
                    @if ($papers['items'] !== [])
                        <div class="tala-profile-summary-block">
                            <p class="tala-profile-summary-block__title">{{ $papers['followed'] === [] ? 'All admission papers passed' : count($papers['followed']).' admission '.\Illuminate\Support\Str::plural('paper', count($papers['followed'])).' to be followed' }}</p>
                            @if ($papers['followed'] !== [])<p class="tala-profile-muted">{{ implode(', ', $papers['followed']) }}</p>@endif
                            @if ($this->updateAdmissionPapersAction->isVisible())<div>{{ $this->updateAdmissionPapersAction }}</div>@endif
                        </div>
                    @endif
                    <div class="tala-profile-summary-block">
                        <p class="tala-profile-summary-block__title">{{ $profile['holds']->isEmpty() ? 'No active restrictions recorded' : $profile['holds']->count().' active '.\Illuminate\Support\Str::plural('restriction', $profile['holds']->count()) }}</p>
                        <p class="tala-profile-muted">Review the document checklist and any unresolved restrictions.</p>
                    </div>
                    <x-slot:footer><x-filament::button color="gray" outlined icon="heroicon-o-clipboard-document-check" wire:click="selectRecordTab('requirements')" class="tala-profile-full-action">View requirements</x-filament::button></x-slot:footer>
                </x-filament::section>
            </div>
        </div>
    @else
        @include('filament.admin.student-profiles.'.$tab)
    @endif
    </div>
</div>
