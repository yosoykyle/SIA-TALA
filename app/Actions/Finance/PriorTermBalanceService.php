<?php

namespace App\Actions\Finance;

use App\Models\Assessment;
use App\Models\Enrollment;
use App\Models\FinancialAccommodation;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\DecimalMoney;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Evaluates unpaid prior-term TermAccount balances and active/pending Promissory Notes (#94).
 *
 * Strictly RA 11984 compliant: only gates next-term enrollment (never login, current-term classes,
 * examinations, or grade viewing) while preserving clean per-term ledgers.
 */
class PriorTermBalanceService
{
    public function __construct(
        private readonly TermAccountProjection $projection,
        private readonly DecimalMoney $money,
    ) {}

    /**
     * @return array{
     *     has_unpaid_balance: bool,
     *     total_unpaid: string,
     *     accounts: list<array{
     *         account: TermAccount,
     *         term_id: int,
     *         term_label: string,
     *         academic_year_label: ?string,
     *         remaining_balance: string,
     *         current_due: string,
     *         position: array<string, mixed>,
     *         promissory_note: ?FinancialAccommodation,
     *         declined_promissory_note: ?FinancialAccommodation,
     *         declined_reason: ?string
     *     }>,
     *     active_promissory_note: ?FinancialAccommodation,
     *     pending_promissory_note: ?FinancialAccommodation,
     *     latest_declined_promissory_note: ?FinancialAccommodation,
     *     latest_declined_reason: ?string,
     *     blocks_enrollment: bool
     * }
     */
    public function forStudent(StudentProfile $student, Term|int|null $excludeTerm = null, ?User $loadedUser = null): array
    {
        if ($student->user_id === null) {
            return $this->emptySummary();
        }

        $excludeTermId = $excludeTerm instanceof Term ? $excludeTerm->id : $excludeTerm;
        $user = $loadedUser ?? ($student->relationLoaded('user') ? $student->user : null);

        if ($user instanceof User && $user->relationLoaded('termAccounts')) {
            $hasOpenPrior = $user->termAccounts->contains(fn (TermAccount $account): bool => $account->state !== TermAccount::StateCleared
                && ($excludeTermId === null || (int) $account->term_id !== (int) $excludeTermId));

            if (! $hasOpenPrior) {
                return $this->emptySummary();
            }
        }

        $accounts = TermAccount::query()
            ->with([
                'term.academicYear',
                'enrollment',
                'assessments' => fn ($query) => $query->where('state', Assessment::StateActive)->latest('version'),
                'assessments.obligations.paymentAllocations.payment',
                'assessments.obligations.coverages',
            ])
            ->where('credential_user_id', $student->user_id)
            ->where('state', '!=', TermAccount::StateCleared)
            ->when($excludeTermId !== null, fn (Builder $query): Builder => $query->where('term_id', '<>', $excludeTermId))
            ->orderByDesc('id')
            ->get();

        if ($accounts->isEmpty()) {
            return $this->emptySummary();
        }

        $accommodations = FinancialAccommodation::query()
            ->where('student_profile_id', $student->id)
            ->whereIn('status', [
                FinancialAccommodation::StatusActive,
                FinancialAccommodation::StatusPending,
            ])
            ->latest('id')
            ->get();

        $declinedPns = FinancialAccommodation::query()
            ->where('student_profile_id', $student->id)
            ->where('promissory_required', true)
            ->where('status', FinancialAccommodation::StatusCancelled)
            ->latest('id')
            ->get();

        $declinedReasonsById = [];
        if ($declinedPns->isNotEmpty()) {
            $logs = DB::table('activity_log')
                ->where('subject_type', FinancialAccommodation::class)
                ->whereIn('subject_id', $declinedPns->pluck('id')->all())
                ->where('event', 'financial_accommodation_transitioned')
                ->orderByDesc('id')
                ->get(['subject_id', 'properties']);

            foreach ($logs as $log) {
                $subjectId = (int) $log->subject_id;
                if (array_key_exists($subjectId, $declinedReasonsById)) {
                    continue;
                }
                $props = is_string($log->properties) ? json_decode($log->properties, true) : (array) $log->properties;
                if (is_array($props)
                    && ($props['status_after'] ?? null) === FinancialAccommodation::StatusCancelled
                    && filled($props['reason'] ?? null)) {
                    $declinedReasonsById[$subjectId] = trim((string) $props['reason']);
                }
            }
        }

        $todayString = today(config('app.display_timezone', 'Asia/Manila'))->toDateString();
        $unpaidRows = [];
        $totalUnpaidCents = 0;

        foreach ($accounts as $account) {
            $enrollment = $account->enrollment;
            if ($enrollment instanceof Enrollment && in_array($enrollment->canonical_outcome, Enrollment::cancelledOutcomes(), true)) {
                continue;
            }

            $position = $this->projection->forAccount($account, useLoadedRelations: true);
            if ($position['state'] === 'Unavailable') {
                continue;
            }

            $remaining = (string) ($position['remaining_balance'] ?? '0.00');
            if (! $this->money->greaterThanZero($remaining)) {
                continue;
            }

            $totalUnpaidCents += $this->money->toCents($remaining);
            $termPn = $accommodations->first(function (FinancialAccommodation $item) use ($account, $todayString): bool {
                if ((int) $item->term_id !== (int) $account->term_id) {
                    return false;
                }

                if ($item->status === FinancialAccommodation::StatusActive) {
                    return ($item->effective_from === null || $item->effective_from->toDateString() <= $todayString)
                        && ($item->expires_on === null || $item->expires_on->toDateString() >= $todayString);
                }

                return $item->status === FinancialAccommodation::StatusPending;
            });

            $declinedPn = $termPn instanceof FinancialAccommodation
                ? null
                : $declinedPns->first(fn (FinancialAccommodation $item): bool => (int) $item->term_id === (int) $account->term_id
                    && array_key_exists((int) $item->id, $declinedReasonsById));

            $unpaidRows[] = [
                'account' => $account,
                'term_id' => (int) $account->term_id,
                'term_label' => (string) ($account->term?->label ?? 'Prior Term'),
                'academic_year_label' => $account->term?->academicYear?->label,
                'remaining_balance' => $remaining,
                'current_due' => (string) ($position['current_due'] ?? $remaining),
                'position' => $position,
                'promissory_note' => $termPn,
                'declined_promissory_note' => $declinedPn,
                'declined_reason' => $declinedPn instanceof FinancialAccommodation
                    ? ($declinedReasonsById[(int) $declinedPn->id] ?? null)
                    : null,
            ];
        }

        if ($unpaidRows === []) {
            return $this->emptySummary();
        }

        $activePn = $accommodations->first(fn (FinancialAccommodation $item): bool => $item->status === FinancialAccommodation::StatusActive
            && $item->allows_next_term_enrollment
            && ($item->effective_from === null || $item->effective_from->toDateString() <= $todayString)
            && ($item->expires_on === null || $item->expires_on->toDateString() >= $todayString));

        $pendingPn = $accommodations->first(fn (FinancialAccommodation $item): bool => $item->status === FinancialAccommodation::StatusPending
            && $item->allows_next_term_enrollment);

        $latestDeclinedPn = (! $activePn instanceof FinancialAccommodation && ! $pendingPn instanceof FinancialAccommodation)
            ? collect($unpaidRows)->pluck('declined_promissory_note')->filter()->first()
            : null;
        $latestDeclinedReason = $latestDeclinedPn instanceof FinancialAccommodation
            ? ($declinedReasonsById[(int) $latestDeclinedPn->id] ?? null)
            : null;

        return [
            'has_unpaid_balance' => true,
            'total_unpaid' => $this->money->fromCents($totalUnpaidCents),
            'accounts' => $unpaidRows,
            'active_promissory_note' => $activePn,
            'pending_promissory_note' => $pendingPn,
            'latest_declined_promissory_note' => $latestDeclinedPn,
            'latest_declined_reason' => $latestDeclinedReason,
            'blocks_enrollment' => ! ($activePn instanceof FinancialAccommodation),
        ];
    }

    public function blockingMessage(StudentProfile $student, Term|int|null $targetTerm = null, ?User $loadedUser = null): ?string
    {
        $summary = $this->forStudent($student, $targetTerm, $loadedUser);
        if (! $summary['blocks_enrollment']) {
            return null;
        }

        $termLabels = collect($summary['accounts'])
            ->map(fn (array $row): string => collect([$row['term_label'], $row['academic_year_label']])->filter()->implode(' '))
            ->implode(', ');
        $formatted = 'PHP '.number_format((float) $summary['total_unpaid'], 2);

        if ($summary['pending_promissory_note'] instanceof FinancialAccommodation) {
            return "Enrollment is on hold due to an unpaid prior-term balance of {$formatted} ({$termLabels}). Your Promissory Note request is pending Accounting review, or you may settle the balance online or at the Campus Cashier.";
        }

        if ($summary['latest_declined_promissory_note'] instanceof FinancialAccommodation) {
            return "Enrollment is on hold due to an unpaid prior-term balance of {$formatted} ({$termLabels}). Your previous Promissory Note request was declined by Accounting. You may settle the balance or submit a revised Promissory Note application.";
        }

        return "Enrollment is on hold due to an unpaid prior-term balance of {$formatted} ({$termLabels}). Settle the balance on Fees and payments or apply for a Promissory Note for Accounting approval.";
    }

    /**
     * @return array{
     *     has_unpaid_balance: bool,
     *     total_unpaid: string,
     *     accounts: list<array<string, mixed>>,
     *     active_promissory_note: ?FinancialAccommodation,
     *     pending_promissory_note: ?FinancialAccommodation,
     *     latest_declined_promissory_note: ?FinancialAccommodation,
     *     latest_declined_reason: ?string,
     *     blocks_enrollment: bool
     * }
     */
    private function emptySummary(): array
    {
        return [
            'has_unpaid_balance' => false,
            'total_unpaid' => '0.00',
            'accounts' => [],
            'active_promissory_note' => null,
            'pending_promissory_note' => null,
            'latest_declined_promissory_note' => null,
            'latest_declined_reason' => null,
            'blocks_enrollment' => false,
        ];
    }
}
