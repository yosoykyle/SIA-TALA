<?php

namespace App\Actions\Grades;

use App\Models\ClassOfferingTeachingAssignment;
use App\Models\GradeRoster;
use App\Models\Term;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class GradeRosterSourceGuard
{
    public function __construct(private readonly CurrentClassRosterOutput $membership) {}

    public function assertExpectedVersion(GradeRoster $roster, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $roster->current_version_number !== $expectedVersion) {
            throw new GradeRosterLockedException('The roster version changed. Reload and review the current submission before continuing.', GradeRosterLockedException::ReasonStale);
        }
    }

    public function assertCurrent(GradeRoster $roster, User $actor, bool $submitting = false): void
    {
        $term = $roster->termOffering?->term;
        $isClosed = $term instanceof Term
            ? $term->state === Term::StateClosed
            : ($roster->termOffering?->term_id !== null
                && Term::query()->whereKey($roster->termOffering->term_id)->where('state', Term::StateClosed)->exists());

        if ($isClosed) {
            throw ValidationException::withMessages([
                'term' => 'This term is closed and grade rosters can no longer be submitted or modified.',
            ]);
        }
        $assignment = ClassOfferingTeachingAssignment::query()->lockForUpdate()->find($roster->teaching_assignment_id);

        if (! $assignment instanceof ClassOfferingTeachingAssignment
            || $assignment->role !== ClassOfferingTeachingAssignment::RoleDesignated
            || $assignment->state !== ClassOfferingTeachingAssignment::StateActive
            || (int) $assignment->section_id !== (int) $roster->section_id
            || (int) $assignment->term_offering_id !== (int) $roster->term_offering_id
            || (int) $assignment->faculty_user_id !== (int) $roster->faculty_user_id
            || ($submitting && (int) $assignment->faculty_user_id !== (int) $actor->id)) {
            throw new GradeRosterLockedException('The designated Faculty assignment changed. Refresh the roster before continuing.', GradeRosterLockedException::ReasonNotDesignated);
        }

        $snapshot = $this->membership->membershipSnapshot($roster, $actor);
        if (! $snapshot['isCurrent']) {
            throw new GradeRosterLockedException('Official class membership changed. Refresh and resubmit the complete roster before continuing.', GradeRosterLockedException::ReasonStale);
        }
    }
}
