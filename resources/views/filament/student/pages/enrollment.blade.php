<x-filament-panels::page>
    @assets
        @vite('resources/css/tala-enrollment.css')
    @endassets
    @php
        $official = $enrollment?->canonical_outcome === \App\Models\Enrollment::OutcomeOfficiallyEnrolled;
        $terminal = $enrollment && in_array($enrollment->canonical_outcome, \App\Models\Enrollment::reopenableOutcomes(), true);
        $confirmed = $proposal?->confirmation !== null;
        $canConfirm = $proposal?->state === \App\Models\RegistrationProposalVersion::StateIssued
            && $preparedForConfirmation && $assessment
            && (int) $assessment->source_proposal_version_id === (int) $proposal->id
            && ($paymentRequirement['state'] ?? 'Unavailable') !== 'Unavailable';
        $reservationDeadline = $proposal?->items->map(fn ($item) => $item->reservation?->deadline)->filter()->min();
        $hasExpiredPlacement = ($proposal?->items->contains(fn ($item) => $item->reservation?->status !== \App\Models\EnrollmentSeatReservation::StatusActive || ($item->reservation?->deadline !== null && $item->reservation->deadline->isPast())) ?? false)
            || ($readiness !== null && ! ($readiness['placement'] ?? true));
        $money = fn ($value) => $value === null ? 'Not yet posted' : 'PHP '.number_format((float) $value, 2);
        $resolvedHowToPayDisplay = is_array($howToPayDisplay ?? null) ? $howToPayDisplay : ($whereToPayDisplay ?? null);
        $hasElectronicChannels = is_bool($hasEnabledDigitalPaymentChannels ?? null)
            ? $hasEnabledDigitalPaymentChannels
            : (is_array($resolvedHowToPayDisplay)
                ? (bool) ($resolvedHowToPayDisplay['hasEnabledDigitalChannels'] ?? ! empty($resolvedHowToPayDisplay['electronicChannels'] ?? []))
                : collect($paymentChannels ?? [])->contains(fn ($channel): bool => is_array($channel) && in_array($channel['key'] ?? null, ['bank_transfer', 'e_wallets', 'gcash'], true)));

        $subjectsAutoConfirmed = $enrollment?->selection_basis === \App\Models\Enrollment::SelectionStandardCurriculum;
        $isIrregularFlow = ! $subjectsAutoConfirmed && ($irregularReview['is_irregular'] ?? false);
        $requestState = $irregularRequest?->state;
        $showProgressStepper = $enrollment !== null && ! $terminal;

        $enrollmentSteps = match (true) {
            $subjectsAutoConfirmed => ['Prepare subjects', 'Fee assessment', 'Pay fees', 'Officially enrolled'],
            $isIrregularFlow => ['Irregular application', 'Registrar review', 'Fee assessment', 'Confirm subjects', 'Pay fees', 'Officially enrolled'],
            default => ['Prepare subjects', 'Fee assessment', 'Confirm subjects', 'Pay fees', 'Officially enrolled'],
        };

        $proposalAssessed = $proposal !== null && $assessment !== null
            && (int) $assessment->source_proposal_version_id === (int) $proposal->id;
        $awaitingAssessment = $proposal !== null && ! $confirmed && ! $proposalAssessed
            && $proposal->items->isNotEmpty()
            && $proposal->items->every(fn ($item) => $item->reservation?->status === \App\Models\EnrollmentSeatReservation::StatusActive
                && ($item->reservation->deadline === null || $item->reservation->deadline->isFuture()));
        $paymentCleared = $confirmed && ($paymentRequirement['state'] ?? '') === 'Cleared';

        $enrollmentStepIndex = match (true) {
            $official => count($enrollmentSteps) - 1,
            $paymentCleared => count($enrollmentSteps) - 1,
            $confirmed => count($enrollmentSteps) - 2,
            $isIrregularFlow && ($canConfirm || $proposalAssessed) => 3,
            $isIrregularFlow && $awaitingAssessment => 2,
            $isIrregularFlow && ($proposal !== null || $requestState === \App\Models\IrregularEnrollmentRequest::StateSubmitted) => 1,
            $isIrregularFlow => 0,
            $canConfirm || (! $subjectsAutoConfirmed && $proposalAssessed) => 2,
            $awaitingAssessment => 1,
            default => 0,
        };

        $contextProgram = $proposal?->curriculumVersion?->program?->name
            ?? $enrollment?->studentProfile?->program?->name
            ?? $enrollment?->admissionApplication?->program?->name;
        $contextTerm = $enrollment?->term?->label ?? $entryContext['term']?->label;
        $contextYear = ($enrollment?->term?->academicYear ?? $entryContext['term']?->academicYear)?->label;
        $contextLine = collect([
            $contextProgram,
            $contextTerm,
            $contextYear ? 'School year '.$contextYear : null,
        ])->filter()->implode(' · ');
    @endphp
    <div class="learner-enrollment student-registration">
        @if ($isStudent)
            <x-tala-navigation label="Enrollment sections" stretch class="student-workspace-nav">
                <x-filament::tabs.item
                    tag="a"
                    wire:navigate
                    :href="\App\Filament\Student\Pages\Enrollment::getUrl(panel: 'student')"
                    :active="true"
                    icon="heroicon-o-clipboard-document-check"
                >
                    Current registration
                </x-filament::tabs.item>
                <x-filament::tabs.item
                    tag="a"
                    wire:navigate
                    :href="\App\Filament\Student\Pages\CorView::getUrl(panel: 'student')"
                    :active="false"
                    icon="heroicon-o-document-check"
                >
                    Certificate (COR)
                </x-filament::tabs.item>
            </x-tala-navigation>
        @endif
        <div class="student-enrollment-live-status" role="status" aria-live="polite">
            <span wire:loading.flex class="student-enrollment-live-status__inner">
                <x-filament::loading-indicator class="h-4 w-4" />
                <span>Updating enrollment details…</span>
            </span>
        </div>
        @if ($showProgressStepper)
            @php
                $totalSteps = count($enrollmentSteps);
                $currentStepNumber = $official ? $totalSteps : ($enrollmentStepIndex + 1);
                $currentStepLabel = $enrollmentSteps[$enrollmentStepIndex] ?? $enrollmentSteps[0];
                $progressPercent = (int) round(($currentStepNumber / max(1, $totalSteps)) * 100);
                $hasProposalSubjects = $proposal && $proposal->items->isNotEmpty();
                $hasPaymentCard = match (true) {
                    $official, $terminal, $paymentCleared => false,
                    $canConfirm => true,
                    $proposal && ! $confirmed && ! $canConfirm => $assessment && (int) $assessment->source_proposal_version_id === (int) $proposal->id,
                    default => $enrollment !== null,
                };
                $hasTaskHeading = ! $official && ! $terminal && ! $paymentCleared && ! $canConfirm && ! ($proposal && ! $confirmed && ! $canConfirm);
                $studyPlanUrl = $isStudent
                    ? \App\Filament\Student\Pages\Academics::getUrl(array_filter(['view' => 'plan', 'enrollmentTerm' => $enrollment?->term_id]), panel: 'student')
                    : null;
                $financeUrl = $isStudent ? \App\Filament\Student\Pages\Finance::getUrl(panel: 'student') : null;
                $corUrl = $isStudent && $enrollment?->current_cor_version_id
                    ? \App\Filament\Student\Pages\CorView::getUrl(panel: 'student')
                    : null;
            @endphp
            <div class="fi-sc-wizard student-enrollment-wizard" aria-label="Enrollment progress">
                <ol role="list" class="fi-sc-wizard-header" aria-label="Enrollment progress">
                    @foreach ($enrollmentSteps as $index => $stepLabel)
                        @php
                            $isComplete = $official || $index < $enrollmentStepIndex;
                            $isCurrent = (! $official && $index === $enrollmentStepIndex) || ($official && $index === $totalSteps - 1);
                            $isInteractive = $isComplete || $isCurrent;
                            $stepHref = null;
                            $stepTargetId = null;
                            $stepExpandFees = false;
                            $stepTooltip = '';

                            if ($isInteractive) {
                                switch ($stepLabel) {
                                    case 'Irregular application':
                                        $stepTargetId = $hasTaskHeading
                                            ? 'enrollment-task-heading'
                                            : ($hasProposalSubjects ? 'enrollment-subjects' : ($official ? 'official-status-heading' : ($paymentCleared ? 'enrollment-status-card' : 'preparing-heading')));
                                        $stepTooltip = 'Jump to irregular enrollment details';
                                        break;
                                    case 'Registrar review':
                                        if ($hasProposalSubjects || $official) {
                                            $stepTargetId = 'enrollment-subjects';
                                            $stepTooltip = 'Jump to subjects';
                                        } else {
                                            $stepTargetId = $hasTaskHeading ? 'enrollment-task-heading' : 'preparing-heading';
                                            $stepTooltip = 'Jump to Registrar review status';
                                        }
                                        break;
                                    case 'Prepare subjects':
                                        if ($hasProposalSubjects || $official) {
                                            $stepTargetId = 'enrollment-subjects';
                                            $stepTooltip = 'Jump to subjects';
                                        } elseif ($studyPlanUrl) {
                                            $stepHref = $studyPlanUrl;
                                            $stepTooltip = 'Open your study plan';
                                        } else {
                                            $stepTargetId = $hasTaskHeading ? 'enrollment-task-heading' : 'preparing-heading';
                                            $stepTooltip = 'Jump to class preparation status';
                                        }
                                        break;
                                    case 'Fee assessment':
                                        if ($hasPaymentCard) {
                                            $stepTargetId = 'enrollment-payment';
                                            $stepExpandFees = true;
                                            $stepTooltip = 'Jump to fee assessment and open fee breakdown';
                                        } elseif ($financeUrl) {
                                            $stepHref = $financeUrl;
                                            $stepTooltip = 'View fee assessment in Fees and payments';
                                        } else {
                                            $stepTargetId = $official ? 'official-status-heading' : ($paymentCleared ? 'enrollment-status-card' : 'preparing-heading');
                                            $stepTooltip = 'Jump to enrollment status';
                                        }
                                        break;
                                    case 'Confirm subjects':
                                        if ($canConfirm) {
                                            $stepTargetId = 'enrollment-payment';
                                            $stepTooltip = 'Jump to subject confirmation';
                                        } elseif ($hasProposalSubjects || $official) {
                                            $stepTargetId = 'enrollment-subjects';
                                            $stepTooltip = 'Jump to confirmed subjects';
                                        } else {
                                            $stepTargetId = $hasTaskHeading ? 'enrollment-task-heading' : 'enrollment-status-card';
                                            $stepTooltip = 'Jump to enrollment status';
                                        }
                                        break;
                                    case 'Pay fees':
                                        if ($hasTaskHeading) {
                                            $stepTargetId = 'enrollment-task-heading';
                                            $stepTooltip = 'Jump to enrollment payment and receipt';
                                        } elseif ($financeUrl) {
                                            $stepHref = $financeUrl;
                                            $stepTooltip = 'View payment records in Fees and payments';
                                        } else {
                                            $stepTargetId = $official ? 'official-status-heading' : 'enrollment-status-card';
                                            $stepTooltip = 'Jump to enrollment status';
                                        }
                                        break;
                                    case 'Officially enrolled':
                                        if ($official && $corUrl) {
                                            $stepHref = $corUrl;
                                            $stepTooltip = 'Open Certificate of Registration (COR)';
                                        } elseif ($official) {
                                            $stepTargetId = 'official-status-heading';
                                            $stepTooltip = 'Jump to official enrollment summary';
                                        } else {
                                            $stepTargetId = 'enrollment-status-card';
                                            $stepTooltip = 'Jump to enrollment completion status';
                                        }
                                        break;
                                }
                            } else {
                                $stepTooltip = match ($stepLabel) {
                                    'Registrar review' => 'Not ready yet — Registrar reviews your irregular application and prepares your subjects next.',
                                    'Prepare subjects' => 'Not ready yet — Registrar prepares your subjects after application review.',
                                    'Fee assessment' => 'Not ready yet — available once your subjects are prepared for assessment.',
                                    'Confirm subjects' => 'Not ready yet — available once your classes and fees are prepared.',
                                    'Pay fees' => 'Not ready yet — available after your subjects are confirmed.',
                                    'Officially enrolled' => 'Not ready yet — completes after payment is verified and the Registrar finalizes enrollment.',
                                    default => 'Complete earlier steps first.',
                                };
                            }
                        @endphp
                        <li @class([
                            'fi-sc-wizard-header-step',
                            'fi-completed' => $isComplete,
                            'fi-active' => $isCurrent,
                        ])>
                            @if ($isInteractive && $stepHref !== null)
                                <a
                                    wire:navigate
                                    href="{{ $stepHref }}"
                                    class="fi-sc-wizard-header-step-btn is-clickable"
                                    title="{{ $stepTooltip }}"
                                    @if ($isCurrent) aria-current="step" @endif
                                >
                                    <div class="fi-sc-wizard-header-step-icon-ctn">
                                        @if ($isComplete)
                                            <x-filament::icon icon="heroicon-o-check" class="fi-icon fi-size-lg" aria-hidden="true" />
                                        @else
                                            <span aria-hidden="true" class="fi-sc-wizard-header-step-number">
                                                {{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}
                                            </span>
                                        @endif
                                    </div>
                                    <div class="fi-sc-wizard-header-step-text">
                                        <span class="fi-sc-wizard-header-step-label">{{ $stepLabel }}</span>
                                        <span class="fi-sc-wizard-header-step-description md:hidden">
                                            Step {{ $index + 1 }} of {{ $totalSteps }}
                                        </span>
                                    </div>
                                </a>
                            @elseif ($isInteractive)
                                <button
                                    type="button"
                                    class="fi-sc-wizard-header-step-btn is-clickable"
                                    title="{{ $stepTooltip }}"
                                    data-wizard-target="{{ $stepTargetId }}"
                                    @if ($stepExpandFees) data-wizard-expand-fees="1" @endif
                                    @if ($isCurrent) aria-current="step" @endif
                                    x-on:click="
                                        const targetId = $el.dataset.wizardTarget;
                                        const target = targetId ? document.getElementById(targetId) : null;
                                        if (! target) { return; }
                                        const parentDetails = target.closest('details');
                                        if (parentDetails && ! parentDetails.open) { parentDetails.open = true; }
                                        if ($el.dataset.wizardExpandFees === '1') {
                                            const feeDetails = target.querySelector('details[data-enrollment-fee-details]');
                                            if (feeDetails && ! feeDetails.open) { feeDetails.open = true; }
                                        }
                                        target.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
                                        if (target.hasAttribute('tabindex') || target.matches('a,button,summary,input,select,textarea')) {
                                            target.focus({ preventScroll: true });
                                        } else {
                                            target.setAttribute('tabindex', '-1');
                                            target.focus({ preventScroll: true });
                                        }
                                    "
                                >
                                    <div class="fi-sc-wizard-header-step-icon-ctn">
                                        @if ($isComplete)
                                            <x-filament::icon icon="heroicon-o-check" class="fi-icon fi-size-lg" aria-hidden="true" />
                                        @else
                                            <span aria-hidden="true" class="fi-sc-wizard-header-step-number">
                                                {{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}
                                            </span>
                                        @endif
                                    </div>
                                    <div class="fi-sc-wizard-header-step-text">
                                        <span class="fi-sc-wizard-header-step-label">{{ $stepLabel }}</span>
                                        <span class="fi-sc-wizard-header-step-description md:hidden">
                                            Step {{ $index + 1 }} of {{ $totalSteps }}
                                        </span>
                                    </div>
                                </button>
                            @else
                                <button
                                    type="button"
                                    disabled
                                    aria-disabled="true"
                                    class="fi-sc-wizard-header-step-btn is-locked"
                                    title="{{ $stepTooltip }}"
                                >
                                    <div class="fi-sc-wizard-header-step-icon-ctn">
                                        <span aria-hidden="true" class="fi-sc-wizard-header-step-number">
                                            {{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}
                                        </span>
                                    </div>
                                    <div class="fi-sc-wizard-header-step-text">
                                        <span class="fi-sc-wizard-header-step-label">{{ $stepLabel }}</span>
                                        <span class="fi-sc-wizard-header-step-description md:hidden">
                                            Step {{ $index + 1 }} of {{ $totalSteps }}
                                        </span>
                                    </div>
                                </button>
                            @endif
                            @if (! $loop->last)
                                <svg fill="none" preserveAspectRatio="none" viewBox="0 0 22 80" aria-hidden="true" class="fi-sc-wizard-header-step-separator">
                                    <path d="M0 -2L20 40L0 82" stroke-linejoin="round" stroke="currentcolor" vector-effect="non-scaling-stroke"></path>
                                </svg>
                            @endif
                        </li>
                    @endforeach
                </ol>
                <div
                    class="student-enrollment-wizard__mobile-bar md:hidden"
                    role="progressbar"
                    aria-label="Enrollment progress"
                    aria-valuemin="1"
                    aria-valuemax="{{ $totalSteps }}"
                    aria-valuenow="{{ $currentStepNumber }}"
                    aria-valuetext="Step {{ $currentStepNumber }} of {{ $totalSteps }}: {{ $currentStepLabel }}"
                >
                    <span class="student-enrollment-wizard__mobile-fill" style="--stepper-progress: {{ $progressPercent }}%;"></span>
                </div>
            </div>
        @endif
        @if ($enrollment !== null && ! $official && $contextLine !== '')
            <section class="student-enrollment-context-banner" aria-label="Enrollment program and term">
                <span class="student-enrollment-context-banner__icon" aria-hidden="true">
                    <x-filament::icon icon="heroicon-o-academic-cap" />
                </span>
                <div class="student-enrollment-context-banner__copy">
                    @if (filled($contextProgram))
                        <p class="student-enrollment-context-banner__program">{{ $contextProgram }}</p>
                    @endif
                    <div class="student-enrollment-context-banner__meta">
                        @if (filled($contextTerm))
                            <span class="student-enrollment-context-banner__pill">{{ $contextTerm }}</span>
                        @endif
                        @if (filled($contextYear))
                            <span class="student-enrollment-context-banner__pill student-enrollment-context-banner__pill--year">School year {{ $contextYear }}</span>
                        @endif
                    </div>
                </div>
            </section>
        @endif
        {{-- Single lead card rule: suppress "Advising required" guidance once the irregular or proposal card leads the page. --}}
        @php
            $isIrregularCase = $enrollment !== null
                && ($isIrregularFlow || $enrollment->selection_basis === \App\Models\Enrollment::SelectionIndividuallyAdvised);
        @endphp
        @if ($isStudent && $enrollment !== null && ($academicGuidance['needs_attention'] ?? false)
            && ! (($isIrregularCase || $proposal !== null) && ($academicGuidance['effect'] ?? null) === \App\Models\AcademicDecision::EffectAdvisingRequired))
            @include('filament.student.pages.academic-guidance', [
                'effect' => $academicGuidance,
                'enrollmentUrl' => \App\Filament\Student\Pages\Academics::getUrl(array_filter(['view' => 'plan', 'enrollmentTerm' => $enrollment->term_id]), panel: 'student'),
                'guidanceActionLabel' => 'View study plan',
            ])
        @endif
        @if ($official)
            @include('filament.student.pages.enrollment-official')
        @elseif ($terminal)
            @include('filament.student.pages.enrollment-closed')
        @elseif ($confirmed && ($paymentRequirement['state'] ?? '') === 'Cleared')
            @if ($hasExpiredPlacement)
                @include('filament.student.pages.enrollment-recovery')
            @else
                @include('filament.student.pages.enrollment-waiting')
            @endif
        @elseif ($canConfirm && ! $terminal)
            @include('filament.student.pages.enrollment-review')
        @elseif ($proposal && ! $confirmed && ! $canConfirm && ! $terminal)
            @include('filament.student.pages.enrollment-preparing')
        @else
            @if (! $enrollment)
                @php
                    $isReadinessBlocked = ($entryContext['context_state'] ?? null) === 'blocked_readiness';
                    $isFinancialBlocked = ($entryContext['context_state'] ?? null) === 'blocked_financial';
                    $isMissingPriorHistoryBlocked = $isStudent
                        && ($irregularPreStartReview['has_missing_prior_history'] ?? false)
                        && ($irregularPreStartReview['is_irregular'] ?? false);
                    $canStartAction = (bool) ($canStartSelfService ?? ($entryContext['can_start'] ?? false));
                    $preStartHeading = match (true) {
                        $isFinancialBlocked => 'Account on hold — unpaid prior balance',
                        $isMissingPriorHistoryBlocked => 'Prior academic history needed',
                        $isReadinessBlocked => 'Enrollment is not ready yet',
                        $entryContext['context_state'] === 'academic_restriction' => 'Academic review needed',
                        $entryContext['context_state'] === 'ambiguous' => 'The Registrar needs to confirm your Term',
                        $entryContext['context_state'] === 'closed' => 'Enrollment is not open',
                        default => $canStartAction ? 'Start your enrollment' : 'Enrollment is unavailable',
                    };
                    $preStartDescription = match (true) {
                        $isFinancialBlocked => $entryContext['blocked_reason'] ?? $entryContext['reason'] ?? 'You have an unpaid prior-term balance. Settle it online or at the Campus Cashier, or request a promissory note for Accounting approval.',
                        $isMissingPriorHistoryBlocked => $irregularPreStartReview['missing_prior_history_reason']
                            ?? 'Prior academic history from earlier academic years has not been encoded yet. Ask the Registrar to record prior subjects before irregular self-enrollment.',
                        $isReadinessBlocked => $entryContext['blocked_reason'] ?? $entryContext['reason'] ?? 'Required enrollment setup is still being finalized.',
                        default => $entryContext['reason'] ?? 'Review the subjects and fees prepared for this Term. The Registrar checks your classes before you confirm.',
                    };
                    $preStartOffice = match (true) {
                        $isFinancialBlocked => 'Accounting Office',
                        $isMissingPriorHistoryBlocked => 'Registrar Office',
                        $isReadinessBlocked => ($entryContext['missing_fee_plan'] ?? false) && ! ($entryContext['missing_timetable'] ?? false)
                            ? 'Accounting Office'
                            : 'Registrar Office',
                        in_array($entryContext['context_state'], ['academic_restriction', 'ambiguous'], true) => 'Registrar Office',
                        default => null,
                    };
                    $preStartAttention = ! $isFinancialBlocked && ($isMissingPriorHistoryBlocked
                        || $isReadinessBlocked
                        || in_array($entryContext['context_state'], ['academic_restriction', 'ambiguous'], true));
                    $priorPendingPn = $isFinancialBlocked ? ($unpaidPriorSummary['pending_promissory_note'] ?? null) : null;
                    $priorDeclinedPn = $isFinancialBlocked ? ($unpaidPriorSummary['latest_declined_promissory_note'] ?? null) : null;
                    $priorDeclinedReason = $isFinancialBlocked ? ($unpaidPriorSummary['latest_declined_reason'] ?? null) : null;
                    $preStartBadge = match (true) {
                        $isFinancialBlocked && $priorPendingPn !== null => 'Promissory note pending review',
                        $isFinancialBlocked => 'On hold',
                        $isMissingPriorHistoryBlocked || $isReadinessBlocked => 'Awaiting setup',
                        default => null,
                    };
                    $preStartBadgeColor = match (true) {
                        $isFinancialBlocked && $priorPendingPn !== null => 'warning',
                        $isFinancialBlocked => 'danger',
                        default => 'warning',
                    };
                    $preStartNote = match (true) {
                        $isFinancialBlocked && $priorDeclinedPn !== null && filled($priorDeclinedReason) => $priorDeclinedReason,
                        $isFinancialBlocked && $priorPendingPn !== null => 'Requested due date: '.($priorPendingPn->expires_on?->format('M j, Y') ?? 'Not set').'. You may also settle your prior balance directly.',
                        default => null,
                    };
                    $preStartNoteLabel = $priorDeclinedPn !== null ? 'Previous request declined' : ($priorPendingPn !== null ? 'Promissory note status' : null);
                    $canApplyPromissoryNote = $isFinancialBlocked && $isStudent && $this->requestPromissoryNoteAction->isVisible();
                @endphp
                <x-servitech-task-state :heading="$preStartHeading" :description="$preStartDescription" :scope="$academicGuidance['scope_label'] ?? null" :office="$preStartOffice" :blocked="$isFinancialBlocked && $priorPendingPn === null" :attention="$preStartAttention || ($isFinancialBlocked && $priorPendingPn !== null)" :badge="$preStartBadge" :badge-color="$preStartBadgeColor" :note="$preStartNote" :note-label="$preStartNoteLabel">
                    @if ($canStartAction || $isStudent || $isFinancialBlocked)
                        <x-slot:footer>
                            @if ($isFinancialBlocked)
                                <x-filament::button tag="a" color="primary" :href="\App\Filament\Student\Pages\Finance::getUrl(panel: 'student')" icon="heroicon-o-credit-card">View fees and payments</x-filament::button>
                            @endif
                            @if ($canApplyPromissoryNote)
                                {{ $this->requestPromissoryNoteAction }}
                            @endif
                            @if ($canStartAction){{ $this->startRegistrationAction }}@endif
                            @if ($isStudent && ! $isFinancialBlocked)
                                <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\Student\Pages\Academics::getUrl(array_filter(['view' => 'plan', 'enrollmentTerm' => $entryContext['term']?->id]), panel: 'student')" icon="heroicon-o-map">View study plan</x-filament::button>
                            @endif
                        </x-slot:footer>
                    @endif
                </x-servitech-task-state>
            @else
                @php
                    $latestRejected = $confirmed && $latestEvidence?->state === \App\Models\PaymentEvidenceVersion::StateRejected && ($paymentRequirement['state'] ?? 'Unavailable') !== 'Unavailable';
                    $isIrregularPreProposal = ! $confirmed && ($irregularReview['is_irregular'] ?? false) && ! $proposal;
                    $isIrregularUnsubmittedOrReturned = $isIrregularPreProposal
                        && $requestState !== \App\Models\IrregularEnrollmentRequest::StateSubmitted;
                    $isPaymentDue = $confirmed
                        && ($paymentRequirement['state'] ?? '') === 'ActionNeeded'
                        && $latestEvidence?->state !== \App\Models\PaymentEvidenceVersion::StateSubmitted;
                    $showApplyIrregular = $isIrregularPreProposal && $this->applyAsIrregularAction->isVisible();
                    $showSubmitReceipt = $isPaymentDue && $hasElectronicChannels;
                    $showRefreshAction = ! $isIrregularUnsubmittedOrReturned && ! $showSubmitReceipt;
                @endphp
                <div class="student-enrollment-task-layout">
                    <section class="student-enrollment-task tala-task-surface student-card--two-tone {{ $latestRejected ? 'student-finance-task-review' : '' }}" aria-labelledby="enrollment-task-heading">
                        <div class="student-card__body">
                            @if ($isIrregularPreProposal)
                                @php
                                    $caseMissingPriorHistory = (bool) ($irregularReview['has_missing_prior_history'] ?? false)
                                        && $requestState !== \App\Models\IrregularEnrollmentRequest::StateSubmitted;
                                @endphp
                                <div class="student-card__header">
                                    <h2 id="enrollment-task-heading">{{ match (true) {
                                        $caseMissingPriorHistory => 'Prior academic history needed',
                                        $requestState === \App\Models\IrregularEnrollmentRequest::StateSubmitted => 'Irregular application submitted',
                                        $requestState === \App\Models\IrregularEnrollmentRequest::StateReturned => 'Irregular application returned for correction',
                                        default => 'Apply for irregular enrollment',
                                    } }}</h2>
                                    @if ($caseMissingPriorHistory)
                                        <x-filament::badge color="warning" size="sm">Awaiting Registrar</x-filament::badge>
                                    @elseif ($requestState === \App\Models\IrregularEnrollmentRequest::StateSubmitted)
                                        <x-filament::badge color="gray" size="sm">Waiting for Registrar</x-filament::badge>
                                    @elseif ($requestState === \App\Models\IrregularEnrollmentRequest::StateReturned)
                                        <x-filament::badge color="warning" size="sm">Needs correction</x-filament::badge>
                                    @endif
                                </div>
                                @if ($caseMissingPriorHistory)
                                    <p>{{ $irregularReview['missing_prior_history_reason'] ?? 'Prior academic history from earlier academic years has not been encoded yet. Ask the Registrar to record prior subjects before irregular self-enrollment.' }}</p>
                                @elseif ($requestState === \App\Models\IrregularEnrollmentRequest::StateSubmitted)
                                    <p>Your irregular application has been submitted. Please wait for Registrar approval. You cannot edit your subjects unless the Registrar returns your application for correction.</p>
                                @elseif ($requestState === \App\Models\IrregularEnrollmentRequest::StateReturned)
                                    <p><strong>Registrar note:</strong> {{ $irregularRequest->return_reason }}</p>
                                @else
                                    <x-irregular-reasons :review="$irregularReview" audience="student" />
                                    <p>Choose your retakes and eligible subjects, then submit your application to the Registrar.</p>
                                @endif
                            @elseif (! $confirmed)
                                <h2 id="enrollment-task-heading">Your classes are being prepared</h2>
                                @if (($regularWaiting ?? null) !== null)
                                    <p>TALA is preparing your subjects and schedule from your curriculum. The Registrar can see what is holding it up.</p>
                                @else
                                    <p>The Registrar is preparing your subjects and schedule. You can confirm when your classes and fees are ready.</p>
                                @endif
                                <p>No action is needed from you yet.</p>
                            @elseif ($latestEvidence?->state === \App\Models\PaymentEvidenceVersion::StateSubmitted)
                                <div class="student-card__header">
                                    <h2 id="enrollment-task-heading">Submitted receipt awaiting review</h2>
                                    <x-filament::badge color="warning" size="sm">Under review</x-filament::badge>
                                </div>
                                <p>Accounting is reviewing your {{ $money($latestEvidence->claimed_amount) }} receipt. Your balance changes after verification.</p>
                            @elseif (($paymentRequirement['state'] ?? 'Unavailable') === 'Unavailable')
                                <h2 id="enrollment-task-heading">Accounting needs to review your fees</h2>
                                <p>Your enrollment payment amount is unavailable. Contact Accounting before paying.</p>
                            @elseif ($latestRejected)
                                <div class="student-card__header">
                                    <h2 id="enrollment-task-heading">Submitted receipt needs correction</h2>
                                    <x-filament::badge color="warning" size="sm">Needs correction</x-filament::badge>
                                </div>
                                @if (blank($latestEvidence->review_note))
                                    <p>{{ $hasElectronicChannels ? 'Contact Accounting for the review reason, or upload a clearer receipt below.' : 'Contact Accounting for the review reason.' }}</p>
                                @endif
                                @if ($hasElectronicChannels)
                                    <p>{{ filled($latestEvidence->review_note) ? 'Review the Accounting note on your receipt below and upload a corrected receipt for '.$money($paymentRequirement['balance'] ?? null).', or pay onsite at the Campus Cashier.' : 'Upload a corrected receipt for '.$money($paymentRequirement['balance'] ?? null).', or pay onsite at the Campus Cashier below.' }} Once Accounting verifies your payment, your enrollment becomes official automatically and your COR will be ready immediately.</p>
                                @else
                                    <p>{{ filled($latestEvidence->review_note) ? 'Review the Accounting note on your receipt below. ' : '' }}Electronic receipt uploads are currently unavailable. Pay {{ $money($paymentRequirement['balance'] ?? null) }} onsite at the Campus Cashier below; onsite payments are recorded directly without uploading a receipt.</p>
                                @endif
                            @else
                                <h2 id="enrollment-task-heading">Complete your enrollment payment</h2>
                                @if ($hasElectronicChannels)
                                    <p>Your subjects are confirmed. Pay {{ $money($paymentRequirement['balance'] ?? null) }} through a school payment channel below or onsite at the Campus Cashier.</p>
                                    <p>Once Accounting verifies your receipt (or records your onsite payment), your enrollment becomes official automatically and your COR will be ready immediately.</p>
                                @else
                                    <p>Your subjects are confirmed. Pay {{ $money($paymentRequirement['balance'] ?? null) }} onsite at the Campus Cashier below: electronic transfer channels are currently unavailable.</p>
                                    <p>Onsite Cashier payments are recorded directly: no receipt upload needed. Once Accounting records your onsite payment, your enrollment becomes official automatically and your COR will be ready immediately.</p>
                                @endif
                            @endif
                            @if (($readiness['shortages'] ?? []) !== [])
                                <ul class="student-registration-shortages">@foreach ($readiness['shortages'] as $shortage)<li><strong>{{ $shortage['course'] }} · {{ $shortage['section'] }}</strong><p>{{ $shortage['recovery'] }} Contact {{ $shortage['owner'] }}.</p></li>@endforeach</ul>
                            @endif
                            @if ($confirmed && $latestEvidence)
                                @php
                                    $receiptStateClass = match ($latestEvidence->state) {
                                        \App\Models\PaymentEvidenceVersion::StateVerified => 'student-enrollment-receipt--verified',
                                        \App\Models\PaymentEvidenceVersion::StateRejected => 'student-enrollment-receipt--rejected',
                                        \App\Models\PaymentEvidenceVersion::StateSubmitted => 'student-enrollment-receipt--submitted',
                                        default => 'student-enrollment-receipt--neutral',
                                    };
                                    $receiptBadgeColor = match ($latestEvidence->state) {
                                        \App\Models\PaymentEvidenceVersion::StateVerified => 'success',
                                        \App\Models\PaymentEvidenceVersion::StateRejected => 'danger',
                                        \App\Models\PaymentEvidenceVersion::StateSubmitted => 'warning',
                                        default => 'gray',
                                    };
                                    $receiptStatusLabel = match ($latestEvidence->state) {
                                        \App\Models\PaymentEvidenceVersion::StateSubmitted => 'Under review',
                                        \App\Models\PaymentEvidenceVersion::StateRejected => 'Rejected',
                                        \App\Models\PaymentEvidenceVersion::StateVerified => 'Verified',
                                        default => str($latestEvidence->state)->headline()->toString(),
                                    };
                                @endphp
                                <article class="student-enrollment-receipt {{ $receiptStateClass }}" aria-label="Submitted receipt details">
                                    <div class="student-enrollment-receipt__top">
                                        <div class="student-enrollment-receipt__identity">
                                            <span class="student-enrollment-receipt__icon" aria-hidden="true">
                                                <x-filament::icon icon="heroicon-o-document-text" />
                                            </span>
                                            <div class="student-enrollment-receipt__title-group">
                                                <div class="student-enrollment-receipt__title-row">
                                                    <h3 class="student-enrollment-receipt__filename">{{ $latestEvidence->original_name }}</h3>
                                                    <x-filament::badge :color="$receiptBadgeColor" size="sm">{{ $receiptStatusLabel }}</x-filament::badge>
                                                </div>
                                                <p class="student-enrollment-receipt__meta">
                                                    Submitted {{ $latestEvidence->submitted_at?->timezone(config('app.display_timezone'))->format('M j, Y · g:i A') ?? 'Not recorded' }}
                                                    @if ($latestEvidence->reviewed_at)
                                                        <span> · Reviewed {{ $latestEvidence->reviewed_at->timezone(config('app.display_timezone'))->format('M j, Y · g:i A') }}</span>
                                                    @endif
                                                </p>
                                            </div>
                                        </div>
                                        <p class="student-enrollment-receipt__amount tala-tabular-nums">{{ $money($latestEvidence->claimed_amount) }}</p>
                                    </div>
                                    @if (filled($latestEvidence->review_note))
                                        <div class="student-enrollment-receipt__note">
                                            <span class="student-enrollment-receipt__note-label">Reviewer note</span>
                                            <p class="student-enrollment-receipt__note-text">{{ $latestEvidence->review_note }}</p>
                                        </div>
                                    @endif
                                    <div class="student-enrollment-receipt__actions">
                                        <x-payment-proof-viewer :proof="$latestEvidence" label="View receipt" />
                                    </div>
                                </article>
                            @endif
                        </div>
                        @if ($showApplyIrregular || $showSubmitReceipt || $showRefreshAction)
                            <div class="student-card__footer">
                                <div class="student-card__actions">
                                    @if ($showApplyIrregular)
                                        {{ $this->applyAsIrregularAction }}
                                    @endif
                                    @if ($showSubmitReceipt)
                                        {{ $this->submitPaymentEvidenceAction->color('primary') }}
                                    @endif
                                    @if ($showRefreshAction)
                                        <x-filament::button wire:click="$refresh" color="gray" outlined icon="heroicon-o-arrow-path">Refresh enrollment</x-filament::button>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </section>
                    @if (($paymentRequirement['state'] ?? 'Unavailable') !== 'Unavailable')
                        @include('filament.student.pages.enrollment-fees')
                    @endif
                </div>
                @if ($confirmed && ($paymentRequirement['state'] ?? '') === 'ActionNeeded' && $latestEvidence?->state !== \App\Models\PaymentEvidenceVersion::StateSubmitted)
                    @php
                        $enrollmentElectronicList = is_array($resolvedHowToPayDisplay['electronicChannels'] ?? null)
                            ? $resolvedHowToPayDisplay['electronicChannels']
                            : collect($paymentChannels ?? [])->reject(fn ($channel): bool => is_array($channel) && ($channel['key'] ?? null) === 'cash')->all();
                        $enrollmentElectronicCount = count($enrollmentElectronicList);
                        $enrollmentHowToPayBadge = $enrollmentElectronicCount > 0
                            ? $enrollmentElectronicCount.' '.\Illuminate\Support\Str::plural('account', $enrollmentElectronicCount)
                            : 'Campus Cashier';
                        $enrollmentHowToPayDescription = $enrollmentElectronicCount > 0
                            ? 'View enabled bank transfer & e-wallet accounts and Campus Cashier hours'
                            : 'View Campus Cashier location and payment hours';
                    @endphp
                    <x-supporting-details
                        id="enrollment-how-to-pay"
                        prominent
                        icon="heroicon-o-credit-card"
                        summary="How to pay"
                        :description="$enrollmentHowToPayDescription"
                        :badge="$enrollmentHowToPayBadge"
                        class="student-finance-how-to-pay-disclosure"
                    >
                        @include('filament.student.pages.how-to-pay', [
                            'display' => $resolvedHowToPayDisplay,
                            'channels' => $paymentChannels ?? [],
                            'variant' => 'page',
                            'surface' => 'enrollment',
                            'hideHeader' => true,
                        ])
                    </x-supporting-details>
                @endif
                @if ($proposal && $proposal->items->isNotEmpty())
                    @include('filament.student.pages.enrollment-subjects', ['preparing' => ! $confirmed, 'subjectsHeading' => $confirmed ? 'Confirmed subjects' : 'Proposed subjects'])
                    @if ($schedulePresentation && $schedulePresentation['meetings'] !== [])
                        @php
                            $meetingCount = count($schedulePresentation['meetings']);
                            $scheduleNote = 'Seats remain temporary until official enrollment.'
                                .($reservationDeadline ? ' Reserved until '.$reservationDeadline->timezone(config('app.display_timezone'))->format('M j, Y · g:i A').'.' : '');
                        @endphp
                        <x-supporting-details
                            prominent
                            icon="heroicon-o-calendar-days"
                            :summary="$confirmed ? 'Confirmed schedule' : 'Preview schedule'"
                            :description="$scheduleNote"
                            :badge="$meetingCount.' '.\Illuminate\Support\Str::plural('class', $meetingCount)"
                        >
                            <x-enrollment-schedule :presentation="$schedulePresentation" :source-key="'proposal-'.$proposal->id" />
                        </x-supporting-details>
                    @endif
                @elseif ($isIrregularPreProposal && $requestState === \App\Models\IrregularEnrollmentRequest::StateSubmitted && $irregularRequest !== null)
                    @include('filament.student.pages.irregular-submitted-subjects', [
                        'irregularRequest' => $irregularRequest,
                        'submittedSections' => $submittedIrregularSections ?? [],
                    ])
                @elseif ($enrollment && $isStudent && ! $isIrregularPreProposal)
                    <x-enrollment-proposal-explanation :enrollment="$enrollment" :proposal="$proposal" audience="student" />
                @endif
                @include('filament.student.pages.enrollment-help')
            @endif
        @endif
    </div>
</x-filament-panels::page>
