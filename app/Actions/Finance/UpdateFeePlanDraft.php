<?php

namespace App\Actions\Finance;

use App\Models\FeePlan;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateFeePlanDraft
{
    public function __construct(private readonly CreateFeePlanDraft $draftCreator) {}

    /**
     * @param  list<array{code:string,label:string,category?:string,calculation_type?:string,applies_to_year_levels?:?list<int>,new_entrants_only?:bool,amount:string}>  $charges
     * @param  list<array{code:string,label:string,purpose:string,amount?:string,allocation_mode?:string,percentage?:string|null,due_at:string,required_for_enrollment?:bool}>  $obligations
     */
    public function execute(FeePlan $feePlan, array $charges, array $obligations, User $actor, ?string $expectedContentFingerprint = null): FeePlan
    {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only Accounting staff may edit a Draft Fee Plan.');
        }

        return DB::transaction(function () use ($feePlan, $charges, $obligations, $expectedContentFingerprint): FeePlan {
            $locked = FeePlan::query()
                ->with(['term.academicYear', 'obligations', 'supersedes.obligations'])
                ->whereKey($feePlan->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($expectedContentFingerprint !== null && ! hash_equals($expectedContentFingerprint, $locked->contentFingerprint())) {
                throw ValidationException::withMessages(['fee_plan' => 'This Fee Plan changed after you opened it. Close this form and review the current version before saving.']);
            }
            if ($locked->state !== FeePlan::StateDraft || $charges === [] || $obligations === []) {
                throw ValidationException::withMessages(['charges' => 'Only a Draft Fee Plan with at least one charge and one scheduled payment may be edited.']);
            }

            $normalized = $this->draftCreator->normalizeAndValidate(
                $charges,
                $obligations,
                term: $locked->term,
                enforceFutureDueDates: true,
                exemptPastFromPlan: $locked->supersedes_fee_plan_id !== null ? $locked : null,
            );

            if (FeePlan::isChargeEditingLockedForScope((int) $locked->program_id, (int) $locked->term_id, $locked->term)) {
                $publishedBaseline = FeePlan::publishedPlanForScope((int) $locked->program_id, (int) $locked->term_id);
                if ($publishedBaseline instanceof FeePlan) {
                    $this->draftCreator->assertLockedChargesUnchanged(
                        $publishedBaseline,
                        $normalized['charges'],
                        $normalized['obligations'],
                    );
                }
            }

            $locked->charges()->delete();
            $locked->obligations()->delete();

            $this->draftCreator->persistRows($locked, $normalized['charges'], $normalized['obligations']);

            return $locked->load(['charges', 'obligations']);
        }, attempts: 3);
    }
}
