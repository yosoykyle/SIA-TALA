@php
    $hasReservedSubjects = $case->current_proposal_version_id !== null;
    $canSwitchToAdvised = ! $hasReservedSubjects && $this->canSwitchBlockedRegularToAdvised();
@endphp
<section class="registrar-requirements registrar-evaluation-task registrar-auto-preparation tala-task-surface" aria-labelledby="auto-preparation-heading">
    <div class="registrar-requirements-heading">
        <x-filament::icon :icon="$regularBlocker['resolved'] ? 'heroicon-o-arrow-path' : 'heroicon-o-exclamation-triangle'" aria-hidden="true" />
        <div>
            <h2 id="auto-preparation-heading">{{ $regularBlocker['resolved'] ? 'Ready to prepare automatically' : ($hasReservedSubjects ? 'Subjects were not sent automatically' : 'Subjects were not prepared automatically') }}</h2>
            <p>{{ $regularBlocker['resolved']
                ? 'The earlier blocker looks cleared. Retry to reserve the block classes, create the assessment and send the subjects.'
                : ($canSwitchToAdvised
                    ? 'Automatic block preparation is blocked by a subject or seat requirement for this student. Retry after fixing the cause, or advise the eligible subjects instead.'
                    : 'This enrollment follows the standard curriculum, so TALA reserves the block classes, creates the assessment and sends the subjects automatically. Fix what stopped it, then retry.') }}</p>
        </div>
    </div>
    @if (! $regularBlocker['resolved'])
        <x-tala-access-alert variant="warning" title="What stopped it" class="registrar-auto-preparation-reason">
            <p>{{ $regularBlocker['reason'] }}</p>
        </x-tala-access-alert>
    @else
        <div class="registrar-auto-preparation-reason tala-context-inset">
            <h3>Earlier blocker</h3>
            <p>{{ $regularBlocker['reason'] }}</p>
        </div>
    @endif
    <div class="registrar-case-task-actions">
        @if ($canSwitchToAdvised)
            {{ $this->getAction('switchToAdvisedSubjects', isMounting: false) }}
            {{ $this->getAction('retryAutomaticPreparation', isMounting: false)->color('gray') }}
        @else
            {{ $this->getAction('retryAutomaticPreparation', isMounting: false) }}
            @if ($hasReservedSubjects)
                {{ $this->getAction('prepareProposal', isMounting: false) }}
            @endif
        @endif
    </div>
    <p class="registrar-case-meta">TALA also retries on its own when this term’s classes or Fee Plan are published.</p>
</section>
