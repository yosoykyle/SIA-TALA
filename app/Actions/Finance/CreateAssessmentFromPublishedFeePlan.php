<?php

namespace App\Actions\Finance;

use App\Actions\Enrollment\AttemptAutoOfficialEnrollment;
use App\Actions\Enrollment\AutoFinalizationTrigger;
use App\Actions\Enrollment\IssueRegistrationProposal;
use App\Actions\Enrollment\RegistrationNotificationLedger;
use App\Actions\Enrollment\RegistrationPlacementValidator;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Models\Assessment;
use App\Models\AssessmentLine;
use App\Models\AssessmentObligation;
use App\Models\CourseDropRecord;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\RegistrationProposalVersion;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\User;
use App\Support\DecimalMoney;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateAssessmentFromPublishedFeePlan
{
    public function __construct(
        private readonly RegistrationPlacementValidator $placementValidator,
        private readonly DecimalMoney $money,
        private readonly RegistrationNotificationLedger $notifications,
        private readonly EnrollmentPaymentRequirementProjection $paymentRequirement,
        private readonly IssueRegistrationProposal $issuer,
        private readonly RegistrationReadinessQuery $readiness,
        private readonly FeePlanCalculator $calculator,
        private readonly TermAccountProjection $accountProjection,
    ) {}

    public const NotSentReasonPrefix = 'Subjects were not sent to the student after the assessment: ';

    public function execute(Enrollment $enrollment, User $actor, ?int $expectedProposalVersionId = null, ?int $expectedFeePlanId = null): Assessment
    {
        $this->authorizePublishedAssessment($enrollment, $actor);

        if ($enrollment->term?->state === Term::StateClosed) {
            throw ValidationException::withMessages([
                'term' => 'This term is closed and new assessments cannot be created.',
            ]);
        }

        return DB::transaction(function () use ($enrollment, $actor, $expectedProposalVersionId, $expectedFeePlanId): Assessment {
            $locked = Enrollment::query()->with([
                'admissionApplication',
                'studentProfile',
                'currentProposalVersion.items.termOffering.curriculumEntry',
                'currentProposalVersion.items.section.termOffering.curriculumEntry',
                'courseEnrollments.termOffering.curriculumEntry',
                'term',
            ])->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $this->authorizePublishedAssessment($locked, $actor);
            if ($locked->term?->state === Term::StateClosed) {
                throw ValidationException::withMessages([
                    'term' => 'This term is closed and new assessments cannot be created.',
                ]);
            }
            if ($expectedProposalVersionId !== null && (int) $locked->current_proposal_version_id !== $expectedProposalVersionId) {
                throw ValidationException::withMessages([
                    'assessment' => 'The proposal changed after this assessment was opened. Review the current subjects and Fee Plan before recording it.',
                ]);
            }
            $programId = $locked->admissionApplication()->value('program_id')
                ?? $locked->studentProfile()->value('program_id');

            if ($programId === null || $locked->currentProposalVersion === null) {
                throw ValidationException::withMessages(['assessment' => 'Authoritative Program and a current reserved proposal are required.']);
            }

            $this->placementValidator->assertCurrent($locked, $locked->currentProposalVersion, lockForUpdate: true, requireConfirmation: false);
            $this->readiness->assertSourcesCurrent($locked, $locked->currentProposalVersion);

            $feePlan = FeePlan::query()
                ->with(['charges', 'obligations'])
                ->where('program_id', $programId)
                ->where('term_id', $locked->term_id)
                ->where('state', FeePlan::StatePublished)
                ->latest('version')
                ->lockForUpdate()
                ->first();

            if (! $feePlan instanceof FeePlan) {
                throw ValidationException::withMessages(['assessment' => 'Unavailable: publish the exact Program-and-Term Fee Plan.']);
            }

            if ($expectedFeePlanId !== null && (int) $feePlan->id !== $expectedFeePlanId) {
                throw ValidationException::withMessages([
                    'assessment' => 'The published Fee Plan changed after this assessment was opened. Review its current charges and payment dates before recording it.',
                ]);
            }

            if ($feePlan->obligations->contains(fn ($obligation): bool => $obligation->sequence === null || blank($obligation->purpose) || $obligation->due_at === null)) {
                throw ValidationException::withMessages(['assessment' => 'Unavailable: the published Fee Plan lacks complete dated payment obligations; publish an updated fee plan.']);
            }

            [$charges, $obligations] = $this->expectedPublishedRows($feePlan, $locked);

            return $this->create(
                $locked, $actor, 'PublishedFeePlan', null, $feePlan->authority_reference,
                $feePlan->authority_date !== null ? CarbonImmutable::parse($feePlan->authority_date) : null, $feePlan,
                $charges,
                $obligations,
            );
        }, attempts: 3);
    }

    /**
     * @param  list<array{id?:int|null,code:string,label:string,category?:?string,calculation_type?:string,quantity?:string,rate?:string,amount:string,line_type?:string}>  $charges
     * @param  list<array{sequence?:int,code:string,label:string,purpose:string,allocation_mode?:string,percentage?:?string,amount:string,due_at:mixed,required_for_enrollment:bool}>  $obligations
     */
    public function create(Enrollment $enrollment, User $actor, string $basis, ?string $reasonCategory, ?string $authorityReference, ?CarbonImmutable $authorityDate, ?FeePlan $feePlan, array $charges, array $obligations, ?string $noPaymentRequiredAuthorityReference = null, ?CourseDropRecord $courseDrop = null): Assessment
    {
        if (Term::query()->whereKey($enrollment->term_id)->where('state', Term::StateClosed)->exists()) {
            throw ValidationException::withMessages([
                'term' => 'This term is closed and new assessments cannot be created.',
            ]);
        }

        if ($basis === 'PublishedFeePlan') {
            $this->authorizePublishedAssessment($enrollment, $actor);
            if (! $feePlan instanceof FeePlan || $feePlan->state !== FeePlan::StatePublished
                || (int) $feePlan->term_id !== (int) $enrollment->term_id) {
                throw ValidationException::withMessages(['assessment' => 'Automatic assessment must reproduce the exact current published Fee Plan.']);
            }

            $feePlan->loadMissing(['charges', 'obligations']);
            $enrollment->loadMissing([
                'admissionApplication',
                'studentProfile',
                'currentProposalVersion.items.termOffering.curriculumEntry',
                'currentProposalVersion.items.section.termOffering.curriculumEntry',
                'courseEnrollments.termOffering.curriculumEntry',
            ]);
            [$expectedCharges, $expectedObligations] = $this->expectedPublishedRows($feePlan, $enrollment);

            if (json_encode($charges, JSON_THROW_ON_ERROR) !== json_encode($expectedCharges, JSON_THROW_ON_ERROR)
                || json_encode($obligations, JSON_THROW_ON_ERROR) !== json_encode($expectedObligations, JSON_THROW_ON_ERROR)) {
                throw ValidationException::withMessages(['assessment' => 'Automatic assessment must reproduce the exact current published Fee Plan.']);
            }
        } elseif (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleAccounting)) {
            throw new AuthorizationException('Only Accounting staff may record an authorized individual assessment.');
        } elseif ($this->isSelfEnrollment($enrollment, $actor)) {
            throw new AuthorizationException('You cannot review, approve, or process your own institutional record. Another authorized staff member must handle it.');
        }
        $account = TermAccount::query()->firstOrCreate(
            ['enrollment_id' => $enrollment->id],
            ['credential_user_id' => $enrollment->credential_user_id, 'term_id' => $enrollment->term_id, 'state' => TermAccount::StateOpen],
        );
        $total = '0.00';
        foreach ($charges as $charge) {
            $total = $this->money->add($total, $charge['amount']);
        }
        $account = TermAccount::query()->lockForUpdate()->findOrFail($account->id);
        $enrollment->loadMissing('currentProposalVersion.items');
        $source = ['basis' => $basis, 'reason_category' => $reasonCategory, 'authority_reference' => $authorityReference, 'authority_date' => $authorityDate?->toDateString(), 'fee_plan_id' => $feePlan?->id, 'proposal_id' => $enrollment->current_proposal_version_id, 'proposal_content_hash' => $enrollment->currentProposalVersion?->content_hash, 'courses' => $enrollment->currentProposalVersion?->items->map->only(['term_offering_id', 'course_code_snapshot', 'units_snapshot'])->all(), 'charges' => $charges, 'obligations' => $obligations, 'no_payment_required_authority_reference' => $feePlan?->no_payment_required_authority_reference ?? $noPaymentRequiredAuthorityReference];
        if ($courseDrop instanceof CourseDropRecord) {
            $cor = $enrollment->currentCorVersion;
            $source['course_drop'] = [
                'id' => $courseDrop->id,
                'course_enrollment_id' => $courseDrop->course_enrollment_id,
                'authority_reference' => $courseDrop->authority_reference,
                'recorded_by' => $courseDrop->recorded_by,
                'recorded_at' => $courseDrop->recorded_at?->toIso8601String(),
                'cor_version_id' => $cor->id,
                'cor_content_hash' => $cor->content_hash,
            ];
            $source['program_id'] = data_get($cor->snapshot, 'program_id');
            $source['term_id'] = $enrollment->term_id;
            $source['courses'] = collect($cor->snapshot['courses'])->map(fn (array $row): array => [
                'course_enrollment_id' => $row['course_enrollment_id'],
                'course_code_snapshot' => $row['course_code'],
                'units_snapshot' => $row['units'],
            ])->all();
        }
        $contentHash = hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
        $existing = Assessment::query()
            ->where('term_account_id', $account->id)
            ->where('state', Assessment::StateActive)
            ->lockForUpdate()
            ->first();

        if ($existing instanceof Assessment && hash_equals((string) $existing->content_hash, $contentHash)) {
            $existing = $existing->load(['lines', 'obligations', 'termAccount']);
            $this->notifyIfActionRequired($existing);

            return $existing;
        }

        if ($courseDrop instanceof CourseDropRecord && Assessment::query()
            ->where('term_account_id', $account->id)
            ->where('source_snapshot->course_drop->id', $courseDrop->id)
            ->exists()) {
            throw ValidationException::withMessages(['assessment' => 'This recorded Course Drop already has an assessment result. Reuse the identical result rather than assessing the drop again.']);
        }

        $version = ((int) Assessment::query()->where('enrollment_id', $enrollment->id)->lockForUpdate()->max('version')) + 1;
        $assessment = Assessment::query()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'fee_plan_id' => $feePlan?->id,
            'source_proposal_version_id' => $enrollment->current_proposal_version_id,
            'assessment_basis' => $basis,
            'reason_category' => $reasonCategory,
            'authority_reference' => $authorityReference,
            'authority_date' => $authorityDate?->toDateString(),
            'source_snapshot' => $source,
            'content_hash' => $contentHash,
            'version' => $version,
            'state' => Assessment::StateActive,
            'currency' => 'PHP',
            'subtotal' => $total,
            'discount_total' => '0.00',
            'total' => $total,
            'required_downpayment' => '0.00',
            'activated_by' => $actor->id,
            'activated_at' => now(),
        ]);

        foreach ($charges as $index => $charge) {
            $quantity = (float) ($charge['quantity'] ?? 1);
            $rate = $charge['rate'] ?? $charge['amount'];
            $amount = $charge['amount'];
            $lineType = $charge['line_type'] ?? 'fixed';

            if ($quantity <= 0 && $this->money->toCents($amount) === 0) {
                $quantity = 1.0;
                $rate = '0.00';
            }

            AssessmentLine::query()->create([
                'assessment_id' => $assessment->id,
                'fee_rule_id' => null,
                'fee_plan_charge_id' => $charge['id'] ?? null,
                'course_enrollment_id' => null,
                'source_line_key' => $charge['code'],
                'obligation_code' => $charge['code'],
                'description_snapshot' => $charge['label'],
                'quantity' => number_format($quantity, 4, '.', ''),
                'rate' => $rate,
                'amount' => $amount,
                'line_type' => $lineType,
            ]);
        }
        foreach ($obligations as $index => $obligation) {
            AssessmentObligation::query()->create([
                'assessment_id' => $assessment->id,
                'sequence' => $obligation['sequence'] ?? $index + 1,
                'code' => $obligation['code'],
                'label' => $obligation['label'],
                'purpose' => $obligation['purpose'],
                'amount' => $obligation['amount'],
                'due_at' => $obligation['due_at'],
                'required_for_enrollment' => (bool) ($obligation['required_for_enrollment'] ?? false),
            ]);
        }

        if ($existing instanceof Assessment) {
            $existing->update([
                'state' => Assessment::StateSuperseded,
                'superseded_by_assessment_id' => $assessment->id,
            ]);
        }

        $assessment = $assessment->load(['lines', 'obligations', 'termAccount']);
        $accountPosition = $this->accountProjection->forAccount($account);
        $proposal = $enrollment->currentProposalVersion;
        $requirement = $this->paymentRequirement->forEnrollment(
            $enrollment,
            position: $accountPosition,
            activeAssessment: $assessment,
        );
        $account->update([
            'state' => $accountPosition['state'] === 'Cleared'
                && $requirement['state'] === 'Cleared'
                && $requirement['satisfaction_basis'] === 'NoPaymentRequired'
                ? TermAccount::StateCleared
                : TermAccount::StateOpen,
        ]);
        $this->notifyIfActionRequired($assessment);
        if ($proposal?->purpose === RegistrationProposalVersion::PurposeInitial && $proposal->state === RegistrationProposalVersion::StateDraft
            && $requirement['state'] !== 'Unavailable') {
            try {
                $this->issuer->issuePrepared($proposal);
            } catch (ValidationException $exception) {
                // #103: keep the recorded assessment; the Registrar sends the subjects once the reason is resolved.
                $enrollment->forceFill([
                    'status_reason' => self::NotSentReasonPrefix.(collect($exception->errors())->flatten()->first() ?: $exception->getMessage()),
                ])->save();
            }
        }

        if ($enrollment->canonical_outcome === Enrollment::OutcomeInProgress
            && $requirement['state'] === 'Cleared'
            && $requirement['satisfaction_basis'] === 'NoPaymentRequired') {
            $enrollmentId = (int) $enrollment->id;
            $zeroDueAuthority = (string) (data_get($assessment->source_snapshot, 'no_payment_required_authority_reference') ?? $assessment->authority_reference ?? 'assessment:'.$assessment->id);

            DB::afterCommit(function () use ($enrollmentId, $actor, $zeroDueAuthority): void {
                app(AttemptAutoOfficialEnrollment::class)->attempt(
                    $enrollmentId,
                    new AutoFinalizationTrigger(
                        triggerType: AutoFinalizationTrigger::TypeZeroDueAssessmentCreated,
                        triggerReference: $zeroDueAuthority,
                        clearedByUserId: $actor->id,
                        paymentId: null,
                        paymentSummary: 'No enrollment payment required under recorded institutional authority.',
                    ),
                );
            });
        }

        return $assessment;
    }

    private function notifyIfActionRequired(Assessment $assessment): void
    {
        $assessment->loadMissing('enrollment');
        if ($assessment->enrollment->currentProposalVersion?->confirmation !== null
            && $this->paymentRequirement->forEnrollment($assessment->enrollment)['state'] === 'ActionNeeded') {
            $this->notifications->recordPaymentActionRequired($assessment);
        }
    }

    /**
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
     */
    private function expectedPublishedRows(FeePlan $feePlan, Enrollment $enrollment): array
    {
        $hasScopedCharges = $this->calculator->hasScopedCharges($feePlan->charges);

        if (! $feePlan->hasPerUnitCharges() && ! $feePlan->usesVariableSchedule() && ! $hasScopedCharges) {
            return [
                $feePlan->charges->map->only(['id', 'code', 'label', 'category', 'amount'])->all(),
                $feePlan->obligations->map->only(['sequence', 'code', 'label', 'purpose', 'amount', 'due_at', 'required_for_enrollment'])->all(),
            ];
        }

        $charges = $this->calculator->materializeChargesForEnrollment($feePlan->charges, $enrollment);
        $totalCents = array_reduce(
            $charges,
            fn (int $carry, array $row): int => $carry + $this->money->toCents($row['amount']),
            0,
        );
        $obligations = $this->calculator->materializeObligationsForTotal($feePlan->obligations, $totalCents);

        return [$charges, $obligations];
    }

    private function authorizePublishedAssessment(Enrollment $enrollment, User $actor): void
    {
        $isSelf = $this->isSelfEnrollment($enrollment, $actor);
        $actingAsAccounting = $actor->hasRole(User::StaffRoleAccounting);
        $actingAsRegistrar = $actor->hasRole(User::StaffRoleRegistrar);

        if ($isSelf && ($actingAsAccounting || $actingAsRegistrar)) {
            throw new AuthorizationException('You cannot review, approve, or process your own institutional record. Another authorized staff member must handle it.');
        }

        $automatic = $enrollment->canonical_outcome === Enrollment::OutcomeInProgress
            && $enrollment->selection_basis === Enrollment::SelectionStandardCurriculum
            && (($isSelf && ! $actingAsAccounting && ! $actingAsRegistrar)
                || ($actingAsRegistrar && ! $isSelf));

        if (! $actor->canAuthenticate() || (! ($actingAsAccounting && ! $isSelf) && ! $automatic)) {
            throw new AuthorizationException('Accounting records assessments; an eligible standard case may automatically consume its published Fee Plan.');
        }
    }

    private function isSelfEnrollment(Enrollment $enrollment, User $actor): bool
    {
        $subjectUserId = $enrollment->credential_user_id
            ?? $enrollment->studentProfile?->user_id
            ?? $enrollment->studentProfile()->value('user_id');

        return $subjectUserId !== null && (int) $actor->id === (int) $subjectUserId;
    }
}
