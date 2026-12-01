<?php

namespace App\Actions\Admissions;

use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionCycleEvent;
use App\Models\AdmissionRequirementSet;
use App\Models\Enrollment;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\User;
use App\Support\DisplayDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ChangeAdmissionCycle
{
    public function close(
        AdmissionCycle $cycle,
        User $actor,
        string $reason,
        string $authorityReference,
        ?string $expectedBoundaryVersion = null,
    ): AdmissionCycle {
        return $this->changeDates(
            $cycle,
            $actor,
            CarbonImmutable::now(config('app.timezone')),
            $reason,
            $authorityReference,
            'close',
            null,
            $expectedBoundaryVersion ?? $cycle->boundaryVersion(),
        );
    }

    public function extend(
        AdmissionCycle $cycle,
        User $actor,
        CarbonInterface $newClosingTime,
        string $reason,
        string $authorityReference,
        ?CarbonInterface $newCorrectionClosingTime = null,
        ?string $expectedBoundaryVersion = null,
    ): AdmissionCycle {
        return $this->changeDates(
            $cycle,
            $actor,
            CarbonImmutable::instance($newClosingTime),
            $reason,
            $authorityReference,
            'extend',
            $newCorrectionClosingTime === null ? null : CarbonImmutable::instance($newCorrectionClosingTime),
            $expectedBoundaryVersion ?? $cycle->boundaryVersion(),
        );
    }

    public function reopen(
        AdmissionCycle $cycle,
        User $actor,
        CarbonInterface $newClosingTime,
        string $reason,
        string $authorityReference,
        ?CarbonInterface $newCorrectionClosingTime = null,
        ?string $expectedBoundaryVersion = null,
    ): AdmissionCycle {
        return $this->changeDates(
            $cycle,
            $actor,
            CarbonImmutable::instance($newClosingTime),
            $reason,
            $authorityReference,
            'reopen',
            $newCorrectionClosingTime === null ? null : CarbonImmutable::instance($newCorrectionClosingTime),
            $expectedBoundaryVersion ?? $cycle->boundaryVersion(),
        );
    }

    public function extendCorrectionBoundary(
        AdmissionCycle $cycle,
        User $actor,
        CarbonInterface $newCorrectionClosingTime,
        string $reason,
        string $authorityReference,
        ?string $expectedBoundaryVersion = null,
    ): AdmissionCycle {
        $this->authorize($actor);
        [$reason, $authorityReference] = $this->validateEvidence($reason, $authorityReference);
        $newCorrectionClosingTime = CarbonImmutable::instance($newCorrectionClosingTime);
        $expectedBoundaryVersion ??= $cycle->boundaryVersion();

        return DB::transaction(function () use (
            $cycle,
            $actor,
            $newCorrectionClosingTime,
            $reason,
            $authorityReference,
            $expectedBoundaryVersion,
        ): AdmissionCycle {
            $locked = AdmissionCycle::query()->lockForUpdate()->findOrFail($cycle->id);
            $this->assertPublished($locked);
            $this->assertFreshBoundary($locked, $expectedBoundaryVersion);

            $now = CarbonImmutable::now(config('app.timezone'));
            $minimumBoundary = ($locked->correction_closes_at !== null && $locked->correction_closes_at->greaterThan($now))
                ? $locked->correction_closes_at
                : $now;

            if ($locked->correction_closes_at === null
                || $newCorrectionClosingTime->lessThanOrEqualTo($minimumBoundary)
                || $locked->closes_at === null
                || $newCorrectionClosingTime->lessThan($locked->closes_at)) {
                throw ValidationException::withMessages([
                    'correction_closes_at' => 'A correction-boundary extension must be in the future, later than the current boundary, and cannot precede public closing.',
                ]);
            }

            $previousValues = $this->boundaryValues($locked);
            $locked->forceFill(['correction_closes_at' => $newCorrectionClosingTime])->save();
            $this->recordEvent(
                $locked,
                $actor,
                AdmissionCycleEvent::TypeDatesChanged,
                $previousValues,
                [...$this->boundaryValues($locked), 'operation' => 'extend_correction_boundary'],
                $reason,
                $authorityReference,
            );

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * Sets when physical papers and the enrollment payment are due and when the admission period ends (QA workflow).
     * Unfinished applications are closed once the period ends; missed paper or payment deadlines expire an application.
     */
    public function setDeadlines(
        AdmissionCycle $cycle,
        User $actor,
        ?CarbonInterface $requirementsDueAt,
        ?CarbonInterface $paymentDueAt,
        ?CarbonInterface $periodEndsAt,
        string $reason,
        string $authorityReference,
    ): AdmissionCycle {
        $this->authorize($actor);
        [$reason, $authorityReference] = $this->validateEvidence($reason, $authorityReference);

        return DB::transaction(function () use ($cycle, $actor, $requirementsDueAt, $paymentDueAt, $periodEndsAt, $reason, $authorityReference): AdmissionCycle {
            $locked = AdmissionCycle::query()->lockForUpdate()->findOrFail($cycle->id);

            if ($locked->state === AdmissionCycle::StateCancelled) {
                throw ValidationException::withMessages(['period_ends_at' => 'A cancelled Admission Cycle keeps its recorded deadlines.']);
            }

            foreach (['requirements_due_at' => $requirementsDueAt, 'payment_due_at' => $paymentDueAt] as $field => $deadline) {
                if ($deadline !== null && $locked->closes_at !== null && $deadline->lessThan($locked->closes_at)) {
                    throw ValidationException::withMessages([$field => 'Paper and payment deadlines must fall on or after New applications close.']);
                }
                if ($deadline !== null && $periodEndsAt !== null && $deadline->greaterThan($periodEndsAt)) {
                    throw ValidationException::withMessages([$field => 'Paper and payment deadlines must fall on or before the end of the admission period.']);
                }
            }

            if ($periodEndsAt !== null && $locked->closes_at !== null && $periodEndsAt->lessThan($locked->closes_at)) {
                throw ValidationException::withMessages(['period_ends_at' => 'The admission period cannot end before new applications close.']);
            }

            $now = CarbonImmutable::now(config('app.timezone'));
            $hasUnfinishedActiveApplications = function () use ($locked): bool {
                return AdmissionApplication::query()
                    ->where('admission_cycle_id', $locked->id)
                    ->whereIn('application_state', [
                        AdmissionApplication::StateDraft,
                        AdmissionApplication::StateSubmitted,
                        AdmissionApplication::StateActionNeeded,
                        AdmissionApplication::StateAdmitted,
                    ])
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('enrollments')
                            ->whereColumn('enrollments.admission_application_id', 'admission_applications.id')
                            ->whereNull('enrollments.cancelled_at')
                            ->whereNotNull('enrollments.officially_enrolled_at');
                    })
                    ->exists();
            };

            if ($periodEndsAt !== null && $periodEndsAt->lessThanOrEqualTo($now) && $hasUnfinishedActiveApplications()) {
                throw ValidationException::withMessages([
                    'period_ends_at' => 'Cannot move the admission period cutoff into the past while unfinished applications remain active in this cycle.',
                ]);
            }

            if ($requirementsDueAt !== null && $requirementsDueAt->lessThanOrEqualTo($now)) {
                $wouldExpireForRequirements = AdmissionApplication::query()
                    ->where('admission_cycle_id', $locked->id)
                    ->where('application_state', AdmissionApplication::StateAdmitted)
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('enrollments')
                            ->whereColumn('enrollments.admission_application_id', 'admission_applications.id')
                            ->whereNull('enrollments.cancelled_at')
                            ->whereNotNull('enrollments.officially_enrolled_at');
                    })
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('registrar_enrollment_clearances')
                            ->whereColumn('registrar_enrollment_clearances.admission_application_id', 'admission_applications.id')
                            ->where('registrar_enrollment_clearances.result', RegistrarEnrollmentClearance::ResultCleared);
                    })
                    ->exists();

                if ($wouldExpireForRequirements) {
                    throw ValidationException::withMessages([
                        'requirements_due_at' => 'Cannot move the physical papers deadline into the past while admitted applicants are still awaiting clearance.',
                    ]);
                }
            }

            if ($paymentDueAt !== null && $paymentDueAt->lessThanOrEqualTo($now)) {
                $wouldExpireForPayment = AdmissionApplication::query()
                    ->where('admission_cycle_id', $locked->id)
                    ->where('application_state', AdmissionApplication::StateAdmitted)
                    ->whereExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('registrar_enrollment_clearances')
                            ->whereColumn('registrar_enrollment_clearances.admission_application_id', 'admission_applications.id')
                            ->where('registrar_enrollment_clearances.result', RegistrarEnrollmentClearance::ResultCleared);
                    })
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('enrollments')
                            ->whereColumn('enrollments.admission_application_id', 'admission_applications.id')
                            ->whereNull('enrollments.cancelled_at')
                            ->whereNotNull('enrollments.officially_enrolled_at');
                    })
                    ->exists();

                if ($wouldExpireForPayment) {
                    throw ValidationException::withMessages([
                        'payment_due_at' => 'Cannot move the enrollment payment deadline into the past while cleared applicants still have incomplete enrollment payment.',
                    ]);
                }
            }

            $previous = $this->deadlineValues($locked);
            $locked->forceFill([
                'requirements_due_at' => $requirementsDueAt === null ? null : CarbonImmutable::instance($requirementsDueAt),
                'payment_due_at' => $paymentDueAt === null ? null : CarbonImmutable::instance($paymentDueAt),
                'period_ends_at' => $periodEndsAt === null ? null : CarbonImmutable::instance($periodEndsAt),
            ])->save();
            $this->recordEvent(
                $locked,
                $actor,
                AdmissionCycleEvent::TypeDatesChanged,
                $previous,
                [...$this->deadlineValues($locked), 'operation' => 'set_admission_deadlines'],
                $reason,
                $authorityReference,
            );

            return $locked->refresh();
        }, attempts: 3);
    }

    /** @return array<string, string|null> */
    private function deadlineValues(AdmissionCycle $cycle): array
    {
        return [
            'requirements_due_at' => $cycle->requirements_due_at?->toIso8601String(),
            'payment_due_at' => $cycle->payment_due_at?->toIso8601String(),
            'period_ends_at' => $cycle->period_ends_at?->toIso8601String(),
        ];
    }

    public function cancel(
        AdmissionCycle $cycle,
        User $actor,
        string $reason,
        string $authorityReference,
        ?string $expectedBoundaryVersion = null,
    ): AdmissionCycle {
        $this->authorize($actor);
        [$reason, $authorityReference] = $this->validateEvidence($reason, $authorityReference);
        $expectedBoundaryVersion ??= $cycle->boundaryVersion();

        return DB::transaction(function () use ($cycle, $actor, $reason, $authorityReference, $expectedBoundaryVersion): AdmissionCycle {
            $locked = AdmissionCycle::query()->lockForUpdate()->findOrFail($cycle->id);
            $this->assertPublished($locked);
            $this->assertFreshBoundary($locked, $expectedBoundaryVersion);
            $previousState = $locked->state;
            $locked->forceFill(['state' => AdmissionCycle::StateCancelled])->save();
            $this->recordEvent(
                $locked,
                $actor,
                AdmissionCycleEvent::TypeCancelled,
                ['state' => $previousState],
                ['state' => AdmissionCycle::StateCancelled],
                $reason,
                $authorityReference,
            );

            return $locked->refresh();
        }, attempts: 3);
    }

    public function discardDraft(AdmissionCycle $cycle, User $actor): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($cycle, $actor): void {
            $locked = AdmissionCycle::query()->lockForUpdate()->findOrFail($cycle->id);

            if (! Gate::forUser($actor)->allows('delete', $locked)) {
                throw ValidationException::withMessages([
                    'state' => 'Only an unpublished draft Admission Cycle with no applications or published requirement sets can be discarded.',
                ]);
            }

            $draftRequirementSets = $locked->requirementSets()
                ->where('state', AdmissionRequirementSet::StateDraft)
                ->lockForUpdate()
                ->get();

            foreach ($draftRequirementSets as $requirementSet) {
                $requirementSet->requirements()->delete();
                $requirementSet->delete();
            }

            $locked->events()->delete();
            $locked->programs()->detach();
            $locked->delete();
        }, attempts: 3);
    }

    private function changeDates(
        AdmissionCycle $cycle,
        User $actor,
        CarbonImmutable $newClosingTime,
        string $reason,
        string $authorityReference,
        string $operation,
        ?CarbonImmutable $newCorrectionClosingTime,
        string $expectedBoundaryVersion,
    ): AdmissionCycle {
        $this->authorize($actor);
        [$reason, $authorityReference] = $this->validateEvidence($reason, $authorityReference);

        return DB::transaction(function () use (
            $cycle,
            $actor,
            $newClosingTime,
            $reason,
            $authorityReference,
            $operation,
            $newCorrectionClosingTime,
            $expectedBoundaryVersion,
        ): AdmissionCycle {
            $locked = AdmissionCycle::query()->lockForUpdate()->findOrFail($cycle->id);
            $this->assertPublished($locked);
            $this->assertFreshBoundary($locked, $expectedBoundaryVersion);
            $now = CarbonImmutable::now(config('app.timezone'));

            if ($operation === 'close' && $locked->closes_at?->lessThanOrEqualTo($now)) {
                throw ValidationException::withMessages(['closes_at' => 'The Admission Cycle is already closed.']);
            }

            if ($operation === 'extend' && $locked->closes_at !== null
                && $newClosingTime->lessThanOrEqualTo($locked->closes_at)) {
                throw ValidationException::withMessages([
                    'closes_at' => 'An extension must move the closing time later.',
                ]);
            }

            if ($operation === 'reopen'
                && ($locked->closes_at?->isFuture() || ! $newClosingTime->isFuture())) {
                throw ValidationException::withMessages([
                    'closes_at' => 'Reopening requires a closed cycle and a future closing time.',
                ]);
            }

            if ($operation !== 'close' && $newClosingTime->lessThanOrEqualTo($locked->opens_at)) {
                throw ValidationException::withMessages([
                    'closes_at' => 'The new closing time must be after the opening time.',
                ]);
            }

            if (in_array($operation, ['extend', 'reopen'], true)
                && $locked->period_ends_at !== null
                && $newClosingTime->greaterThan($locked->period_ends_at)) {
                throw ValidationException::withMessages([
                    'closes_at' => 'Public closing cannot extend past the final admission cutoff ('.$locked->period_ends_at->timezone(DisplayDate::timezone())->format('M j, Y · g:i A').').',
                ]);
            }

            $effectiveCorrectionClosingTime = $newCorrectionClosingTime ?? $locked->correction_closes_at;

            if ($operation !== 'close'
                && ($effectiveCorrectionClosingTime === null
                    || $newClosingTime->greaterThan($effectiveCorrectionClosingTime))) {
                throw ValidationException::withMessages([
                    'correction_closes_at' => 'Extending or reopening public closing beyond the correction boundary requires an accompanying correction-boundary extension.',
                ]);
            }

            if ($newCorrectionClosingTime !== null
                && $locked->correction_closes_at !== null
                && $newCorrectionClosingTime->lessThan($locked->correction_closes_at)) {
                throw ValidationException::withMessages([
                    'correction_closes_at' => 'The correction boundary cannot be shortened.',
                ]);
            }

            $previousValues = $this->boundaryValues($locked);
            $locked->forceFill([
                'closes_at' => $newClosingTime,
                'correction_closes_at' => $operation === 'close'
                    ? $locked->correction_closes_at
                    : $effectiveCorrectionClosingTime,
            ])->save();
            $this->recordEvent(
                $locked,
                $actor,
                AdmissionCycleEvent::TypeDatesChanged,
                $previousValues,
                [...$this->boundaryValues($locked), 'operation' => $operation],
                $reason,
                $authorityReference,
            );

            return $locked->refresh();
        }, attempts: 3);
    }

    private function authorize(User $actor): void
    {
        if (! $actor->hasRole(User::StaffRoleRegistrar)
            || ! $actor->canAuthenticate()
            || ! $actor->can('manage-admission-setup')) {
            throw new AuthorizationException('Only an authorized Registrar may change an Admission Cycle.');
        }
    }

    private function assertPublished(AdmissionCycle $cycle): void
    {
        if ($cycle->state !== AdmissionCycle::StatePublished) {
            throw ValidationException::withMessages([
                'state' => 'Only a Published Admission Cycle can be changed or cancelled.',
            ]);
        }
    }

    private function assertFreshBoundary(AdmissionCycle $cycle, string $expectedBoundaryVersion): void
    {
        if (! hash_equals($expectedBoundaryVersion, $cycle->boundaryVersion())) {
            throw ValidationException::withMessages([
                'boundary_version' => 'The Admission Cycle boundaries changed. Refresh the record before trying again.',
            ]);
        }
    }

    /** @return array{opens_at: ?string, closes_at: ?string, correction_closes_at: ?string} */
    private function boundaryValues(AdmissionCycle $cycle): array
    {
        return [
            'opens_at' => $cycle->opens_at?->toIso8601String(),
            'closes_at' => $cycle->closes_at?->toIso8601String(),
            'correction_closes_at' => $cycle->correction_closes_at?->toIso8601String(),
        ];
    }

    /** @return array{string, string} */
    private function validateEvidence(string $reason, string $authorityReference): array
    {
        $validated = Validator::make(
            [
                'reason' => trim($reason),
                'authority_reference' => trim($authorityReference),
            ],
            [
                'reason' => ['required', 'string', 'max:1000'],
                'authority_reference' => ['required', 'string', 'max:255'],
            ],
        )->validate();

        return [$validated['reason'], $validated['authority_reference']];
    }

    /** @param array<string, mixed> $previousValues @param array<string, mixed> $newValues */
    private function recordEvent(
        AdmissionCycle $cycle,
        User $actor,
        string $type,
        array $previousValues,
        array $newValues,
        string $reason,
        string $authorityReference,
    ): void {
        $cycle->events()->create([
            'event_type' => $type,
            'event_key' => 'admission-cycle-change:'.Str::uuid(),
            'previous_values' => $previousValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'authority_reference' => $authorityReference,
            'actor_id' => $actor->id,
            'occurred_at' => now(config('app.timezone')),
        ]);
    }
}
