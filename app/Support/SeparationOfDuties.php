<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AdmissionApplication;
use App\Models\Enrollment;
use App\Models\FinancialAccommodation;
use App\Models\GradeRoster;
use App\Models\GradeRosterRow;
use App\Models\StudentProfile;
use App\Models\TermAccount;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final class SeparationOfDuties
{
    public const SelfActionMessage = 'You cannot review, approve, or process your own institutional record. Another authorized staff member must handle it.';

    public static function isSelf(User $actor, ?int $subjectUserId): bool
    {
        return $subjectUserId !== null && (int) $actor->getKey() === $subjectUserId;
    }

    /**
     * @throws ValidationException
     */
    public static function assertNotSelf(
        User $actor,
        ?int $subjectUserId,
        string $errorKey = 'separation_of_duties',
        string $message = self::SelfActionMessage,
    ): void {
        if (self::isSelf($actor, $subjectUserId)) {
            throw ValidationException::withMessages([
                $errorKey => $message,
            ]);
        }
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelf(
        User $actor,
        ?int $subjectUserId,
        string $message = self::SelfActionMessage,
    ): void {
        if (self::isSelf($actor, $subjectUserId)) {
            throw new AuthorizationException($message);
        }
    }

    public static function isOwnApplication(User $actor, AdmissionApplication $application): bool
    {
        return self::isSelf(
            $actor,
            $application->user_id !== null ? (int) $application->user_id : null,
        );
    }

    public static function isOwnStudentProfile(User $actor, StudentProfile $studentProfile): bool
    {
        return self::isSelf(
            $actor,
            $studentProfile->user_id !== null ? (int) $studentProfile->user_id : null,
        );
    }

    public static function isOwnEnrollment(User $actor, Enrollment $enrollment): bool
    {
        if (self::isSelf($actor, $enrollment->credential_user_id !== null ? (int) $enrollment->credential_user_id : null)) {
            return true;
        }

        if ($enrollment->student_profile_id !== null) {
            $studentUserId = $enrollment->relationLoaded('studentProfile')
                ? $enrollment->studentProfile?->user_id
                : StudentProfile::query()->whereKey($enrollment->student_profile_id)->value('user_id');

            if (self::isSelf($actor, $studentUserId !== null ? (int) $studentUserId : null)) {
                return true;
            }
        }

        if ($enrollment->admission_application_id !== null) {
            $applicantUserId = $enrollment->relationLoaded('admissionApplication')
                ? $enrollment->admissionApplication?->user_id
                : AdmissionApplication::query()->whereKey($enrollment->admission_application_id)->value('user_id');

            if (self::isSelf($actor, $applicantUserId !== null ? (int) $applicantUserId : null)) {
                return true;
            }
        }

        return false;
    }

    public static function isOwnTermAccount(User $actor, TermAccount $account): bool
    {
        if (self::isSelf($actor, $account->credential_user_id !== null ? (int) $account->credential_user_id : null)) {
            return true;
        }

        if ($account->enrollment_id !== null) {
            $enrollment = $account->relationLoaded('enrollment')
                ? $account->enrollment
                : Enrollment::query()->find($account->enrollment_id);

            if ($enrollment instanceof Enrollment && self::isOwnEnrollment($actor, $enrollment)) {
                return true;
            }
        }

        return false;
    }

    public static function isOwnFinancialAccommodation(User $actor, FinancialAccommodation $accommodation): bool
    {
        if ($accommodation->student_profile_id === null) {
            return false;
        }

        $studentUserId = $accommodation->relationLoaded('studentProfile')
            ? $accommodation->studentProfile?->user_id
            : StudentProfile::query()->whereKey($accommodation->student_profile_id)->value('user_id');

        return self::isSelf($actor, $studentUserId !== null ? (int) $studentUserId : null);
    }

    public static function isOwnGradeRosterRow(User $actor, GradeRosterRow $row): bool
    {
        $row->loadMissing('courseEnrollment.enrollment.studentProfile');
        $enrollment = $row->courseEnrollment?->enrollment;

        return $enrollment instanceof Enrollment && self::isOwnEnrollment($actor, $enrollment);
    }

    public static function isOwnGradeRoster(User $actor, GradeRoster $roster): bool
    {
        if ($roster->relationLoaded('rows')) {
            $roster->loadMissing('rows.courseEnrollment.enrollment.studentProfile');
            $rows = $roster->rows->where('is_current_membership', true);
        } else {
            $rows = $roster->rows()
                ->where('is_current_membership', true)
                ->with('courseEnrollment.enrollment.studentProfile')
                ->get();
        }

        foreach ($rows as $row) {
            if (self::isOwnGradeRosterRow($actor, $row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelfApplication(User $actor, AdmissionApplication $application): void
    {
        self::authorizeNotSelf(
            $actor,
            $application->user_id !== null ? (int) $application->user_id : null,
        );
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelfStudentProfile(User $actor, StudentProfile $studentProfile): void
    {
        if (self::isOwnStudentProfile($actor, $studentProfile)) {
            throw new AuthorizationException(self::SelfActionMessage);
        }
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelfEnrollment(User $actor, Enrollment $enrollment): void
    {
        if (self::isOwnEnrollment($actor, $enrollment)) {
            throw new AuthorizationException(self::SelfActionMessage);
        }
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelfTermAccount(User $actor, TermAccount $account): void
    {
        if (self::isOwnTermAccount($actor, $account)) {
            throw new AuthorizationException(self::SelfActionMessage);
        }
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelfFinancialAccommodation(User $actor, FinancialAccommodation $accommodation): void
    {
        if (self::isOwnFinancialAccommodation($actor, $accommodation)) {
            throw new AuthorizationException(self::SelfActionMessage);
        }
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelfGradeRosterRow(User $actor, GradeRosterRow $row): void
    {
        if (self::isOwnGradeRosterRow($actor, $row)) {
            throw new AuthorizationException(self::SelfActionMessage);
        }
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorizeNotSelfGradeRoster(User $actor, GradeRoster $roster): void
    {
        if (self::isOwnGradeRoster($actor, $roster)) {
            throw new AuthorizationException(self::SelfActionMessage);
        }
    }
}
