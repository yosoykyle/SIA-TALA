<?php

namespace App\Actions\Enrollment;

use App\Models\Enrollment;
use App\Models\RegistrationCaseEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transitions a blocked Standard Curriculum enrollment (after timetable and Fee Plan
 * publication, with no proposal yet) to Individually Advised under PRD 04 §4.4 so
 * Registrar can advise eligible subjects when a dependency or capacity block prevents
 * automatic block preparation.
 */
class SwitchBlockedStandardEnrollmentToAdvised
{
    public const EventType = 'SelectionBasisChangedToAdvised';

    public function __construct(private readonly RetryStandardRegistrationPreparation $retry) {}

    public function execute(Enrollment $enrollment, User $actor, int $expectedLockVersion): Enrollment
    {
        if (! $actor->canAuthenticate() || ! $actor->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only authorized Registrar staff may switch a blocked enrollment to individually advised subjects.');
        }

        return DB::transaction(function () use ($enrollment, $actor, $expectedLockVersion): Enrollment {
            $locked = Enrollment::query()
                ->with(['term', 'studentProfile', 'admissionApplication'])
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->canonical_outcome !== Enrollment::OutcomeInProgress || $locked->lock_version !== $expectedLockVersion) {
                throw ValidationException::withMessages([
                    'case' => 'The Registration Case changed. Refresh before switching to advised subjects.',
                ]);
            }

            if ($locked->selection_basis !== Enrollment::SelectionStandardCurriculum || $locked->current_proposal_version_id !== null) {
                throw ValidationException::withMessages([
                    'case' => 'This enrollment is no longer waiting for standard automatic subject preparation.',
                ]);
            }

            if (! $this->retry->canSwitchToAdvised($locked)) {
                throw ValidationException::withMessages([
                    'case' => 'This enrollment cannot be switched to advised subjects while automatic preparation is ready or waiting on term setup.',
                ]);
            }

            $blockerReason = $this->retry->blocker($locked)['reason']
                ?? 'Standard curriculum block could not be prepared automatically.';

            $locked->update([
                'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
                'status_reason' => 'Registrar switched to individually advised subjects: '.$blockerReason,
                'lock_version' => $locked->lock_version + 1,
            ]);

            RegistrationCaseEvent::query()->create([
                'enrollment_id' => $locked->id,
                'sequence' => ((int) $locked->registrationEvents()->lockForUpdate()->max('sequence')) + 1,
                'event_type' => self::EventType,
                'from_outcome' => $locked->canonical_outcome,
                'to_outcome' => $locked->canonical_outcome,
                'reason' => 'Switched from Standard Curriculum to Individually Advised because automatic preparation was blocked: '.$blockerReason,
                'authority_reference' => null,
                'actor_id' => $actor->id,
                'recorded_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }
}
