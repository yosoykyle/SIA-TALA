<?php

namespace App\Actions\Finance;

use App\Models\AcademicYear;
use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\Program;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\User;
use App\Support\DecimalMoney;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateFeePlanDraft
{
    public function __construct(private readonly DecimalMoney $money) {}

    /**
     * @param  list<array{code:string,label:string,category?:string,calculation_type?:string,applies_to_year_levels?:?list<int>,new_entrants_only?:bool,amount:string}>  $charges
     * @param  list<array{code:string,label:string,purpose:string,amount?:string,allocation_mode?:string,percentage?:string|null,due_at:string,required_for_enrollment?:bool}>  $obligations
     */
    public function execute(Program $program, Term $term, array $charges, User $actor, array $obligations = []): FeePlan
    {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only Accounting staff may prepare a Fee Plan.');
        }

        return DB::transaction(function () use ($program, $term, $charges, $actor, $obligations): FeePlan {
            Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
            Term::query()->whereKey($term->id)->lockForUpdate()->firstOrFail();

            if ($charges === [] || $obligations === []) {
                throw ValidationException::withMessages(['fee_plan' => 'Add at least one charge and one scheduled payment date before saving this fee plan.']);
            }

            $normalized = $this->normalizeAndValidate(
                $charges,
                $obligations,
                term: $term,
                enforceFutureDueDates: true,
            );

            $version = ((int) FeePlan::query()->where('program_id', $program->id)->where('term_id', $term->id)->lockForUpdate()->max('version')) + 1;
            $plan = FeePlan::query()->create([
                'program_id' => $program->id,
                'term_id' => $term->id,
                'version' => $version,
                'state' => FeePlan::StateDraft,
                'currency' => 'PHP',
                'created_by' => $actor->id,
            ]);

            $this->persistRows($plan, $normalized['charges'], $normalized['obligations']);

            return $plan->load(['charges', 'obligations']);
        }, attempts: 3);
    }

    /**
     * Normalize, validate, and verify schedule consistency for charges and obligations.
     *
     * @param  list<array<string,mixed>>  $charges
     * @param  list<array<string,mixed>>  $obligations
     * @return array{charges:list<array{code:string,label:string,category:?string,calculation_type:string,applies_to_year_levels:?list<int>,new_entrants_only:bool,amount:string}>,obligations:list<array{code:string,label:string,purpose:string,amount:string,allocation_mode:string,percentage:?string,due_at:mixed,required_for_enrollment:bool}>}
     */
    public function normalizeAndValidate(
        array $charges,
        array $obligations,
        string $scheduleErrorKey = 'obligations',
        bool $publishContext = false,
        ?Term $term = null,
        bool $enforceFutureDueDates = false,
        ?FeePlan $exemptPastFromPlan = null,
    ): array {
        $this->validateRows($charges, $obligations, $term, $enforceFutureDueDates, $exemptPastFromPlan);

        $normalizedCharges = [];
        foreach ($charges as $charge) {
            $code = trim((string) ($charge['code'] ?? ''));
            $label = trim((string) ($charge['label'] ?? ''));
            $calculationType = (string) ($charge['calculation_type'] ?? FeePlanCharge::CalculationFixed);
            $rawAmount = str_replace(',', '', trim((string) ($charge['amount'] ?? '')));

            if (! in_array($calculationType, [FeePlanCharge::CalculationFixed, FeePlanCharge::CalculationPerUnit], true)) {
                throw ValidationException::withMessages(['charges' => 'Charge calculation type must be fixed peso or per-unit.']);
            }

            if ($code === '' || $label === '' || $rawAmount === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawAmount) || (float) $rawAmount < 0) {
                throw ValidationException::withMessages(['charges' => 'Each Fee Plan line requires a code, label, and non-negative fixed amount.']);
            }

            $rawYearLevels = $charge['applies_to_year_levels'] ?? null;
            if ($rawYearLevels !== null && $rawYearLevels !== '' && ! is_array($rawYearLevels)) {
                throw ValidationException::withMessages(['charges' => 'Year-level applicability must be a valid list of year levels.']);
            }

            if (is_array($rawYearLevels)) {
                foreach ($rawYearLevels as $rawLevel) {
                    if (! (is_int($rawLevel) || (is_string($rawLevel) && ctype_digit(trim($rawLevel)))) || (int) $rawLevel < 1 || (int) $rawLevel > 8) {
                        throw ValidationException::withMessages(['charges' => 'Selected year levels must be between 1st Year and 8th Year.']);
                    }
                }
            }

            $normalizedCharges[] = [
                'code' => $code,
                'label' => $label,
                'category' => isset($charge['category']) && $charge['category'] !== '' ? (string) $charge['category'] : null,
                'calculation_type' => $calculationType,
                'applies_to_year_levels' => FeePlanCharge::normalizeYearLevels($rawYearLevels),
                'new_entrants_only' => (bool) ($charge['new_entrants_only'] ?? false),
                'amount' => $this->money->normalize($rawAmount),
            ];
        }

        $normalizedObligations = [];
        foreach ($obligations as $obligation) {
            $code = trim((string) ($obligation['code'] ?? ''));
            $label = trim((string) ($obligation['label'] ?? ''));
            $purpose = trim((string) ($obligation['purpose'] ?? ''));
            $dueAt = $obligation['due_at'] ?? null;
            $allocationMode = (string) ($obligation['allocation_mode'] ?? FeePlanObligation::AllocationFixed);

            if (! in_array($allocationMode, [
                FeePlanObligation::AllocationFixed,
                FeePlanObligation::AllocationPercentage,
                FeePlanObligation::AllocationBalance,
            ], true)) {
                throw ValidationException::withMessages(['obligations' => 'Each scheduled payment must use fixed, percentage, or balance allocation.']);
            }

            if ($code === '' || $label === '' || $purpose === '' || blank($dueAt)) {
                throw ValidationException::withMessages(['obligations' => 'Each scheduled payment requires a name, due date and time, and non-negative amount.']);
            }

            $amount = '0.00';
            $percentage = null;

            if ($allocationMode === FeePlanObligation::AllocationFixed) {
                $rawAmount = str_replace(',', '', trim((string) ($obligation['amount'] ?? '')));
                if ($rawAmount === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawAmount) || (float) $rawAmount < 0) {
                    throw ValidationException::withMessages(['obligations' => 'Each scheduled payment requires a name, due date and time, and non-negative amount.']);
                }
                $amount = $this->money->normalize($rawAmount);
            } elseif ($allocationMode === FeePlanObligation::AllocationPercentage) {
                $rawPercentage = str_replace(',', '', trim((string) ($obligation['percentage'] ?? '')));
                if ($rawPercentage === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawPercentage) || (float) $rawPercentage <= 0 || (float) $rawPercentage > 100) {
                    throw ValidationException::withMessages(['obligations' => 'Percentage payment installments must specify a percentage greater than 0 and up to 100.']);
                }
                $percentage = number_format((float) $rawPercentage, 2, '.', '');
            }

            $normalizedObligations[] = [
                'code' => $code,
                'label' => $label,
                'purpose' => $purpose,
                'amount' => $amount,
                'allocation_mode' => $allocationMode,
                'percentage' => $percentage,
                'due_at' => $dueAt,
                'required_for_enrollment' => (bool) ($obligation['required_for_enrollment'] ?? false),
            ];
        }

        $this->validateSchedule($normalizedCharges, $normalizedObligations, $scheduleErrorKey, $publishContext);

        return [
            'charges' => $normalizedCharges,
            'obligations' => $normalizedObligations,
        ];
    }

    /**
     * Validate charge/obligation schedule rules for both fixed-only and variable/per-unit plans.
     *
     * @param  list<array<string,mixed>>  $charges
     * @param  list<array<string,mixed>>  $obligations
     */
    public function validateSchedule(array $charges, array $obligations, string $errorKey = 'obligations', bool $publishContext = false): void
    {
        $hasPerUnit = collect($charges)->contains(
            fn (array $row): bool => ($row['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit,
        );
        $hasScopedCharges = collect($charges)->contains(
            fn (array $row): bool => (bool) ($row['new_entrants_only'] ?? false)
                || FeePlanCharge::normalizeYearLevels($row['applies_to_year_levels'] ?? null) !== null,
        );
        $hasPercentage = collect($obligations)->contains(
            fn (array $row): bool => ($row['allocation_mode'] ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationPercentage,
        );
        $hasBalance = collect($obligations)->contains(
            fn (array $row): bool => ($row['allocation_mode'] ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationBalance,
        );
        $usesVariableSchedule = $hasPercentage || $hasBalance;

        if (! $hasPerUnit && ! $hasScopedCharges && ! $usesVariableSchedule) {
            $chargeCents = collect($charges)->sum(fn (array $row): int => $this->money->toCents((string) $row['amount']));
            $obligationCents = collect($obligations)->sum(fn (array $row): int => $this->money->toCents((string) $row['amount']));

            if ($chargeCents !== $obligationCents) {
                $message = $publishContext
                    ? 'Payment amounts must add up exactly to the total charges.'
                    : 'Scheduled payment amounts must add up to the exact total charges.';

                throw ValidationException::withMessages([$errorKey => $message]);
            }

            return;
        }

        if (($hasPerUnit || $hasScopedCharges) && ! $usesVariableSchedule) {
            throw ValidationException::withMessages([
                $errorKey => $hasPerUnit
                    ? 'Add a Remaining balance payment (or Percentage payments totaling 100%) so each student’s total bill is fully covered as enrolled units vary.'
                    : 'Add a Remaining balance payment (or Percentage payments totaling 100%) so each student’s total bill is fully covered across year levels and entrant statuses.',
            ]);
        }

        $percentageBasisPoints = 0;

        foreach ($obligations as $row) {
            $mode = (string) ($row['allocation_mode'] ?? FeePlanObligation::AllocationFixed);

            if ($mode === FeePlanObligation::AllocationPercentage) {
                $rawPercentage = str_replace(',', '', trim((string) ($row['percentage'] ?? '')));
                if ($rawPercentage === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawPercentage) || (float) $rawPercentage <= 0 || (float) $rawPercentage > 100) {
                    throw ValidationException::withMessages([
                        $errorKey => 'Percentage payments must be greater than 0% and up to 100%.',
                    ]);
                }

                $percentageBasisPoints += (int) round(((float) $rawPercentage) * 100);
            }
        }

        if (! $hasBalance && $hasPercentage && $percentageBasisPoints !== 10000) {
            throw ValidationException::withMessages([
                $errorKey => 'Percentage payments must total 100% when no Remaining balance payment is included.',
            ]);
        }

        if ($hasBalance && $hasPercentage && $percentageBasisPoints >= 10000) {
            throw ValidationException::withMessages([
                $errorKey => 'Percentage payments must total less than 100% when a Remaining balance payment is included.',
            ]);
        }
    }

    /**
     * Enforce the mid-term regulatory charge lock by ensuring charges and payment structure
     * remain identical to the active Published Fee Plan (only due_at dates may change).
     *
     * @param  list<array<string, mixed>>  $charges
     * @param  list<array<string, mixed>>  $obligations
     */
    public function assertLockedChargesUnchanged(
        FeePlan $publishedBaseline,
        array $charges,
        array $obligations,
        string $errorKey = 'charges',
    ): void {
        $publishedBaseline->loadMissing(['charges', 'obligations', 'term']);

        $baselineCharges = $publishedBaseline->charges
            ->values()
            ->map(fn (FeePlanCharge $charge): array => [
                'label' => trim((string) $charge->label),
                'calculation_type' => $charge->calculation_type ?? FeePlanCharge::CalculationFixed,
                'applies_to_year_levels' => FeePlanCharge::normalizeYearLevels($charge->applies_to_year_levels),
                'new_entrants_only' => (bool) $charge->new_entrants_only,
                'amount_cents' => $this->money->toCents((string) $charge->amount),
            ])->all();

        $submittedCharges = collect($charges)
            ->values()
            ->map(fn (array $charge): array => [
                'label' => trim((string) ($charge['label'] ?? '')),
                'calculation_type' => ($charge['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit
                    ? FeePlanCharge::CalculationPerUnit
                    : FeePlanCharge::CalculationFixed,
                'applies_to_year_levels' => FeePlanCharge::normalizeYearLevels($charge['applies_to_year_levels'] ?? null),
                'new_entrants_only' => (bool) ($charge['new_entrants_only'] ?? false),
                'amount_cents' => $this->money->toCents((string) ($charge['amount'] ?? '0.00')),
            ])->all();

        if ($baselineCharges !== $submittedCharges) {
            throw ValidationException::withMessages([
                $errorKey => 'Tuition and fee charges are locked because classes for this term have already started (BP Blg. 232 §42; CHED CMO No. 40, s. 2008 Art. XXV §127; CMO No. 3, s. 2012). Only payment due dates may be changed.',
            ]);
        }

        $baselineObligations = $publishedBaseline->obligations
            ->values()
            ->map(fn (FeePlanObligation $obligation): array => [
                'label' => trim((string) $obligation->label),
                'allocation_mode' => $obligation->allocation_mode ?? FeePlanObligation::AllocationFixed,
                'amount_cents' => ($obligation->allocation_mode ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationFixed
                    ? $this->money->toCents((string) $obligation->amount)
                    : 0,
                'percentage' => ($obligation->allocation_mode ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationPercentage && $obligation->percentage !== null
                    ? number_format((float) $obligation->percentage, 2, '.', '')
                    : null,
                'required_for_enrollment' => (bool) $obligation->required_for_enrollment,
            ])->all();

        $submittedObligations = collect($obligations)
            ->values()
            ->map(function (array $obligation): array {
                $mode = (string) ($obligation['allocation_mode'] ?? FeePlanObligation::AllocationFixed);

                return [
                    'label' => trim((string) ($obligation['label'] ?? '')),
                    'allocation_mode' => $mode,
                    'amount_cents' => $mode === FeePlanObligation::AllocationFixed
                        ? $this->money->toCents((string) ($obligation['amount'] ?? '0.00'))
                        : 0,
                    'percentage' => $mode === FeePlanObligation::AllocationPercentage && filled($obligation['percentage'] ?? null)
                        ? number_format((float) str_replace(',', '', (string) $obligation['percentage']), 2, '.', '')
                        : null,
                    'required_for_enrollment' => (bool) ($obligation['required_for_enrollment'] ?? false),
                ];
            })->all();

        if ($baselineObligations !== $submittedObligations) {
            throw ValidationException::withMessages([
                $errorKey === 'fee_plan' ? 'fee_plan' : 'obligations' => 'Payment amounts and installment structure are locked because classes for this term have already started (BP Blg. 232 §42; CHED CMO No. 40, s. 2008 Art. XXV §127; CMO No. 3, s. 2012). Only payment due dates may be adjusted.',
            ]);
        }
    }

    /**
     * Persist normalized charges and obligations onto a FeePlan.
     *
     * @param  list<array{code:string,label:string,category:?string,calculation_type:string,applies_to_year_levels?:?list<int>,new_entrants_only?:bool,amount:string}>  $charges
     * @param  list<array{code:string,label:string,purpose:string,amount:string,allocation_mode:string,percentage:?string,due_at:mixed,required_for_enrollment:bool}>  $obligations
     */
    public function persistRows(FeePlan $plan, array $charges, array $obligations): void
    {
        foreach ($charges as $index => $charge) {
            FeePlanCharge::query()->create([
                'fee_plan_id' => $plan->id,
                'sequence' => $index + 1,
                'code' => $charge['code'],
                'label' => $charge['label'],
                'category' => $charge['category'],
                'calculation_type' => $charge['calculation_type'],
                'applies_to_year_levels' => $charge['applies_to_year_levels'] ?? null,
                'new_entrants_only' => (bool) ($charge['new_entrants_only'] ?? false),
                'amount' => $charge['amount'],
            ]);
        }

        foreach ($obligations as $index => $obligation) {
            FeePlanObligation::query()->create([
                'fee_plan_id' => $plan->id,
                'sequence' => $index + 1,
                'code' => $obligation['code'],
                'label' => $obligation['label'],
                'purpose' => $obligation['purpose'],
                'amount' => $obligation['amount'],
                'allocation_mode' => $obligation['allocation_mode'],
                'percentage' => $obligation['percentage'],
                'due_at' => $obligation['due_at'],
                'required_for_enrollment' => $obligation['required_for_enrollment'],
            ]);
        }
    }

    /** @param list<array<string,mixed>> $charges @param list<array<string,mixed>> $obligations */
    public function validateRows(
        array $charges,
        array $obligations,
        ?Term $term = null,
        bool $enforceFutureDueDates = false,
        ?FeePlan $exemptPastFromPlan = null,
    ): void {
        foreach (['charges' => $charges, 'obligations' => $obligations] as $key => $rows) {
            if (collect($rows)->map(fn (array $row): string => mb_strtolower(trim((string) ($row['code'] ?? ''))))->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages([$key => 'Use a different code for each '.($key === 'charges' ? 'charge' : 'scheduled payment').'.']);
            }
        }
        Validator::make(
            ['obligations' => $obligations],
            ['obligations.*.due_at' => ['required', 'date']],
            [
                'obligations.*.due_at.required' => 'Payment due date and time is required.',
                'obligations.*.due_at.date' => 'Enter a valid payment due date and time.',
            ],
        )->validate();

        $todayUtc = DisplayDate::startOfDisplayDayUtc(DisplayDate::today());
        $termWindow = $term instanceof Term ? self::termDateWindow($term) : null;
        if ($exemptPastFromPlan instanceof FeePlan) {
            $exemptPastFromPlan->loadMissing(['obligations', 'supersedes.obligations']);
        }
        $previous = null;

        foreach ($obligations as $obligation) {
            $dueAt = DisplayDate::parseStoredDateTimeUtc($obligation['due_at']);
            if ($dueAt === null) {
                throw ValidationException::withMessages(['obligations' => 'Enter a valid payment due date and time.']);
            }
            $exemptPastRow = false;
            if ($enforceFutureDueDates && $exemptPastFromPlan instanceof FeePlan && $todayUtc !== null) {
                $code = trim((string) ($obligation['code'] ?? ''));
                if ($code !== '') {
                    $existing = $exemptPastFromPlan->obligations->firstWhere('code', $code)
                        ?? $exemptPastFromPlan->supersedes?->obligations->firstWhere('code', $code);
                    if ($existing instanceof FeePlanObligation && $existing->due_at !== null) {
                        $existingUtc = CarbonImmutable::instance($existing->due_at)->utc();
                        if ($existingUtc->lessThan($todayUtc)
                            && $dueAt->format('Y-m-d H:i') === $existingUtc->format('Y-m-d H:i')) {
                            $exemptPastRow = true;
                        }
                    }
                }
            }
            if ($enforceFutureDueDates && ! $exemptPastRow && $todayUtc !== null && $dueAt->lessThan($todayUtc)) {
                throw ValidationException::withMessages([
                    'obligations' => 'Payment due dates on a new fee plan cannot be in the past (before '.DisplayDate::today()->format('M j, Y').').',
                ]);
            }
            if ($termWindow !== null) {
                if ($termWindow['start'] !== null && $dueAt->lessThan($termWindow['start']->startOfDay()->utc())) {
                    throw ValidationException::withMessages([
                        'obligations' => 'Payment due dates cannot fall before the parent term/academic year window ('.$termWindow['start']->format('M j, Y').').',
                    ]);
                }
                if ($termWindow['end'] !== null && $dueAt->greaterThan($termWindow['end']->endOfDay()->utc())) {
                    throw ValidationException::withMessages([
                        'obligations' => 'Payment due dates cannot extend past the parent term/academic year window ('.$termWindow['end']->format('M j, Y').').',
                    ]);
                }
            }
            if ($previous !== null && $dueAt->lessThan($previous)) {
                throw ValidationException::withMessages(['obligations' => 'Keep payment due dates in chronological order, starting with the enrollment payment.']);
            }
            $previous = $dueAt;
        }
    }

    /**
     * Resolve the valid Manila calendar window [start, end] for a Fee Plan under a Term.
     *
     * @return array{start: ?CarbonImmutable, end: ?CarbonImmutable}
     */
    public static function termDateWindow(Term $term): array
    {
        $term->loadMissing([
            'academicYear',
            'calendarPackages' => fn ($query) => $query
                ->where('state', TermCalendarPackage::StateActive)
                ->with('windows'),
        ]);

        $academicYear = $term->academicYear;
        $termStart = DisplayDate::parseDate($term->starts_on);
        $termEnd = DisplayDate::parseDate($term->ends_on);
        $ayStart = ($academicYear instanceof AcademicYear) ? DisplayDate::parseDate($academicYear->starts_on) : null;
        $ayEnd = ($academicYear instanceof AcademicYear) ? DisplayDate::parseDate($academicYear->ends_on) : null;

        $enrollmentWindow = $term->calendarPackages
            ->first()?->windows
            ->firstWhere('window_type', TermCalendarWindow::TypeEnrollment);
        $enrollmentOpensOn = $enrollmentWindow !== null ? DisplayDate::parseDate($enrollmentWindow->opens_on) : null;

        $termInAcademicYear = $ayStart !== null
            && $ayEnd !== null
            && $termStart !== null
            && $termEnd !== null
            && $termStart->betweenIncluded($ayStart, $ayEnd)
            && $termEnd->betweenIncluded($ayStart, $ayEnd);

        if ($termInAcademicYear) {
            $start = $enrollmentOpensOn !== null && $enrollmentOpensOn->lt($ayStart)
                ? $enrollmentOpensOn
                : $ayStart;

            return ['start' => $start, 'end' => $ayEnd];
        }

        $fallbackStart = match (true) {
            $termStart !== null && $enrollmentOpensOn !== null => $termStart->min($enrollmentOpensOn),
            $termStart !== null => $termStart->subMonth(),
            default => $enrollmentOpensOn,
        };

        return ['start' => $fallbackStart, 'end' => $termEnd];
    }
}
