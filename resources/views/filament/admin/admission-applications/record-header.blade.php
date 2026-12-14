@assets
    @vite('resources/css/tala-enrollment.css')
@endassets
@php
    $legalName = collect([
        $application->first_name,
        $application->middle_name,
        $application->last_name,
        $application->extension_name,
    ])->filter()->implode(' ') ?: 'Applicant';
    $initials = strtoupper(
        mb_substr((string) ($application->first_name ?? ''), 0, 1)
        .mb_substr((string) ($application->last_name ?? ''), 0, 1)
    ) ?: 'AP';
    $programLine = collect([
        $application->program?->name,
        $application->application_path ? \App\Models\AdmissionCycle::studentTypeLabel((string) $application->application_path) : null,
    ])->filter()->implode(' · ');
    $termLabel = $application->term instanceof \App\Models\Term
        ? \App\Filament\Resources\AdmissionCycles\Schemas\AdmissionCycleForm::academicYearOptionLabel($application->term)
        : ($application->term?->label ?? 'Term not recorded');

    $isTerminal = collect($steps)->contains(fn (array $step): bool => in_array($step['state'], ['stopped', 'expired'], true));

    $stateBadge = [
        'done' => ['Done', 'success'],
        'current' => ['In progress', 'warning'],
        'stopped' => ['Stopped', 'danger'],
        'expired' => ['Expired', 'warning'],
        'upcoming' => [$isTerminal ? 'Not reached' : 'Up next', 'gray'],
    ];

    $stepIcons = [
        'screening' => 'heroicon-o-document-magnifying-glass',
        'clearance' => 'heroicon-o-clipboard-document-check',
        'payment' => 'heroicon-o-banknotes',
        'enrolled' => 'heroicon-o-academic-cap',
    ];

    $focusStep = collect($steps)->first(fn (array $step): bool => in_array($step['state'], ['current', 'expired', 'stopped'], true))
        ?? collect($steps)->last();
    $focusBadge = $focusStep
        ? ($focusStep['state'] === 'stopped'
            ? [$focusStep['stop_label'] ?? 'Closed', 'danger']
            : ($stateBadge[$focusStep['state']] ?? ['In progress', 'gray']))
        : [str((string) $application->application_state)->headline()->toString(), 'gray'];
    $hasActionChoices = $focusStep && (in_array($focusStep['state'], ['current', 'expired'], true) || ($focusStep['persistent_action'] ?? false));
    $persistentStepActions = collect($steps)
        ->filter(fn (array $step): bool => ($step['persistent_action'] ?? false) && filled($step['action'] ?? null) && ($focusStep === null || $step['key'] !== $focusStep['key']))
        ->values();
@endphp

<div class="tala-student-profile">
    <x-record-identity
        :name="$legalName"
        :program="$programLine ?: null"
        :initials="$initials"
        heading-level="h1"
    >
        <x-slot:status>
            <x-filament::badge :color="$focusBadge[1]">{{ $focusBadge[0] }}</x-filament::badge>
        </x-slot:status>

        <x-slot:aside>
            <dl class="tala-identity-facts" aria-label="Application summary">
                <div>
                    <dt>Reference</dt>
                    <dd><span class="tala-reference-value">{{ $application->application_reference ?: 'Assigned after submission' }}</span></dd>
                </div>
                <div>
                    <dt>Admission cycle</dt>
                    <dd>{{ $application->admissionCycle?->label ?? 'Not recorded' }}</dd>
                </div>
                <div>
                    <dt>Target term</dt>
                    <dd>{{ $termLabel }}</dd>
                </div>
            </dl>
        </x-slot:aside>
    </x-record-identity>

    <nav class="tala-stage-bar tala-stage-bar--compact" aria-label="Process evaluation">
        <p class="sr-only">Process evaluation</p>
        <ol class="tala-stage-bar__list" aria-label="Admission process, in order">
            @foreach ($steps as $step)
                @php
                    [$badgeLabel, $badgeColor] = $stateBadge[$step['state']];
                    $badgeLabel = $step['state'] === 'stopped' ? ($step['stop_label'] ?? $badgeLabel) : $badgeLabel;
                    $isDone = $step['state'] === 'done';
                    $isCurrent = in_array($step['state'], ['current', 'expired'], true);
                    $isStopped = $step['state'] === 'stopped';
                @endphp
                <li class="tala-stage-bar__item" wire:key="process-step-{{ $step['key'] }}">
                    <div
                        @if ($isCurrent) aria-current="step" @endif
                        @class([
                            'tala-stage-bar__step',
                            'is-done' => $isDone,
                            'is-active is-viewing is-attention' => $isCurrent,
                            'is-stopped' => $isStopped,
                            'is-pending' => ! $isDone && ! $isCurrent && ! $isStopped,
                        ])
                    >
                        <span class="tala-stage-bar__top">
                            <span class="tala-stage-bar__title">
                                <x-filament::icon :icon="$stepIcons[$step['key']] ?? 'heroicon-o-ellipsis-horizontal'" aria-hidden="true" />
                                <span>{{ $loop->iteration }}. {{ $step['label'] }}</span>
                            </span>
                            <x-filament::badge :color="$badgeColor" size="sm">{{ $badgeLabel }}</x-filament::badge>
                        </span>
                        <span class="tala-stage-bar__summary">{{ $step['summary'] }}</span>
                    </div>
                </li>
            @endforeach
        </ol>
    </nav>

    @if ($focusStep)
        <x-servitech-task-state
            class="servitech-task-state--lead"
            :heading="$focusStep['label']"
            :description="$focusStep['summary']"
            :eyebrow="$focusStep['state'] === 'stopped' ? '' : null"
            :badge="$focusStep['state'] === 'stopped' ? null : $focusBadge[0]"
            :badge-color="$focusBadge[1]"
            :icon="$stepIcons[$focusStep['key']] ?? 'heroicon-o-document-magnifying-glass'"
            :blocked="$focusStep['state'] === 'stopped'"
            :attention="in_array($focusStep['state'], ['current', 'expired'], true)"
            :success="$focusStep['state'] === 'done'"
            :note="$focusStep['blocker'] ?? null"
            note-label="Action needed"
        >
            @if (($hasActionChoices && (($focusStep['choices'] ?? []) !== [] || ($focusStep['action'] ?? null))) || $persistentStepActions->isNotEmpty())
                <x-slot:footer>
                    @if ($hasActionChoices)
                        @if (($focusStep['choices'] ?? []) !== [])
                            @foreach ($focusStep['choices'] as $choice)
                                <x-filament::button size="sm" :color="$choice['color']" :icon="$choice['icon']" wire:click="mountAction('{{ $choice['action'] }}')">
                                    {{ $choice['label'] }}
                                </x-filament::button>
                            @endforeach
                        @elseif ($focusStep['action'] ?? null)
                            <x-filament::button size="sm" wire:click="mountAction('{{ $focusStep['action'] }}')">
                                {{ $focusStep['action_label'] }}
                            </x-filament::button>
                        @endif
                    @endif
                    @foreach ($persistentStepActions as $persistentStep)
                        <x-filament::button size="sm" color="gray" outlined wire:click="mountAction('{{ $persistentStep['action'] }}')">
                            {{ $persistentStep['action_label'] }}
                        </x-filament::button>
                    @endforeach
                </x-slot:footer>
            @endif
        </x-servitech-task-state>
    @endif
</div>
