<?php

namespace App\Actions\Academics;

use App\Models\AcademicDecision;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Automatically reconciles stale Irregular standing / ADVISING_REQUIRED decisions back to
 * Regular once all underlying academic deficiencies (INC, failed, dropped, etc.) are resolved (#94).
 */
class ReconcileStudentAcademicStanding
{
    public function __construct(
        private readonly IrregularStudentReasons $reasons,
    ) {}

    public function execute(
        StudentProfile $student,
        ?User $actor = null,
        string $reason = 'Standing automatically reconciled to Regular after deficient or incomplete grades were resolved.',
    ): bool {
        OfficialCourseResultProjection::clearCache((int) $student->id);

        $freshStudent = StudentProfile::query()->find($student->id);
        if (! $freshStudent instanceof StudentProfile) {
            return false;
        }

        $schoolDate = today(config('app.display_timezone', 'Asia/Manila'))->toDateString();

        $activeAdvisingDecisions = AcademicDecision::query()
            ->where('student_profile_id', $freshStudent->id)
            ->where('state', AcademicDecision::StateActive)
            ->where('effect', AcademicDecision::EffectAdvisingRequired)
            ->whereDate('effective_from', '<=', $schoolDate)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $schoolDate))
            ->get();

        $hasOtherBlockingDecision = AcademicDecision::query()
            ->where('student_profile_id', $freshStudent->id)
            ->where('state', AcademicDecision::StateActive)
            ->whereIn('effect', [AcademicDecision::EffectBlocked, AcademicDecision::EffectPendingDecision])
            ->whereDate('effective_from', '<=', $schoolDate)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $schoolDate))
            ->exists();

        if ($hasOtherBlockingDecision) {
            return false;
        }

        $needsReconciliation = $freshStudent->academic_standing === StudentProfile::StandingIrregular
            || $activeAdvisingDecisions->isNotEmpty();

        if (! $needsReconciliation) {
            return false;
        }

        $review = $this->reasons->forStudent($freshStudent);
        $nonDecisionReasons = collect($review['reasons'] ?? [])
            ->reject(fn (array $item): bool => ($item['code'] ?? null) === IrregularStudentReasons::ReasonRegistrarDecision);

        if (($review['unresolved_deficiency_count'] ?? 0) > 0 || $nonDecisionReasons->isNotEmpty()) {
            return false;
        }

        if ($activeAdvisingDecisions->isNotEmpty()) {
            AcademicDecision::query()
                ->whereIn('id', $activeAdvisingDecisions->pluck('id')->all())
                ->update(['state' => AcademicDecision::StateSuperseded]);

            activity()
                ->performedOn($freshStudent)
                ->causedBy($actor)
                ->event('academic_standing_reconciled')
                ->withProperties([
                    'superseded_decision_ids' => $activeAdvisingDecisions->pluck('id')->all(),
                    'reason' => trim($reason),
                ])
                ->log('Superseded stale advising decision after deficiencies were resolved');
        }

        if ($freshStudent->academic_standing === StudentProfile::StandingIrregular) {
            $freshStudent->update(['academic_standing' => StudentProfile::StandingRegular]);
        }

        Cache::forget(IrregularStudentReasons::ReviewCountCacheKey);

        return true;
    }
}
