<?php

namespace App\Actions\Finance;

use App\Models\FeePlan;
use App\Models\FeePlanCharge;
use App\Models\FeePlanObligation;
use App\Models\Program;
use App\Models\Term;
use App\Models\User;
use App\Support\DecimalMoney;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateFeePlanDraft
{
    public function __construct(private readonly DecimalMoney $money) {}

    /**
     * @param  list<array{code:string,label:string,category?:string,calculation_type?:string,amount:string}>  $charges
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

            $normalized = $this->normalizeAndValidate($charges, $obligations);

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
     * @return array{charges:list<array{code:string,label:string,category:?string,calculation_type:string,amount:string}>,obligations:list<array{code:string,label:string,purpose:string,amount:string,allocation_mode:string,percentage:?string,due_at:mixed,required_for_enrollment:bool}>}
     */
    public function normalizeAndValidate(array $charges, array $obligations, string $scheduleErrorKey = 'obligations', bool $publishContext = false): array
    {
        $this->validateRows($charges, $obligations);

        $normalizedCharges = [];
        foreach ($charges as $charge) {
            $code = trim((string) ($charge['code'] ?? ''));
            $label = trim((string) ($charge['label'] ?? ''));
            $calculationType = (string) ($charge['calculation_type'] ?? FeePlanCharge::CalculationFixed);
            $rawAmount = str_replace(',', '', trim((string) ($charge['amount'] ?? '')));

            if (! in_array($calculationType, [FeePlanCharge::CalculationFixed, FeePlanCharge::CalculationPerUnit], true)) {
                throw ValidationException::withMessages(['charges' => 'Charge calculation type must be fixed or per_unit.']);
            }

            if ($code === '' || $label === '' || $rawAmount === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawAmount) || (float) $rawAmount < 0) {
                throw ValidationException::withMessages(['charges' => 'Each Fee Plan line requires a code, label, and non-negative fixed amount.']);
            }

            $normalizedCharges[] = [
                'code' => $code,
                'label' => $label,
                'category' => isset($charge['category']) && $charge['category'] !== '' ? (string) $charge['category'] : null,
                'calculation_type' => $calculationType,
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
        $hasPercentage = collect($obligations)->contains(
            fn (array $row): bool => ($row['allocation_mode'] ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationPercentage,
        );
        $hasBalance = collect($obligations)->contains(
            fn (array $row): bool => ($row['allocation_mode'] ?? FeePlanObligation::AllocationFixed) === FeePlanObligation::AllocationBalance,
        );
        $usesVariableSchedule = $hasPercentage || $hasBalance;

        if (! $hasPerUnit && ! $usesVariableSchedule) {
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

        if ($hasPerUnit && ! $usesVariableSchedule) {
            throw ValidationException::withMessages([
                $errorKey => 'Use Percentage (%) or Remaining balance for payment installments because per-unit tuition varies by year level and enrolled units.',
            ]);
        }

        $percentageBasisPoints = 0;
        $lastFixedIndex = null;

        foreach ($obligations as $index => $row) {
            $mode = (string) ($row['allocation_mode'] ?? FeePlanObligation::AllocationFixed);

            if ($mode === FeePlanObligation::AllocationFixed) {
                $lastFixedIndex = $index;
            } elseif ($mode === FeePlanObligation::AllocationPercentage) {
                $rawPercentage = str_replace(',', '', trim((string) ($row['percentage'] ?? '')));
                if ($rawPercentage === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawPercentage) || (float) $rawPercentage <= 0 || (float) $rawPercentage > 100) {
                    throw ValidationException::withMessages([
                        $errorKey => 'Percentage payment installments must specify a percentage greater than 0 and up to 100.',
                    ]);
                }

                $percentageBasisPoints += (int) round(((float) $rawPercentage) * 100);
            }
        }

        if (! $hasBalance && $hasPercentage && $percentageBasisPoints !== 10000) {
            throw ValidationException::withMessages([
                $errorKey => 'Percentage payment installments must add up to 100% (or add a Remaining balance installment).',
            ]);
        }

        if ($hasBalance && $hasPercentage && $percentageBasisPoints >= 10000) {
            throw ValidationException::withMessages([
                $errorKey => 'Percentage installments must total less than 100% when a Remaining balance installment is included.',
            ]);
        }

        if ($lastFixedIndex !== null) {
            $tail = array_slice($obligations, $lastFixedIndex + 1);
            $tailHasAbsorber = collect($tail)->contains(
                fn (array $row): bool => in_array(
                    $row['allocation_mode'] ?? FeePlanObligation::AllocationFixed,
                    [FeePlanObligation::AllocationBalance, FeePlanObligation::AllocationPercentage],
                    true,
                ),
            );

            if (! $tailHasAbsorber) {
                throw ValidationException::withMessages([
                    $errorKey => 'Include a Percentage (100%) or Remaining balance installment after fixed downpayments to absorb varying balances.',
                ]);
            }
        }
    }

    /**
     * Persist normalized charges and obligations onto a FeePlan.
     *
     * @param  list<array{code:string,label:string,category:?string,calculation_type:string,amount:string}>  $charges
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
    public function validateRows(array $charges, array $obligations): void
    {
        foreach (['charges' => $charges, 'obligations' => $obligations] as $key => $rows) {
            if (collect($rows)->map(fn (array $row): string => mb_strtolower(trim((string) ($row['code'] ?? ''))))->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages([$key => 'Use a different code for each '.($key === 'charges' ? 'charge' : 'scheduled payment').'.']);
            }
        }
        Validator::make(['obligations' => $obligations], ['obligations.*.due_at' => ['required', 'date']])->validate();
        $previous = null;
        foreach ($obligations as $obligation) {
            $dueAt = CarbonImmutable::parse($obligation['due_at'], config('app.timezone'));
            if ($previous !== null && $dueAt->lessThan($previous)) {
                throw ValidationException::withMessages(['obligations' => 'Keep payment due dates in chronological order, starting with the enrollment payment.']);
            }
            $previous = $dueAt;
        }
    }
}
