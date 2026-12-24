<?php

namespace App\Actions\Grades;

use App\Models\GradeRoster;
use App\Models\LateGradeAuthorization;
use App\Models\User;
use App\Support\DisplayDate;
use App\Support\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AuthorizeLateGradeEncoding
{
    public function __construct(
        private readonly GradeWindowService $windows,
        private readonly FacultyGradeNotifications $facultyNotifications,
        private readonly GradeChangeRequestService $changeRequests,
    ) {}

    /**
     * Late entry covers returned and overdue classes, and a draft class whose
     * Grade Entry window already closed (for example a class reassigned late).
     */
    public function eligible(GradeRoster $roster): bool
    {
        return in_array($roster->state, [GradeRoster::StateReturned, GradeRoster::StateLateNotSubmitted], true)
            || ($roster->state === GradeRoster::StateDraft && $this->windows->finalizationClosed($roster));
    }

    public function execute(
        GradeRoster $roster,
        string $period,
        Carbon $opensAt,
        Carbon $closesAt,
        string $reason,
        User $approver,
    ): LateGradeAuthorization {
        if (! $approver->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only Registrar staff can authorize late Grade Entry.');
        }

        SeparationOfDuties::authorizeNotSelfGradeRoster($approver, $roster);

        $period = strtolower($period);

        if ($period !== LateGradeAuthorization::PeriodFinal) {
            throw new RuntimeException('Late authority is roster-scoped and applies only to final Grade Entry.');
        }

        if (! $this->eligible($roster)) {
            throw new RuntimeException('Late grade authorization is only available for returned, late-not-submitted, or closed-window draft rosters.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException('Late grade authorization reason is required.');
        }

        if ($opensAt->greaterThanOrEqualTo($closesAt)) {
            throw new RuntimeException('Late grade authorization close time must be after open time.');
        }

        if ($closesAt->copy()->utc()->lessThanOrEqualTo(DisplayDate::now()->utc())) {
            throw new RuntimeException('Late grade authorization close time cannot be in the past.');
        }

        return DB::transaction(function () use ($roster, $period, $opensAt, $closesAt, $reason, $approver): LateGradeAuthorization {
            $roster = GradeRoster::query()->with('termOffering.term')->lockForUpdate()->findOrFail($roster->id);
            SeparationOfDuties::authorizeNotSelfGradeRoster($approver, $roster);

            if (! $this->eligible($roster)) {
                throw new RuntimeException('The roster has changed. Reload it before recording late Grade Entry authority.');
            }

            $activeOverlap = LateGradeAuthorization::query()
                ->where('grade_roster_id', $roster->id)
                ->where('term_offering_id', $roster->term_offering_id)
                ->where('faculty_user_id', $roster->faculty_user_id)
                ->where('grading_period', $period)
                ->where('state', LateGradeAuthorization::StateActive)
                ->where('opens_at', '<', $closesAt)
                ->where('closes_at', '>', $opensAt)
                ->lockForUpdate()
                ->exists();

            if ($activeOverlap) {
                throw new RuntimeException('An active overlapping late grade authorization already exists.');
            }

            $authorization = LateGradeAuthorization::query()->create([
                'grade_roster_id' => $roster->id,
                'term_offering_id' => $roster->term_offering_id,
                'faculty_user_id' => $roster->faculty_user_id,
                'grading_period' => $period,
                'reason' => $reason,
                'approved_by' => $approver->id,
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
                'state' => LateGradeAuthorization::StateActive,
            ]);

            $this->changeRequests->resolveForRoster($roster, $approver, $reason);
            $this->facultyNotifications->lateEntryApproved($authorization);

            return $authorization;
        });
    }
}
