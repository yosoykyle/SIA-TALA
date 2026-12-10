<?php

namespace App\Actions\Enrollment;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Grades\LapseOverdueIncompleteGrades;
use App\Actions\StudentLifecycle\HoldEvaluationService;
use App\Models\AdmissionApplication;
use App\Models\Enrollment;
use App\Models\RegistrationCaseEvent;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use App\Support\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StartRegistrationCase
{
    public function __construct(
        private readonly ReadyApplicantProjectionQuery $readyApplicants,
        private readonly AdmissionDeadlineStatus $admissionDeadlines,
        private readonly CalendarPhaseGateService $calendarPhaseGate,
        private readonly RegistrationSelectionBasisResolver $selectionBasisResolver,
        private readonly EnrollmentStartReadinessQuery $startReadiness,
    ) {}

    public function forReadyApplicant(
        AdmissionApplication $application,
        Term $term,
        User $actor,
        string $startMethod = 'SelfService',
        ?string $authorityReference = null,
        bool $allowUnreadyFeeOrTimetableOverride = false,
    ): Enrollment {
        if (! $actor->canAuthenticate()) {
            throw new AuthorizationException('Only an active authorized user may start a Registration Case.');
        }

        if ((int) $application->user_id !== (int) $actor->id
            && ! $actor->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only the Applicant or authorized Registrar may start this Registration Case.');
        }

        $projection = $this->readyApplicants->forApplication($application);

        if ($projection['ready'] !== true || (int) $projection['term_id'] !== (int) $term->id) {
            throw ValidationException::withMessages(['application' => 'The Applicant is not Ready for Enrollment in this exact Term.']);
        }

        $hasActiveCase = Enrollment::query()
            ->where('credential_user_id', $application->user_id)
            ->where('admission_application_id', $application->id)
            ->where('term_id', $term->id)
            ->whereNull('cancelled_at')
            ->whereIn('canonical_outcome', [Enrollment::OutcomeInProgress, Enrollment::OutcomeOfficiallyEnrolled])
            ->exists();

        if (! $hasActiveCase) {
            $this->assertAdmissionDeadlineAllowsStart($application);
        }

        $enrollment = $this->createOrReturn(
            credentialUser: $application->user()->firstOrFail(),
            term: $term,
            actor: $actor,
            selectionBasis: $this->selectionBasisResolver->forApplicant($application),
            startMethod: $startMethod,
            application: $application,
            studentProfile: null,
            authorityReference: $authorityReference,
            expectedAdmissionSource: array_intersect_key($projection, array_flip(['user_id', 'submission_version_id', 'decision_id', 'clearance_id'])),
            allowUnreadyFeeOrTimetableOverride: $allowUnreadyFeeOrTimetableOverride,
        );

        return app(PrepareStandardRegistration::class)->execute($enrollment, $actor);
    }

    public function forContinuingStudent(
        StudentProfile $studentProfile,
        Term $term,
        User $actor,
        string $startMethod = 'SelfService',
        ?string $authorityReference = null,
        bool $allowUnreadyFeeOrTimetableOverride = false,
    ): Enrollment {
        if (! $actor->canAuthenticate()) {
            throw new AuthorizationException('Only an active authorized user may start a Registration Case.');
        }

        if ((int) $studentProfile->user_id !== (int) $actor->id
            && ! $actor->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only the Student or authorized Registrar may start this Registration Case.');
        }

        if ($studentProfile->blocksEnrollmentByLifecycle()) {
            throw ValidationException::withMessages(['student_profile' => 'The Student lifecycle does not allow registration.']);
        }

        app(LapseOverdueIncompleteGrades::class)->lapseForStudent($studentProfile);

        $this->assertNoBlockingEnrollmentHold($studentProfile, $term);

        $selectionBasis = $this->resolveContinuingSelectionBasis($studentProfile, $term);

        $enrollment = $this->createOrReturn(
            credentialUser: $studentProfile->user()->firstOrFail(),
            term: $term,
            actor: $actor,
            selectionBasis: $selectionBasis,
            startMethod: $startMethod,
            application: null,
            studentProfile: $studentProfile,
            authorityReference: $authorityReference,
            expectedAdmissionSource: null,
            allowUnreadyFeeOrTimetableOverride: $allowUnreadyFeeOrTimetableOverride,
        );

        return app(PrepareStandardRegistration::class)->execute($enrollment, $actor);
    }

    /** @param array{user_id: int, submission_version_id: int|null, decision_id: int|null, clearance_id: int|null}|null $expectedAdmissionSource */
    private function createOrReturn(
        User $credentialUser,
        Term $term,
        User $actor,
        string $selectionBasis,
        string $startMethod,
        ?AdmissionApplication $application,
        ?StudentProfile $studentProfile,
        ?string $authorityReference,
        ?array $expectedAdmissionSource = null,
        bool $allowUnreadyFeeOrTimetableOverride = false,
    ): Enrollment {
        $actorIsRegistrar = $actor->hasRole(User::StaffRoleRegistrar);

        if (! in_array($startMethod, ['SelfService', 'RegistrarAssisted', 'LateAuthority'], true)) {
            throw ValidationException::withMessages(['start_method' => 'Select an approved start method.']);
        }

        if ($startMethod === 'LateAuthority' && blank($authorityReference)) {
            throw ValidationException::withMessages(['authority_reference' => 'Late registration requires recorded institutional authority.']);
        }

        if ($startMethod === 'SelfService' && (int) $actor->id !== (int) $credentialUser->id) {
            throw new AuthorizationException('Self-service registration may be started only by the owning learner.');
        }

        if (in_array($startMethod, ['RegistrarAssisted', 'LateAuthority'], true)) {
            if (! $actorIsRegistrar) {
                throw new AuthorizationException('Assisted and late registration methods require authorized Registrar staff.');
            }

            SeparationOfDuties::authorizeNotSelf($actor, (int) $credentialUser->id);
        }

        if ($term->state === Term::StateClosed) {
            throw ValidationException::withMessages([
                'term' => 'This term is closed and no longer accepts new enrollments.',
            ]);
        }

        if ($startMethod !== 'LateAuthority') {
            $this->calendarPhaseGate->assertEnrollmentWindowOpen($term->id);
        }

        return DB::transaction(function () use ($credentialUser, $term, $actor, $selectionBasis, $startMethod, $application, $studentProfile, $authorityReference, $expectedAdmissionSource, $allowUnreadyFeeOrTimetableOverride, $actorIsRegistrar): Enrollment {
            User::query()->whereKey($credentialUser->id)->lockForUpdate()->firstOrFail();
            $term = Term::query()->whereKey($term->id)->lockForUpdate()->firstOrFail();
            if ($term->state === Term::StateClosed) {
                throw ValidationException::withMessages([
                    'term' => 'This term is closed and no longer accepts new enrollments.',
                ]);
            }
            $actor = $actor->fresh();
            if (! $actor instanceof User || ! $actor->canAuthenticate()) {
                throw new AuthorizationException('An active authorized user must start this Registration Case.');
            }
            if ($studentProfile instanceof StudentProfile) {
                $studentProfile = StudentProfile::query()->lockForUpdate()->findOrFail($studentProfile->id);
                if ($studentProfile->blocksEnrollmentByLifecycle() || ((int) $actor->id !== (int) $studentProfile->user_id && ! $actor->hasRole(User::StaffRoleRegistrar))) {
                    throw new AuthorizationException('The active owning Student or authorized Registrar must start this Registration Case.');
                }
                $this->assertNoBlockingEnrollmentHold($studentProfile, $term);
                $selectionBasis = $this->resolveContinuingSelectionBasis($studentProfile, $term);
                if ($startMethod === 'SelfService' && ! Enrollment::query()->where('credential_user_id', $credentialUser->id)->where('term_id', $term->id)->exists()) {
                    $entry = app(RegistrationEntryContext::class)->forUser($actor, $term);
                    if ((int) $entry['term']?->id !== (int) $term->id || ! $entry['can_start']) {
                        throw ValidationException::withMessages(['term' => $entry['reason'] ?? 'Open the current exact-Term enrollment workspace.']);
                    }
                }
            }
            if ($startMethod !== 'LateAuthority') {
                $this->calendarPhaseGate->assertEnrollmentWindowOpen($term->id);
                app(RegistrationWindowApplicability::class)->assertPermitted($term, $selectionBasis, $application !== null);
            }
            if ($application instanceof AdmissionApplication) {
                $application = AdmissionApplication::query()->lockForUpdate()->findOrFail($application->id);
                $actor = $actor->fresh();
                if (! $actor instanceof User || ! $actor->canAuthenticate()
                    || ($actor->id !== $credentialUser->id && ! $actor->hasRole(User::StaffRoleRegistrar))) {
                    throw new AuthorizationException('The active Applicant or authorized Registrar must start this Registration Case.');
                }
                $current = $this->readyApplicants->forApplication($application);
                $currentSource = array_intersect_key($current, array_flip(['user_id', 'submission_version_id', 'decision_id', 'clearance_id']));
                if (! $current['ready'] || $current['term_id'] !== $term->id || $currentSource !== $expectedAdmissionSource) {
                    throw ValidationException::withMessages(['application' => 'The admissions readiness source changed. Refresh the current application before starting enrollment in this exact Term.']);
                }
                $selectionBasis = $this->selectionBasisResolver->forApplicant($application);
                if ($startMethod !== 'LateAuthority') {
                    $this->calendarPhaseGate->assertEnrollmentWindowOpen($term->id);
                }
            }

            $existing = Enrollment::query()
                ->where('credential_user_id', $credentialUser->id)
                ->where('term_id', $term->id)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof Enrollment) {
                if ($application instanceof AdmissionApplication && $existing->admission_application_id !== $application->id) {
                    throw ValidationException::withMessages(['application' => 'This account already has a Registration Case for this Term under another application. Open the existing case or contact the Registrar.']);
                }

                return $existing;
            }

            if ($application instanceof AdmissionApplication) {
                $this->assertAdmissionDeadlineAllowsStart($application);
            }

            $program = $application?->loadMissing('program')->program
                ?? $studentProfile?->loadMissing('program')->program;

            $readiness = $this->startReadiness->evaluate(
                term: $term,
                program: $program,
                checkEnrollmentWindow: $startMethod !== 'LateAuthority',
            );

            $usedUnreadyOverride = false;
            if (! $readiness['ready']) {
                $canOverride = $allowUnreadyFeeOrTimetableOverride
                    && $actorIsRegistrar
                    && (
                        $startMethod === 'LateAuthority'
                        || ($startMethod === 'RegistrarAssisted' && $selectionBasis === Enrollment::SelectionIndividuallyAdvised)
                    );

                if (! $canOverride) {
                    throw ValidationException::withMessages([
                        'readiness' => $startMethod === 'SelfService'
                            ? ($readiness['learner_message'] ?? 'Enrollment cannot start yet for this program and term.')
                            : ($readiness['registrar_message'] ?? 'Enrollment cannot start yet for this program and term.'),
                    ]);
                }

                $usedUnreadyOverride = true;
            }

            $enrollment = Enrollment::query()->create([
                'credential_user_id' => $credentialUser->id,
                'admission_application_id' => $application?->id,
                'student_profile_id' => $studentProfile?->id,
                'term_id' => $term->id,
                'case_reference' => 'REG-'.Str::upper((string) Str::ulid()),
                'selection_basis' => $selectionBasis,
                'canonical_outcome' => Enrollment::OutcomeInProgress,
                'status' => 'pending_review',
                'student_type' => null,
                'started_by' => $actor->id,
                'start_method' => $startMethod,
                'started_at' => now(),
                'status_reason' => $usedUnreadyOverride
                    ? 'Registration Case started under Registrar override while Fee Plan or Timetable is pending.'
                    : 'Registration Case started from authoritative source facts.',
            ]);

            RegistrationCaseEvent::query()->create([
                'enrollment_id' => $enrollment->id,
                'sequence' => 1,
                'event_type' => 'Started',
                'from_outcome' => null,
                'to_outcome' => Enrollment::OutcomeInProgress,
                'reason' => $startMethod,
                'authority_reference' => $authorityReference,
                'actor_id' => $actor->id,
                'recorded_at' => now(),
            ]);

            return $enrollment->refresh();
        }, attempts: 3);
    }

    private function assertAdmissionDeadlineAllowsStart(AdmissionApplication $application): void
    {
        $application->loadMissing('admissionCycle');
        $deadline = $this->admissionDeadlines->for($application);

        if ($deadline['status'] !== null) {
            throw ValidationException::withMessages([
                'application' => $deadline['reason'] ?? 'This application deadline has passed and enrollment can no longer start.',
            ]);
        }
    }

    private function assertNoBlockingEnrollmentHold(StudentProfile $studentProfile, Term $term): void
    {
        $blockingMessage = app(HoldEvaluationService::class)->blockingEnrollmentMessage(
            $studentProfile,
            term: $term,
        );

        if ($blockingMessage !== null) {
            throw ValidationException::withMessages([
                'hold' => $blockingMessage,
            ]);
        }
    }

    private function resolveContinuingSelectionBasis(StudentProfile $studentProfile, Term $term): string
    {
        $selectionBasis = $this->selectionBasisResolver->forContinuingStudent($studentProfile, $term);

        if ($selectionBasis === Enrollment::SelectionStandardCurriculum
            && app(PrepareStandardRegistration::class)->hasPartialSatisfiedPosition($studentProfile, $term)) {
            return Enrollment::SelectionIndividuallyAdvised;
        }

        return $selectionBasis;
    }
}
