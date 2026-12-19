<?php

namespace App\Actions\Finance;

use App\Models\ApprovedCoverage;
use App\Models\Assessment;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\DecimalMoney;
use Carbon\CarbonImmutable;

class CanonicalFinanceOutputPresenter
{
    public function __construct(
        private readonly TermAccountProjection $projection,
        private readonly DecimalMoney $money,
        private readonly ?PriorTermBalanceService $priorTermBalances = null,
    ) {}

    /** @return array<string, mixed> */
    public function statement(Assessment $assessment, User $actor): array
    {
        $assessment->loadMissing([
            'termAccount.credentialUser',
            'termAccount.term',
            'enrollment.studentProfile.program',
            'enrollment.admissionApplication.program',
        ]);
        $isAccounting = $actor->hasRole(User::StaffRoleAccounting);
        abort_unless($assessment->termAccount !== null && ($isAccounting
            || (int) $assessment->termAccount->credential_user_id === (int) $actor->id), 403);
        $position = $this->projection->forAccount($assessment->termAccount);
        $requestedAssessment = $assessment;
        $assessment = $assessment->termAccount->assessments()->with('lines')
            ->find($position['assessment_id']) ?? $requestedAssessment;
        $assessment->loadMissing([
            'lines',
            'termAccount.credentialUser',
            'termAccount.term',
            'enrollment.studentProfile.program',
            'enrollment.admissionApplication.program',
        ]);
        $account = $requestedAssessment->termAccount;
        $enrollment = $assessment->enrollment ?? $requestedAssessment->enrollment;
        $account->loadMissing(['payments.reversals', 'coverages']);
        $activity = $account->payments->map(fn (Payment $payment): array => [
            'date' => $payment->state === Payment::StateReversal ? ($payment->external_refund_at ?? $payment->paid_at) : $payment->paid_at,
            'description' => $payment->state === Payment::StateReversal ? 'Payment reversal' : 'Verified payment',
            'details' => $payment->channelLabel(),
            'amount' => $payment->amount,
            'reference' => $payment->provider_reference,
            'state' => $payment->state === Payment::StateReversal ? 'Reversal recorded' : ($payment->reversals->isNotEmpty() ? 'Has recorded reversal' : 'Posted'),
            'external_reference' => $this->maskedExternalReference($payment->external_check_reference),
        ])->concat($account->coverages->map(fn (ApprovedCoverage $coverage): array => [
            'date' => $coverage->effective_date ?? $coverage->approved_at,
            'description' => 'Approved coverage',
            'details' => $coverage->safe_source_description,
            'amount' => $coverage->amount,
            'reference' => $coverage->authority_reference,
            'state' => $coverage->state,
            'external_reference' => null,
        ]))->sortBy(fn (array $event): int => $event['date']?->getTimestamp() ?? PHP_INT_MAX)->values();

        $studentProfile = $enrollment?->studentProfile;
        $priorBalanceSummary = $studentProfile instanceof StudentProfile
            ? ($this->priorTermBalances ?? app(PriorTermBalanceService::class))->forStudent($studentProfile, $account->term_id)
            : null;
        $priorUnpaidCents = ($priorBalanceSummary['has_unpaid_balance'] ?? false) === true
            ? $this->money->toCents($priorBalanceSummary['total_unpaid'])
            : 0;
        $currentRemainingCents = $position['state'] !== 'Unavailable'
            ? $this->money->toCents($position['remaining_balance'])
            : 0;
        $combinedRemaining = $position['state'] !== 'Unavailable' && $priorUnpaidCents > 0
            ? $this->money->fromCents($currentRemainingCents + $priorUnpaidCents)
            : null;

        return [
            'assessment' => $assessment,
            'account' => $account,
            'requested_assessment' => $requestedAssessment,
            'has_current_assessment' => $position['assessment_id'] !== null,
            'activity' => $activity,
            'generated_at' => CarbonImmutable::now(config('app.timezone')),
            'owner' => $enrollment?->studentProfile?->user?->getFilamentName() ?? $assessment->termAccount->credentialUser?->getFilamentName() ?? 'Student or applicant account',
            'student_number' => $enrollment?->studentProfile?->student_number,
            'program' => $enrollment?->studentProfile?->program?->code
                ?? $enrollment?->admissionApplication?->program?->code
                ?? 'Not assigned',
            'term' => $assessment->termAccount->term->label,
            'position' => $position,
            'prior_balance_summary' => $priorBalanceSummary,
            'combined_remaining_balance' => $combinedRemaining,
            'authority_reference' => $assessment->authority_reference,
            'authority_date' => $assessment->authority_date?->toDateString(),
            'is_historical' => $requestedAssessment->state !== Assessment::StateActive,
            'disclaimer' => 'This authenticated statement reflects TALA account records and is not a tax receipt.',
        ];
    }

    /** @return array<string, mixed> */
    public function acknowledgement(Payment $payment, User $actor): array
    {
        $payment->loadMissing([
            'termAccount.credentialUser',
            'termAccount.term',
            'termAccount.enrollment.studentProfile.program',
            'termAccount.enrollment.admissionApplication.program',
            'verifier',
            'allocations.assessmentObligation',
            'allocations.assessmentLine',
            'allocations.paymentScheduleRow',
            'allocations.priorBalanceLedgerEntry',
            'reversals',
            'paymentEvidenceVersion',
        ]);
        abort_unless($payment->state === Payment::StatePosted && $payment->evidence_status === 'verified' && $payment->termAccount !== null
            && ($actor->hasRole(User::StaffRoleAccounting) || (int) $payment->termAccount->credential_user_id === (int) $actor->id), 403);

        $hasSuccessorEvidence = $payment->paymentEvidenceVersion !== null
            && $payment->paymentEvidenceVersion->newQuery()
                ->where('supersedes_version_id', $payment->paymentEvidenceVersion->id)
                ->exists();
        $reversed = $payment->reversals->where('state', Payment::StateReversal)->sortBy(fn (Payment $reversal) => $reversal->external_refund_at ?? $reversal->paid_at)->values();
        $paymentCents = $this->money->toCents((string) $payment->amount);
        $reversedCents = $reversed->sum(fn (Payment $reversal): int => $this->money->toCents((string) $reversal->amount));
        $postingStatus = match (true) {
            $reversed->isNotEmpty() && $reversedCents >= $paymentCents => 'Reversed',
            $reversed->isNotEmpty() => 'Partly refunded',
            $hasSuccessorEvidence => 'Superseded evidence',
            default => 'Posted',
        };
        $enrollment = $payment->termAccount->enrollment;
        $studentProfile = $enrollment?->studentProfile;
        $admissionApplication = $enrollment?->admissionApplication;
        $personNumber = $studentProfile?->student_number ?? $admissionApplication?->application_reference;
        $program = $studentProfile?->program?->name
            ?? $studentProfile?->program?->code
            ?? $admissionApplication?->program?->name
            ?? $admissionApplication?->program?->code;

        return [
            'payment' => $payment,
            'generated_at' => CarbonImmutable::now(config('app.timezone')),
            'owner' => $payment->termAccount->credentialUser->getFilamentName(),
            'person_number' => $personNumber,
            'program' => $program,
            'registration_reference' => $enrollment?->case_reference,
            'or_number' => filled($payment->or_number) ? (string) $payment->or_number : null,
            'verified_by_name' => $payment->verifier?->getFilamentName() ?? 'Accounting Office',
            'verification_basis_label' => AccountingDisplay::verificationBasisLabel($payment->verification_basis),
            'show_verification_basis' => filled($payment->verification_basis)
                && ! ($payment->channel === 'cash' && $payment->verification_basis === 'OnsiteCashier'),
            'term' => $payment->termAccount->term->label,
            'posting_status' => $postingStatus,
            'reversal' => $reversed->last(),
            'corrections' => $reversed->map(fn (Payment $reversal): array => [
                'date' => $reversal->external_refund_at ?? $reversal->paid_at,
                'amount' => (string) $reversal->amount,
                'reason' => $reversal->reversal_reason,
                'reference' => $reversal->provider_reference,
                'authority' => $reversal->reversal_authority_reference,
            ])->all(),
            'reversed_total' => $reversed->isNotEmpty() ? $this->money->fromCents($reversedCents) : null,
            'net_amount' => $reversed->isNotEmpty() ? $this->money->fromCents(max(0, $paymentCents - $reversedCents)) : null,
            'allocations' => $payment->allocations
                ->sortBy([['sequence', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn (PaymentAllocation $allocation): array => [
                    'target' => filled($allocation->assessmentObligation?->label)
                        ? (string) $allocation->assessmentObligation->label
                        : $allocation->targetLabel(),
                    'amount' => (string) $allocation->amount,
                ])->all(),
            'external_reference' => $this->maskedExternalReference($payment->external_check_reference),
            'disclaimer' => 'This acknowledges a verified posting in TALA. It is not an official receipt or tax document.',
        ];
    }

    private function maskedExternalReference(?string $reference): ?string
    {
        if (blank($reference)) {
            return null;
        }

        return mb_strlen($reference) > 4 ? '••••'.mb_substr($reference, -4) : 'Recorded';
    }
}
