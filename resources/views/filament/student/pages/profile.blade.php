<x-filament-panels::page>
    @assets
        <link rel="stylesheet" href="{{ asset('css/tala-enrollment.css').'?v='.filemtime(public_path('css/tala-enrollment.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/tala-student-hub.css').'?v='.filemtime(public_path('css/tala-student-hub.css')) }}">
    @endassets
    @php
        [$identitySection, $studies, $contact, $school] = $this->profileSections;
        $identity = collect($identitySection['items'])->pluck('value', 'label');
        $studyFacts = collect($studies['items'])->pluck('value', 'label');
        $contactFacts = collect($contact['items'])->reject(fn ($item) => in_array($item['value'], ['Unavailable', 'Not recorded'], true));
        $contactByLabel = collect($contact['items'])->pluck('value', 'label');
        $schoolFacts = collect($school['items'])->pluck('value', 'label');
        $status = $schoolFacts['Student status'];
        $authUser = auth()->user();
        $studentProfile = $authUser?->studentProfile;
        $hasPhoto = filled($authUser?->avatar_path);
        $identityInitials = $studentProfile
            ? str($studentProfile->first_name)->substr(0, 1).str($studentProfile->last_name)->substr(0, 1)
            : null;
        $identityPhotoUrl = $hasPhoto ? $authUser?->getFilamentAvatarUrl() : null;
        $showLifecycleFooter = $lifecycleChanges instanceof \Illuminate\Pagination\LengthAwarePaginator
            && $lifecycleChanges->total() > $lifecycleChanges->perPage();

        $studiesMeta = $this->studiesPanel;
        $recordMeta = $this->recordPanel;
        $formatUnits = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $studiesHeadline = $studiesMeta['year_level']
            ?? ($studiesMeta['conferred_degree'] ?: ($studyFacts['Program'] !== 'Not recorded' ? $studyFacts['Program'] : null));
        $subjectCount = (int) ($studiesMeta['subject_count'] ?? 0);
        $unitCount = (float) ($studiesMeta['unit_count'] ?? 0.0);
        $curriculumCompleted = (float) ($studiesMeta['curriculum_completed_units'] ?? 0.0);
        $curriculumTotal = (float) ($studiesMeta['curriculum_total_units'] ?? 0.0);
        $curriculumPercent = (int) ($studiesMeta['curriculum_percent'] ?? 0);
        $priorCreditsCount = (int) ($recordMeta['prior_credits_count'] ?? 0);
        $priorCreditsUnits = (float) ($recordMeta['prior_credits_units'] ?? 0.0);
    @endphp

    <div class="student-information student-profile-page">
        <x-tala-navigation label="Profile sections" stretch class="student-workspace-nav">
            <x-filament::tabs.item
                tag="a"
                wire:navigate
                :href="\App\Filament\Student\Pages\Profile::getUrl(panel: 'student')"
                :active="true"
                icon="heroicon-o-identification"
            >
                Student profile
            </x-filament::tabs.item>
            <x-filament::tabs.item
                tag="a"
                :href="\App\Filament\Pages\Auth\AccountSecurity::getUrl(panel: 'student')"
                :active="false"
                icon="heroicon-o-shield-check"
            >
                Account &amp; security
            </x-filament::tabs.item>
        </x-tala-navigation>

        @include('filament.components.student-identity', [
            'identityName' => $identity['Name'],
            'identityProgram' => $studyFacts['Program'],
            'identityNumber' => $identity['Student number'],
            'identityInitials' => $identityInitials,
            'identityPhotoUrl' => $identityPhotoUrl,
            'identityPhotoAction' => $this->changePhotoAction,
            'identitySecondaryAction' => $hasPhoto ? $this->removePhotoAction : null,
            'identityStatus' => $status,
            'identityShowNumberLabel' => true,
        ])

        <div class="student-profile-columns">
            <section class="student-profile-card tala-task-surface student-card--two-tone" aria-labelledby="student-profile-studies">
                <div class="student-card__body">
                    <div class="student-profile-card__header">
                        <h2 class="student-profile-card__title" id="student-profile-studies">
                            <span class="student-profile-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-academic-cap" />
                            </span>
                            <span>Your studies</span>
                        </h2>
                        <x-filament::badge :color="$studiesMeta['status_color'] ?? 'gray'" size="sm">
                            {{ $studiesMeta['status_label'] ?? 'Not yet enrolled' }}
                        </x-filament::badge>
                    </div>

                    @if (filled($studiesHeadline))
                        <div class="student-profile-studies-hero">
                            <p class="student-profile-studies-level">
                                @if ($studiesMeta['year_level'])
                                    <span class="sr-only">Year level: </span>
                                @endif
                                {{ $studiesHeadline }}
                            </p>
                            @if ($studiesMeta['is_provisional_level'] ?? false)
                                <span class="student-profile-studies-section-pill">Provisional</span>
                            @endif
                            @if (filled($studiesMeta['section_label'] ?? null))
                                <span class="student-profile-studies-section-pill">{{ $studiesMeta['section_label'] }}</span>
                            @endif
                        </div>
                    @endif

                    @if (filled($studiesMeta['term_label'] ?? null) || filled($studiesMeta['academic_year_label'] ?? null) || $subjectCount > 0)
                        <dl class="student-profile-inset-grid" aria-label="Current term study details">
                            @if (filled($studiesMeta['term_label'] ?? null))
                                <div>
                                    <dt>Term</dt>
                                    <dd>{{ $studiesMeta['term_label'] }}</dd>
                                </div>
                            @endif
                            @if (filled($studiesMeta['academic_year_label'] ?? null))
                                <div>
                                    <dt>School year</dt>
                                    <dd>{{ $studiesMeta['academic_year_label'] }}</dd>
                                </div>
                            @endif
                            @if ($subjectCount > 0)
                                <div>
                                    <dt>{{ ($studiesMeta['load_is_official'] ?? false) ? 'Registered load' : 'Proposed load' }}</dt>
                                    <dd>{{ $subjectCount }} {{ $subjectCount === 1 ? 'subject' : 'subjects' }} · {{ $formatUnits($unitCount) }} {{ $unitCount === 1.0 ? 'unit' : 'units' }}</dd>
                                </div>
                            @endif
                        </dl>
                    @endif

                    @if ($curriculumTotal > 0)
                        <div class="student-profile-progress">
                            <div class="student-profile-progress__meta">
                                <span>Curriculum progress</span>
                                <strong>{{ $formatUnits($curriculumCompleted) }} / {{ $formatUnits($curriculumTotal) }} units ({{ $curriculumPercent }}%)</strong>
                            </div>
                            <div
                                class="student-profile-progress__track"
                                role="progressbar"
                                aria-label="Curriculum progress"
                                aria-valuenow="{{ $curriculumPercent }}"
                                aria-valuemin="0"
                                aria-valuemax="100"
                            >
                                <span class="student-profile-progress__fill" style="inline-size: {{ $curriculumPercent }}%"></span>
                            </div>
                        </div>
                    @endif

                    <p class="student-profile-studies-note">{{ $studies['description'] }}</p>
                </div>

                @if (filled($studiesMeta['cta_type'] ?? null))
                    <div class="student-card__footer">
                        @if ($studiesMeta['cta_type'] === 'cor')
                            <x-filament::button tag="a" color="primary" :href="\App\Filament\Student\Pages\CorView::getUrl(panel: 'student')" icon="heroicon-o-document-check">View Certificate (COR)</x-filament::button>
                            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(['view' => 'plan'], panel: 'student')">View study plan</x-filament::button>
                        @elseif ($studiesMeta['cta_type'] === 'enrollment')
                            <x-filament::button tag="a" color="primary" :href="\App\Filament\Student\Pages\Enrollment::getUrl(panel: 'student')" icon="heroicon-m-arrow-right" icon-position="after">View enrollment</x-filament::button>
                        @elseif ($studiesMeta['cta_type'] === 'plan')
                            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(['view' => 'plan'], panel: 'student')" icon="heroicon-o-map">View study plan</x-filament::button>
                        @endif
                    </div>
                @endif
            </section>

            <section class="student-profile-card tala-task-surface student-card--two-tone" aria-labelledby="student-profile-school">
                <div class="student-card__body">
                    <div class="student-profile-card__header">
                        <h2 class="student-profile-card__title" id="student-profile-school">
                            <span class="student-profile-card__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-document-text" />
                            </span>
                            <span>School record</span>
                        </h2>
                        <x-filament::badge :color="$recordMeta['student_type_color'] ?? 'gray'" size="sm">
                            {{ $recordMeta['student_type_label'] ?? 'Regular' }}
                        </x-filament::badge>
                    </div>

                    <dl class="student-profile-record-list">
                        @foreach ($schoolFacts->except('Student status') as $label => $value)
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd>{{ $value }}</dd>
                            </div>
                        @endforeach
                        @if ($priorCreditsCount > 0)
                            <div>
                                <dt>Prior credits</dt>
                                <dd>{{ $priorCreditsCount }} {{ $priorCreditsCount === 1 ? 'subject' : 'subjects' }} ({{ $formatUnits($priorCreditsUnits) }} {{ $priorCreditsUnits === 1.0 ? 'unit' : 'units' }})</dd>
                            </div>
                        @endif
                    </dl>
                </div>
            </section>
        </div>

        <section class="student-profile-card student-profile-contact-card tala-task-surface student-card--two-tone" aria-labelledby="student-profile-contact">
            <div class="student-card__body">
                <div class="student-profile-card__header">
                    <h2 class="student-profile-card__title" id="student-profile-contact">
                        <span class="student-profile-card__icon" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-envelope" />
                        </span>
                        <span>Contact details</span>
                    </h2>
                    <x-filament::badge color="gray" size="sm">Registrar-managed</x-filament::badge>
                </div>

                @if ($contactFacts->isNotEmpty())
                    <dl class="student-profile-contact-grid">
                        <div class="student-profile-contact-tile">
                            <span class="student-profile-contact-tile__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-envelope" />
                            </span>
                            <div class="student-profile-contact-tile__content">
                                <dt>Email</dt>
                                <dd @class(['is-email', 'is-muted' => in_array($contactByLabel['Email'] ?? 'Not recorded', ['Unavailable', 'Not recorded'], true)])>
                                    {{ $contactByLabel['Email'] ?? 'Not recorded' }}
                                </dd>
                            </div>
                        </div>

                        <div class="student-profile-contact-tile">
                            <span class="student-profile-contact-tile__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-phone" />
                            </span>
                            <div class="student-profile-contact-tile__content">
                                <dt>Phone</dt>
                                <dd @class(['is-muted' => in_array($contactByLabel['Phone'] ?? 'Not recorded', ['Unavailable', 'Not recorded'], true)])>
                                    {{ $contactByLabel['Phone'] ?? 'Not recorded' }}
                                </dd>
                            </div>
                        </div>

                        <div class="student-profile-contact-tile">
                            <span class="student-profile-contact-tile__icon" aria-hidden="true">
                                <x-filament::icon icon="heroicon-o-map-pin" />
                            </span>
                            <div class="student-profile-contact-tile__content">
                                <dt>Address</dt>
                                <dd @class(['is-muted' => in_array($contactByLabel['Address'] ?? 'Not recorded', ['Unavailable', 'Not recorded'], true)])>
                                    {{ $contactByLabel['Address'] ?? 'Not recorded' }}
                                </dd>
                            </div>
                        </div>
                    </dl>
                @else
                    <p class="student-profile-studies-note">No contact details are recorded.</p>
                @endif
            </div>
            <div class="student-card__footer">
                <p class="student-profile-card__footer-note">For corrections, contact the Registrar.</p>
            </div>
        </section>

        @if ($lifecycleChanges->isNotEmpty() || $changeUnavailable)
            <x-record-history id="school-record-changes" class="student-profile-lifecycle-changes" heading="School record changes" heading-tag="h2" description="Applied changes to your school record. Contact the Registrar about corrections." :paginator="$lifecycleChanges" :has-entries="$lifecycleChanges->isNotEmpty()" label="changes" :show-count="$showLifecycleFooter">
                @if ($changeUnavailable)<li class="student-school-change-unavailable" role="status">This change is unavailable. Your own applied changes are shown below.</li>@endif
                @foreach ($lifecycleChanges as $change)
                    <x-record-history-item :heading="$change->studentLabel()" heading-tag="h3" icon="heroicon-o-arrow-path" :id="'school-change-'.$change->id" :class="$this->change === $change->id ? 'student-school-change-target' : ''" :wire:key="'school-change-'.$change->id">
                        <p>{{ collect([$change->term?->label, $change->term?->academicYear?->label])->filter()->implode(' · ') }}</p>
                        <p>Effective <time datetime="{{ $change->effective_on?->toDateString() }}">{{ $change->effective_on?->format('M j, Y') }}</time></p>
                    </x-record-history-item>
                @endforeach
                <x-slot:empty>@if ($changeUnavailable)This change is unavailable. @endif No applied changes. School record changes appear here after the Registrar applies them.</x-slot:empty>
            </x-record-history>
        @endif

        @if ($correctionHistory !== [])
            <section class="student-profile-card tala-task-surface" aria-labelledby="student-profile-corrections">
                <h2 class="sr-only" id="student-profile-corrections">Recorded corrections</h2>
                <x-supporting-details
                    prominent
                    icon="heroicon-o-clipboard-document-list"
                    summary="Recorded corrections"
                    description="Applied updates to your student profile."
                    :badge="count($correctionHistory).' '.\Illuminate\Support\Str::plural('entry', count($correctionHistory))"
                >
                    <ol class="student-profile-corrections-list divide-y divide-[var(--tala-edge)]">
                        @foreach ($correctionHistory as $event)
                            <li><strong>{{ $event['event'] }}</strong><p>{{ $event['effective_at'] }} · {{ $event['reason'] }}</p></li>
                        @endforeach
                    </ol>
                </x-supporting-details>
            </section>
        @endif
    </div>
</x-filament-panels::page>
