<?php

namespace App\Actions\Finance;

use App\Actions\Academics\StudentYearLevelResolver;
use App\Actions\Academics\YearLevelStanding;
use App\Models\AcademicYear;
use App\Models\CurriculumEntry;
use App\Models\CurriculumVersion;
use App\Models\Enrollment;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\Program;
use App\Models\RegistrationCreditEvaluation;
use App\Models\Term;
use App\Support\DecimalMoney;
use Illuminate\Support\Collection;

class FeePlanCalculator
{
    public function __construct(private readonly DecimalMoney $money) {}

    /**
     * Determine whether a charge line uses per-unit rate calculation.
     *
     * @param  array<string, mixed>|FeePlanCharge  $charge
     */
    public function isPerUnitCharge(array|FeePlanCharge $charge): bool
    {
        if ($charge instanceof FeePlanCharge) {
            return $charge->isPerUnit();
        }

        return ($charge['calculation_type'] ?? FeePlanCharge::CalculationFixed) === FeePlanCharge::CalculationPerUnit;
    }

    /**
     * Sum all fixed-amount charges in cents.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanCharge>  $charges
     */
    public function fixedChargesTotalCents(iterable $charges): int
    {
        $total = 0;

        foreach ($charges as $charge) {
            if ($this->isPerUnitCharge($charge)) {
                continue;
            }

            $total += $this->toCentsSafe($this->chargeField($charge, 'amount'));
        }

        return $total;
    }

    /**
     * Sum all per-unit charge rates in cents.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanCharge>  $charges
     */
    public function perUnitRateTotalCents(iterable $charges): int
    {
        $total = 0;

        foreach ($charges as $charge) {
            if (! $this->isPerUnitCharge($charge)) {
                continue;
            }

            $total += $this->toCentsSafe($this->chargeField($charge, 'amount'));
        }

        return $total;
    }

    /**
     * Determine whether any charge line restricts applicability by year level or new-entrant status.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanCharge>  $charges
     */
    public function hasScopedCharges(iterable $charges): bool
    {
        foreach ($charges as $charge) {
            if ((bool) $this->chargeField($charge, 'new_entrants_only')) {
                return true;
            }

            if (FeePlanCharge::normalizeYearLevels($this->chargeField($charge, 'applies_to_year_levels')) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a charge line applies to the given curriculum year level and entrant cohort.
     *
     * @param  array<string, mixed>|FeePlanCharge  $charge
     */
    public function chargeAppliesToCohort(array|FeePlanCharge $charge, ?int $yearLevel, bool $isNewEntrant): bool
    {
        if ($charge instanceof FeePlanCharge) {
            return $charge->appliesToCohort($yearLevel, $isNewEntrant);
        }

        if ((bool) ($charge['new_entrants_only'] ?? false) && ! $isNewEntrant) {
            return false;
        }

        $allowedLevels = FeePlanCharge::normalizeYearLevels($charge['applies_to_year_levels'] ?? null);
        if ($allowedLevels === null) {
            return true;
        }

        return $yearLevel !== null && in_array($yearLevel, $allowedLevels, true);
    }

    /**
     * Filter charge lines to those applicable for a specific year level and entrant cohort.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanCharge>  $charges
     * @return list<array<string, mixed>|FeePlanCharge>
     */
    public function filterChargesForCohort(iterable $charges, ?int $yearLevel, bool $isNewEntrant): array
    {
        $filtered = [];

        foreach ($charges as $charge) {
            if ($this->chargeAppliesToCohort($charge, $yearLevel, $isNewEntrant)) {
                $filtered[] = $charge;
            }
        }

        return $filtered;
    }

    /**
     * Resolve a student's curriculum year level for an enrollment using YearLevelStanding::highest().
     *
     * Collects curriculum year levels from the current reserved proposal items (or active course
     * enrollments when no proposal items exist) and returns the highest parsed curriculum year level.
     */
    public function resolveEnrollmentYearLevel(Enrollment $enrollment): ?int
    {
        $enrollment->loadMissing([
            'currentProposalVersion.items.termOffering.curriculumEntry',
            'currentProposalVersion.items.section.termOffering.curriculumEntry',
            'courseEnrollments.termOffering.curriculumEntry',
        ]);

        $levels = [];
        $proposalItems = $enrollment->currentProposalVersion?->items ?? collect();

        foreach ($proposalItems as $item) {
            $level = $item->termOffering?->curriculumEntry?->year_level
                ?? $item->section?->termOffering?->curriculumEntry?->year_level;
            if ($level !== null) {
                $levels[] = $level;
            }
        }

        if ($levels === []) {
            foreach ($enrollment->courseEnrollments as $courseEnrollment) {
                $level = $courseEnrollment->termOffering?->curriculumEntry?->year_level;
                if ($level !== null) {
                    $levels[] = $level;
                }
            }
        }

        if ($enrollment->studentProfile !== null) {
            return app(StudentYearLevelResolver::class)
                ->forStudent($enrollment->studentProfile, $levels)['year_number'];
        }

        $creditEvaluation = RegistrationCreditEvaluation::query()
            ->where('enrollment_id', $enrollment->id)
            ->latest('id')
            ->first();

        if ($creditEvaluation instanceof RegistrationCreditEvaluation) {
            return StudentYearLevelResolver::resolveYearNumberForEvaluation($creditEvaluation);
        }

        return YearLevelStanding::highest($levels);
    }

    /**
     * Determine whether an enrollment represents a new entrant (first-term intake) rather than a continuing student.
     *
     * Rule:
     * 1. A learner who already has any other OfficiallyEnrolled case (or recorded official enrollment
     *    timestamp) in a different term is always a continuing student (`false`), even if an application
     *    link exists.
     * 2. Otherwise, an enrollment linked to an AdmissionApplication (`admission_application_id !== null`)
     *    is treated as a new entrant (`true`), covering both pre-student applicants and first-term cases
     *    finalized via Clinic 4.
     * 3. When no AdmissionApplication is linked, a StudentProfile whose `entry_term_id` equals the
     *    enrollment's `term_id` is a new entrant (`true`); continuing students without an entry-term
     *    match or with `entry_term_id === null` resolve to `false`.
     */
    public function isNewEntrantForEnrollment(Enrollment $enrollment): bool
    {
        $enrollment->loadMissing('studentProfile');

        $hasPriorEnrolledTerm = Enrollment::query()
            ->where('id', '!=', $enrollment->id)
            ->where('term_id', '!=', $enrollment->term_id)
            ->where(function ($query) use ($enrollment): void {
                if ($enrollment->credential_user_id !== null) {
                    $query->where('credential_user_id', $enrollment->credential_user_id);
                }

                if ($enrollment->student_profile_id !== null) {
                    if ($enrollment->credential_user_id !== null) {
                        $query->orWhere('student_profile_id', $enrollment->student_profile_id);
                    } else {
                        $query->where('student_profile_id', $enrollment->student_profile_id);
                    }
                }
            })
            ->where(function ($query): void {
                $query->where('canonical_outcome', Enrollment::OutcomeOfficiallyEnrolled)
                    ->orWhereNotNull('officially_enrolled_at');
            })
            ->exists();

        if ($hasPriorEnrolledTerm) {
            return false;
        }

        if ($enrollment->admission_application_id !== null) {
            return true;
        }

        $entryTermId = $enrollment->studentProfile?->entry_term_id;

        return $entryTermId !== null && (int) $entryTermId === (int) $enrollment->term_id;
    }

    /**
     * Materialize fixed and per-unit charges for a concrete unit count, optionally scoped by cohort.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanCharge>  $charges
     * @return list<array{id?:int|null,code:string,label:string,category?:?string,calculation_type:string,quantity:string,rate:string,amount:string,line_type:string}>
     */
    public function materializeChargesForUnits(
        iterable $charges,
        float|int|string $units,
        ?int $yearLevel = null,
        ?bool $isNewEntrant = null,
    ): array {
        $scopedCharges = ($yearLevel !== null || $isNewEntrant !== null)
            ? $this->filterChargesForCohort($charges, $yearLevel, $isNewEntrant ?? false)
            : $charges;

        $unitsFloat = max(0.0, (float) $units);
        $formattedUnits = $this->formatUnitCount($unitsFloat);
        $unitNoun = $formattedUnits === '1' ? 'unit' : 'units';
        $result = [];

        foreach ($scopedCharges as $charge) {
            $rawId = $this->chargeField($charge, 'id');
            $hasId = $charge instanceof FeePlanCharge || (is_array($charge) && array_key_exists('id', $charge));
            $code = trim((string) ($this->chargeField($charge, 'code') ?? ''));
            $rawLabel = trim((string) ($this->chargeField($charge, 'label') ?? ''));
            $category = $this->chargeField($charge, 'category');
            $rateCents = max(0, $this->toCentsSafe($this->chargeField($charge, 'amount')));

            if ($this->isPerUnitCharge($charge)) {
                $amountCents = (int) round($rateCents * $unitsFloat);
                $rate = $this->money->fromCents($rateCents);
                $amount = $this->money->fromCents($amountCents);
                $rateFormatted = number_format($rateCents / 100, 2, '.', ',');
                $baseLabel = $this->stripPerUnitSuffix($rawLabel);
                $baseLabel = $baseLabel !== '' ? $baseLabel : 'Tuition Fee';
                $label = str_contains($baseLabel, '@ PHP')
                    ? $baseLabel
                    : "{$baseLabel} ({$formattedUnits} {$unitNoun} @ PHP {$rateFormatted}/unit)";

                $row = [
                    'code' => $code,
                    'label' => $label,
                    'category' => $category !== null ? (string) $category : null,
                    'calculation_type' => FeePlanCharge::CalculationPerUnit,
                    'quantity' => number_format($unitsFloat, 4, '.', ''),
                    'rate' => $rate,
                    'amount' => $amount,
                    'line_type' => 'per_unit',
                ];
            } else {
                $formattedAmount = $this->money->fromCents($rateCents);
                $row = [
                    'code' => $code,
                    'label' => $rawLabel,
                    'category' => $category !== null ? (string) $category : null,
                    'calculation_type' => FeePlanCharge::CalculationFixed,
                    'quantity' => '1.0000',
                    'rate' => $formattedAmount,
                    'amount' => $formattedAmount,
                    'line_type' => 'fixed',
                ];
            }

            if ($hasId) {
                $row = ['id' => $rawId !== null ? (int) $rawId : null, ...$row];
            }

            $result[] = $row;
        }

        return $result;
    }

    /**
     * Materialize applicable charges for a concrete Enrollment by resolving its year level and entrant status.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanCharge>  $charges
     * @return list<array{id?:int|null,code:string,label:string,category?:?string,calculation_type:string,quantity:string,rate:string,amount:string,line_type:string}>
     */
    public function materializeChargesForEnrollment(
        iterable $charges,
        Enrollment $enrollment,
        float|int|string|null $units = null,
    ): array {
        $enrollment->loadMissing('currentProposalVersion.items');
        $resolvedUnits = $units ?? (float) ($enrollment->currentProposalVersion?->items->sum('units_snapshot') ?? 0);
        $yearLevel = $this->resolveEnrollmentYearLevel($enrollment);
        $isNewEntrant = $this->isNewEntrantForEnrollment($enrollment);

        return $this->materializeChargesForUnits($charges, $resolvedUnits, $yearLevel, $isNewEntrant);
    }

    /**
     * Materialize payment obligations so that allocated amounts always sum to $totalCents.
     *
     * Allocation order for variable schedules:
     * 1. Fixed obligations are allocated first in sequence order (each capped at remaining cents).
     * 2. Percentage obligations apply against the remaining balance after fixed obligations
     *    (when no balance rows exist, the last percentage row absorbs rounding remainder).
     * 3. Remaining balance obligations split whatever remains evenly, with the final balance
     *    row(s) absorbing any 1-cent rounding remainder so sum(amount_cents) === $totalCents.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanObligation>  $obligations
     * @return list<array{sequence:int,code:string,label:string,purpose:string,allocation_mode:string,percentage:?string,amount:string,due_at:mixed,required_for_enrollment:bool}>
     */
    public function materializeObligationsForTotal(iterable $obligations, int $totalCents): array
    {
        $rows = [];
        foreach ($obligations as $obligation) {
            $rows[] = $obligation;
        }

        if ($rows === []) {
            return [];
        }

        $targetTotalCents = max(0, $totalCents);
        $allocatedCents = array_fill(0, count($rows), 0);
        $modes = [];
        $fixedAmounts = [];
        $percentageBasisPoints = [];

        foreach ($rows as $index => $row) {
            $mode = (string) ($this->obligationField($row, 'allocation_mode') ?? FeePlanObligation::AllocationFixed);
            if (! in_array($mode, [
                FeePlanObligation::AllocationFixed,
                FeePlanObligation::AllocationPercentage,
                FeePlanObligation::AllocationBalance,
            ], true)) {
                $mode = FeePlanObligation::AllocationFixed;
            }

            $modes[$index] = $mode;
            $fixedAmounts[$index] = max(0, $this->toCentsSafe($this->obligationField($row, 'amount')));
            $percentageBasisPoints[$index] = $mode === FeePlanObligation::AllocationPercentage
                ? max(0, $this->percentageToBasisPoints($this->obligationField($row, 'percentage')))
                : 0;
        }

        $usesVariableMode = in_array(FeePlanObligation::AllocationPercentage, $modes, true)
            || in_array(FeePlanObligation::AllocationBalance, $modes, true);

        if (! $usesVariableMode) {
            $fixedSum = array_sum($fixedAmounts);
            if ($fixedSum === $targetTotalCents) {
                $allocatedCents = $fixedAmounts;
            } elseif ($fixedSum > $targetTotalCents) {
                $remaining = $targetTotalCents;
                foreach ($fixedAmounts as $index => $cents) {
                    $take = min($cents, $remaining);
                    $allocatedCents[$index] = $take;
                    $remaining -= $take;
                }
            } else {
                $allocatedCents = $fixedAmounts;
                $lastIndex = array_key_last($allocatedCents);
                if ($lastIndex !== null) {
                    $allocatedCents[$lastIndex] += ($targetTotalCents - $fixedSum);
                }
            }
        } else {
            $remaining = $targetTotalCents;

            foreach ($modes as $index => $mode) {
                if ($mode !== FeePlanObligation::AllocationFixed) {
                    continue;
                }

                $take = min($fixedAmounts[$index], $remaining);
                $allocatedCents[$index] = $take;
                $remaining -= $take;
            }

            $percentageBaseCents = $remaining;
            $percentageIndices = array_keys(array_filter(
                $modes,
                fn (string $mode): bool => $mode === FeePlanObligation::AllocationPercentage,
            ));
            $balanceIndices = array_keys(array_filter(
                $modes,
                fn (string $mode): bool => $mode === FeePlanObligation::AllocationBalance,
            ));

            $lastPercentageIndex = $percentageIndices !== [] ? end($percentageIndices) : null;
            foreach ($percentageIndices as $index) {
                if ($balanceIndices === [] && $index === $lastPercentageIndex) {
                    $allocatedCents[$index] = $remaining;
                    $remaining = 0;

                    continue;
                }

                $computed = intdiv($percentageBaseCents * $percentageBasisPoints[$index] + 5000, 10000);
                $take = min($computed, $remaining);
                $allocatedCents[$index] = $take;
                $remaining -= $take;
            }

            $balanceCount = count($balanceIndices);
            if ($balanceCount > 0) {
                $perBalance = intdiv($remaining, $balanceCount);
                $remainder = $remaining % $balanceCount;

                foreach ($balanceIndices as $position => $index) {
                    $extra = $position >= ($balanceCount - $remainder) ? 1 : 0;
                    $allocatedCents[$index] = $perBalance + $extra;
                }
            }
        }

        $result = [];
        foreach ($rows as $index => $row) {
            $mode = $modes[$index];
            $rawSequence = $this->obligationField($row, 'sequence');
            $rawPct = $this->obligationField($row, 'percentage');

            $result[] = [
                'sequence' => $rawSequence !== null ? (int) $rawSequence : ($index + 1),
                'code' => trim((string) ($this->obligationField($row, 'code') ?? '')),
                'label' => trim((string) ($this->obligationField($row, 'label') ?? '')),
                'purpose' => trim((string) ($this->obligationField($row, 'purpose') ?? ($index === 0 ? 'Enrollment' : 'TermPayment'))),
                'allocation_mode' => $mode,
                'percentage' => $mode === FeePlanObligation::AllocationPercentage && is_numeric($rawPct)
                    ? number_format((float) $rawPct, 2, '.', '')
                    : null,
                'amount' => $this->money->fromCents($allocatedCents[$index]),
                'due_at' => $this->obligationField($row, 'due_at'),
                'required_for_enrollment' => (bool) ($this->obligationField($row, 'required_for_enrollment') ?? false),
            ];
        }

        return $result;
    }

    /**
     * Compute estimated charges and obligations per program year level from assigned curriculum entries.
     *
     * @param  iterable<int|string, array<string, mixed>|FeePlanCharge>  $charges
     * @param  iterable<int|string, array<string, mixed>|FeePlanObligation>  $obligations
     * @return list<array{
     *     year_level:int,
     *     year_label:string,
     *     batch_label:?string,
     *     curriculum_name:?string,
     *     units:float,
     *     units_label:string,
     *     per_unit_cents:int,
     *     fixed_cents:int,
     *     total_cents:int,
     *     charges:list<array<string,mixed>>,
     *     obligations:list<array<string,mixed>>,
     *     has_new_entrant_difference:bool,
     *     new_entrant:?array{
     *         per_unit_cents:int,
     *         fixed_cents:int,
     *         total_cents:int,
     *         charges:list<array<string,mixed>>,
     *         obligations:list<array<string,mixed>>
     *     },
     *     missing_curriculum:bool
     * }>
     */
    public function yearLevelBreakdowns(?int $programId, ?int $termId, iterable $charges, iterable $obligations = []): array
    {
        if ($programId === null || $termId === null) {
            return [];
        }

        $program = Program::query()->find($programId);
        $term = Term::query()->with('academicYear')->find($termId);
        if (! $program instanceof Program || ! $term instanceof Term) {
            return [];
        }

        $chargeList = [];
        foreach ($charges as $charge) {
            $chargeList[] = $charge;
        }

        $obligationList = [];
        foreach ($obligations as $obligation) {
            $obligationList[] = $obligation;
        }

        $hasNewEntrantOnly = collect($chargeList)->contains(
            fn (array|FeePlanCharge $charge): bool => (bool) $this->chargeField($charge, 'new_entrants_only'),
        );

        $durationYears = max(1, min(8, (int) ($program->duration_years ?: 3)));
        $termStartYear = $term->academicYear instanceof AcademicYear
            ? CurriculumVersion::extractAcademicYearStart($term->academicYear)
            : null;
        $entriesByCurriculum = [];
        $breakdowns = [];

        for ($yearLevel = 1; $yearLevel <= $durationYears; $yearLevel++) {
            $intakeStartYear = $termStartYear !== null ? $termStartYear - ($yearLevel - 1) : null;
            $curriculum = $intakeStartYear !== null
                ? $program->curriculumForIntakeStartYear($intakeStartYear)
                : $program->curriculumVersions()
                    ->where('state', CurriculumVersion::StateActive)
                    ->latest('id')
                    ->first();

            $batchLabel = $intakeStartYear !== null
                ? sprintf('Batch %d–%s', $intakeStartYear, substr((string) ($intakeStartYear + 1), -2))
                : $curriculum?->batchLabel();

            $units = 0.0;
            $missingCurriculum = ! $curriculum instanceof CurriculumVersion;
            $curriculumName = null;

            if ($curriculum instanceof CurriculumVersion) {
                $curriculumName = filled($curriculum->name)
                    ? (string) $curriculum->name
                    : (string) $curriculum->version_code;

                if (! array_key_exists($curriculum->id, $entriesByCurriculum)) {
                    $entriesByCurriculum[$curriculum->id] = CurriculumEntry::query()
                        ->with('courseSpecification')
                        ->where('curriculum_version_id', $curriculum->id)
                        ->where('term_type', $term->type)
                        ->get();
                }

                /** @var Collection<int, CurriculumEntry> $entries */
                $entries = $entriesByCurriculum[$curriculum->id];
                $units = (float) $entries
                    ->filter(fn (CurriculumEntry $entry): bool => CurriculumEntry::parseYearLevelNumber($entry->year_level) === $yearLevel)
                    ->sum(fn (CurriculumEntry $entry): float => (float) ($entry->courseSpecification?->credit_units ?? 0));
            }

            $unitsFormatted = $this->formatUnitCount($units);
            $unitsLabel = $unitsFormatted.' '.($unitsFormatted === '1' ? 'unit' : 'units');

            $continuingCharges = $this->filterChargesForCohort($chargeList, $yearLevel, isNewEntrant: false);
            $materializedCharges = $this->materializeChargesForUnits($continuingCharges, $units);
            $fixedCents = $this->fixedChargesTotalCents($continuingCharges);
            $totalCents = array_reduce(
                $materializedCharges,
                fn (int $carry, array $row): int => $carry + $this->money->toCents($row['amount']),
                0,
            );
            $perUnitCents = max(0, $totalCents - $fixedCents);
            $materializedObligations = $obligationList !== []
                ? $this->materializeObligationsForTotal($obligationList, $totalCents)
                : [];

            $newEntrantSnapshot = null;
            $hasNewEntrantDifference = false;
            if ($hasNewEntrantOnly) {
                $newEntrantCohortCharges = $this->filterChargesForCohort($chargeList, $yearLevel, isNewEntrant: true);
                $newEntrantMaterialized = $this->materializeChargesForUnits($newEntrantCohortCharges, $units);
                $newEntrantFixedCents = $this->fixedChargesTotalCents($newEntrantCohortCharges);
                $newEntrantTotalCents = array_reduce(
                    $newEntrantMaterialized,
                    fn (int $carry, array $row): int => $carry + $this->money->toCents($row['amount']),
                    0,
                );
                $newEntrantPerUnitCents = max(0, $newEntrantTotalCents - $newEntrantFixedCents);
                $newEntrantObligations = $obligationList !== []
                    ? $this->materializeObligationsForTotal($obligationList, $newEntrantTotalCents)
                    : [];

                $hasNewEntrantDifference = $newEntrantTotalCents !== $totalCents
                    || $newEntrantFixedCents !== $fixedCents
                    || $newEntrantPerUnitCents !== $perUnitCents;

                $newEntrantSnapshot = [
                    'per_unit_cents' => $newEntrantPerUnitCents,
                    'fixed_cents' => $newEntrantFixedCents,
                    'total_cents' => $newEntrantTotalCents,
                    'charges' => $newEntrantMaterialized,
                    'obligations' => $newEntrantObligations,
                ];
            }

            $breakdowns[] = [
                'year_level' => $yearLevel,
                'year_label' => $this->yearLevelLabel($yearLevel),
                'batch_label' => $batchLabel,
                'curriculum_name' => $curriculumName,
                'units' => $units,
                'units_label' => $unitsLabel,
                'per_unit_cents' => $perUnitCents,
                'fixed_cents' => $fixedCents,
                'total_cents' => $totalCents,
                'charges' => $materializedCharges,
                'obligations' => $materializedObligations,
                'has_new_entrant_difference' => $hasNewEntrantDifference,
                'new_entrant' => $newEntrantSnapshot,
                'missing_curriculum' => $missingCurriculum,
            ];
        }

        return $breakdowns;
    }

    public function formatUnitCount(float $units): string
    {
        $formatted = number_format($units, 2, '.', '');

        return str_contains($formatted, '.') ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
    }

    private function stripPerUnitSuffix(string $label): string
    {
        return trim((string) preg_replace('/\s*\([^)]*@\s*PHP\s+[^)]*\/unit\)\s*$/iu', '', $label));
    }

    private function yearLevelLabel(int $yearLevel): string
    {
        return match ($yearLevel) {
            1 => 'First Year',
            2 => 'Second Year',
            3 => 'Third Year',
            4 => 'Fourth Year',
            5 => 'Fifth Year',
            6 => 'Sixth Year',
            7 => 'Seventh Year',
            8 => 'Eighth Year',
            default => "Year {$yearLevel}",
        };
    }

    /**
     * @param  array<string, mixed>|FeePlanCharge  $charge
     */
    private function chargeField(array|FeePlanCharge $charge, string $field): mixed
    {
        return $charge instanceof FeePlanCharge ? $charge->getAttribute($field) : ($charge[$field] ?? null);
    }

    /**
     * @param  array<string, mixed>|FeePlanObligation  $obligation
     */
    private function obligationField(array|FeePlanObligation $obligation, string $field): mixed
    {
        return $obligation instanceof FeePlanObligation ? $obligation->getAttribute($field) : ($obligation[$field] ?? null);
    }

    private function toCentsSafe(mixed $amount): int
    {
        if ($amount === null) {
            return 0;
        }

        $normalized = str_replace(',', '', trim((string) $amount));
        if ($normalized === '' || ! preg_match('/^-?\d+(\.\d{1,4})?$/', $normalized)) {
            return 0;
        }

        return $this->money->toCents($normalized);
    }

    private function percentageToBasisPoints(mixed $percentage): int
    {
        if ($percentage === null) {
            return 0;
        }

        $normalized = str_replace(',', '', trim((string) $percentage));
        if ($normalized === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $normalized)) {
            return 0;
        }

        return (int) round(((float) $normalized) * 100);
    }
}
