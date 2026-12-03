<?php

namespace App\Filament\Applicant\Pages;

use App\Filament\Student\Pages\Enrollment as LearnerEnrollment;
use App\Models\AdmissionApplication;
use App\Models\Enrollment as EnrollmentRecord;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;

class Enrollment extends LearnerEnrollment
{
    public function mount(): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ! static::isEnrollmentAccessibleFor($user)) {
            $this->redirect(Dashboard::getUrl(panel: 'applicant'));
            $this->skipRender();
        }
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('applicant') ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function getHeading(): string
    {
        $case = $this->currentEnrollment();

        if (! $case instanceof EnrollmentRecord) {
            $context = $this->entryContext();
            if (($context['missing_fee_plan'] ?? false) || ($context['missing_timetable'] ?? false)) {
                return 'Enrollment dates are open';
            }
        }

        return parent::getHeading();
    }

    /** Whether the Applicant currently has an admitted non-terminal application or an active in-progress registration case. */
    public static function isEnrollmentAccessibleFor(User $user): bool
    {
        $deadlines = app(AdmissionDeadlineStatus::class);

        $hasActiveCase = EnrollmentRecord::query()
            ->with('admissionApplication.admissionCycle')
            ->where('credential_user_id', $user->id)
            ->whereNull('cancelled_at')
            ->where('canonical_outcome', EnrollmentRecord::OutcomeInProgress)
            ->get()
            ->contains(function (EnrollmentRecord $case) use ($deadlines): bool {
                $application = $case->admissionApplication;
                if (! $application instanceof AdmissionApplication) {
                    return true;
                }

                if (in_array($application->application_state, [
                    AdmissionApplication::StateNotAdmitted,
                    AdmissionApplication::StateWithdrawn,
                ], true)) {
                    return false;
                }

                $deadline = $deadlines->for($application);

                return $deadline['status'] !== AdmissionDeadlineStatus::Closed
                    && ! ($deadline['status'] === AdmissionDeadlineStatus::Expired
                        && $deadline['kind'] === AdmissionDeadlineStatus::KindRequirements);
            });

        if ($hasActiveCase) {
            return true;
        }

        return AdmissionApplication::query()
            ->canonical()
            ->with('admissionCycle')
            ->where('user_id', $user->id)
            ->where('application_state', AdmissionApplication::StateAdmitted)
            ->get()
            ->contains(fn (AdmissionApplication $application): bool => $deadlines->for($application)['status'] === null);
    }
}
