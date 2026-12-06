<?php

namespace App\Actions\Grades;

use App\Models\GradeRoster;
use App\Models\GradeRosterVersion;
use App\Models\GradeRosterVersionRow;
use App\Models\Term;
use App\Models\User;
use App\Support\SeparationOfDuties;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SubmitGradeRoster
{
    public function __construct(
        private readonly GradeWindowService $windows,
        private readonly FinalResultPolicy $policy,
        private readonly GradeRosterSourceGuard $sources,
    ) {}

    public function execute(GradeRoster $roster, User $actor, ?int $expectedVersion = null): GradeRoster
    {
        return DB::transaction(function () use ($roster, $actor, $expectedVersion): GradeRoster {
            $locked = GradeRoster::query()->with([
                'rows' => fn ($query) => $query->where('is_current_membership', true)->with('courseEnrollment.enrollment.studentProfile'),
                'teachingAssignment',
                'termOffering.term',
            ])->lockForUpdate()->findOrFail($roster->id);

            SeparationOfDuties::authorizeNotSelfGradeRoster($actor, $locked);

            if ($locked->termOffering?->term?->state === Term::StateClosed) {
                throw ValidationException::withMessages([
                    'term' => 'This term is closed and grade rosters can no longer be submitted.',
                ]);
            }

            $this->sources->assertExpectedVersion($locked, $expectedVersion);
            $this->sources->assertCurrent($locked, $actor, submitting: true);

            if (! in_array($locked->state, [GradeRoster::StateDraft, GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted], true)) {
                throw new GradeRosterLockedException('This roster cannot be submitted from its current state.', in_array($locked->state, [GradeRoster::StateSubmitted, GradeRoster::StateReleased], true) ? GradeRosterLockedException::ReasonAlreadySubmitted : GradeRosterLockedException::ReasonNotEditable);
            }

            if ($locked->rows->isEmpty()) {
                throw new RuntimeException('A roster cannot be submitted without grade rows.');
            }

            if (! $this->windows->isOpen($locked, 'final')) {
                throw new GradeRosterLockedException('The Grade Entry window is closed and no roster late authority is active.', GradeRosterLockedException::ReasonWindowClosed);
            }

            foreach ($locked->rows as $row) {
                if ($row->final_result === null) {
                    throw new RuntimeException('Every current roster row requires one final result before submission.');
                }

                $this->policy->normalize($row->final_result);

                if ($row->final_result === 'INC' && blank($row->inc_completion_note)) {
                    throw new RuntimeException('Each INC result requires a safe completion note before submission.');
                }
            }

            $versionNumber = $locked->current_version_number + 1;
            $version = GradeRosterVersion::query()->create([
                'grade_roster_id' => $locked->id,
                'version_number' => $versionNumber,
                'teaching_assignment_id' => $locked->teaching_assignment_id,
                'membership_signature' => $locked->membership_signature,
                'state' => GradeRosterVersion::StateSubmitted,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ]);

            foreach ($locked->rows as $row) {
                GradeRosterVersionRow::query()->create([
                    'grade_roster_version_id' => $version->id,
                    'grade_roster_row_id' => $row->id,
                    'course_enrollment_id' => $row->course_enrollment_id,
                    'final_result' => $row->final_result,
                    'inc_completion_note' => $row->inc_completion_note,
                    'row_revision' => $row->row_revision,
                ]);
                if ($row->returned_at !== null) {
                    $row->update(['returned_at' => null, 'returned_by' => null, 'return_reason' => null]);
                }
            }

            $locked->update([
                'state' => GradeRoster::StateSubmitted,
                'current_version_number' => $versionNumber,
                'lock_version' => (int) $locked->lock_version + 1,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'return_reason' => null,
            ]);

            return $locked->fresh(['rows', 'versions.rows']);
        }, attempts: 3);
    }
}
