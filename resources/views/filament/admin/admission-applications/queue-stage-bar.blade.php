@php
    $queues = app(\App\Queries\Admissions\AdmissionQueueCounts::class);
    $studentType = $this->tableFilters['application_path']['value'] ?? null;
    $studentType = filled($studentType) ? (string) $studentType : null;
    $activeTab = $this->activeTab ?? \App\Queries\Admissions\AdmissionQueueCounts::NeedsReview;

    $stages = [
        [
            'key' => \App\Queries\Admissions\AdmissionQueueCounts::NeedsReview,
            'label' => 'Needs review',
            'icon' => 'heroicon-o-document-magnifying-glass',
            'summary' => 'Review submitted applications',
            'count' => $queues->count(\App\Queries\Admissions\AdmissionQueueCounts::NeedsReview, $studentType),
            'attention' => true,
            'color' => 'warning',
            'matches' => [\App\Queries\Admissions\AdmissionQueueCounts::NeedsReview],
        ],
        [
            'key' => \App\Queries\Admissions\AdmissionQueueCounts::WaitingForApplicant,
            'label' => 'Waiting for applicant',
            'icon' => 'heroicon-o-clock',
            'summary' => 'Corrections sent; applicant acts next',
            'count' => $queues->count(\App\Queries\Admissions\AdmissionQueueCounts::WaitingForApplicant, $studentType),
            'attention' => false,
            'color' => 'gray',
            'matches' => [\App\Queries\Admissions\AdmissionQueueCounts::WaitingForApplicant],
        ],
        [
            'key' => \App\Queries\Admissions\AdmissionQueueCounts::RegistrarClearance,
            'label' => 'Registrar clearance',
            'icon' => 'heroicon-o-clipboard-document-check',
            'summary' => 'Verify original papers on site',
            'count' => $queues->count(\App\Queries\Admissions\AdmissionQueueCounts::RegistrarClearance, $studentType),
            'attention' => true,
            'color' => 'warning',
            'matches' => [\App\Queries\Admissions\AdmissionQueueCounts::RegistrarClearance],
        ],
        [
            'key' => \App\Queries\Admissions\AdmissionQueueCounts::ReadyForEnrollment,
            'label' => 'Ready for enrollment',
            'icon' => 'heroicon-o-check-badge',
            'summary' => 'Cleared to start enrollment',
            'count' => $queues->count(\App\Queries\Admissions\AdmissionQueueCounts::ReadyForEnrollment, $studentType),
            'attention' => false,
            'color' => 'success',
            'matches' => [\App\Queries\Admissions\AdmissionQueueCounts::ReadyForEnrollment],
        ],
        [
            'key' => \App\Queries\Admissions\AdmissionQueueCounts::ClosedArchive,
            'label' => 'Closed & expired',
            'icon' => 'heroicon-o-archive-box',
            'summary' => 'Expired, rejected, or closed',
            'count' => $queues->count(\App\Queries\Admissions\AdmissionQueueCounts::ClosedArchive, $studentType),
            'attention' => false,
            'color' => 'gray',
            'matches' => [
                \App\Queries\Admissions\AdmissionQueueCounts::ClosedArchive,
                \App\Queries\Admissions\AdmissionQueueCounts::Expired,
                \App\Queries\Admissions\AdmissionQueueCounts::Closed,
            ],
        ],
    ];
@endphp
<nav class="tala-stage-bar tala-stage-bar--five" aria-label="Admission queues">
    <ol class="tala-stage-bar__list">
        @foreach ($stages as $stage)
            @php
                $isViewing = in_array($activeTab, $stage['matches'], true);
                $hasWork = $stage['count'] > 0;
                $badgeColor = $hasWork ? $stage['color'] : 'gray';
                $href = \App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications::getUrl(['tab' => $stage['key']]);
            @endphp
            <li class="tala-stage-bar__item" wire:key="admission-stage-{{ $stage['key'] }}">
                <a
                    href="{{ $href }}"
                    wire:click.prevent="$set('activeTab', '{{ $stage['key'] }}')"
                    @if ($isViewing) aria-current="page" @endif
                    @class([
                        'tala-stage-bar__step',
                        'is-active is-viewing' => $isViewing,
                        'is-attention' => ! $isViewing && $hasWork && $stage['attention'],
                        'is-done' => ! $isViewing && $hasWork && $stage['color'] === 'success',
                        'is-pending' => ! $isViewing && ! $hasWork,
                    ])
                >
                    <span class="tala-stage-bar__top">
                        <span class="tala-stage-bar__title">
                            <x-filament::icon :icon="$stage['icon']" aria-hidden="true" />
                            <span>{{ $stage['label'] }}</span>
                        </span>
                        <x-filament::badge :color="$badgeColor" size="sm">{{ $stage['count'] }}</x-filament::badge>
                    </span>
                    <span class="tala-stage-bar__summary">{{ $stage['summary'] }}</span>
                </a>
            </li>
        @endforeach
    </ol>
</nav>
