<?php

namespace App\Actions\Enrollment;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Calendar\Exceptions\CalendarGateViolation;
use App\Actions\StudentLifecycle\HoldEvaluationService;
use App\Models\AdmissionApplication;
use App\Models\Enrollment;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Queries\Admissions\ReadyApplicantProjectionQuery;
use Illuminate\Validation\ValidationException;

class RegistrationEntryContext
{
    public function __construct(
        private readonly CalendarPhaseGateService $calendar,
        private readonly ReadyApplicantProjectionQuery $readyApplicants,
        private readonly AdmissionDeadlineStatus $admissionDeadlines,
        private readonly RegistrationSelectionBasisResolver $selectionBasis,
        private readonly EnrollmentStartReadinessQuery $startReadiness,
    ) {}

    /**
     * @return array{
     *     term: ?Term,
     *     enrollment: ?Enrollment,
     *     application: ?AdmissionApplication,
     *     student_profile: ?StudentProfile,
     *     can_start: bool,
     *     reason: ?string,
     *     blocked_reason: ?string,
     *     blocked_code: ?string,
     *     missing_fee_plan: bool,
     *     missing_timetable: bool,
     *     guidance_term: ?Term,
     *     context_state: string,
     * }
     */
    public function forUser(User $user, ?Term $requestedTerm = null): array
    {
        $profile = StudentProfile::query()->with('program')->where('user_id', $user->id)->first();
        $cases = Enrollment::query()->with(['term', 'currentProposalVersion.confirmation', 'termAccount', 'admissionApplication', 'studentProfile'])
            ->where('credential_user_id', $user->id)->latest('id')->get();
        $application = null;
        $term = null;
        $reason = null;
        $contextState = 'unavailable';
        $guidanceTerm = null;
        $readiness = null;
        if ($profile instanceof StudentProfile) {
            $evaluatedTerms = $requestedTerm instanceof Term
                ? collect([[
                    'term' => $requestedTerm,
                    'evaluation' => $this->evaluateContinuingTerm($requestedTerm, $profile, checkReadyApplicants: false),
                ]])
                : Term::query()
                    ->with('academicYear')
                    ->where('state', '!=', Term::StateClosed)
                    ->whereHas('calendarPackages', fn ($query) => $query->where('state', TermCalendarPackage::StateActive)
                        ->whereHas('windows', fn ($window) => $window->where('window_type', TermCalendarWindow::TypeEnrollment)))
                    ->orderBy('starts_on')->get()
                    ->map(fn (Term $candidate): array => [
                        'term' => $candidate,
                        'evaluation' => $this->evaluateContinuingTerm($candidate, $profile, checkReadyApplicants: true),
                    ])
                    ->filter(fn (array $entry): bool => $entry['evaluation']['keep'])
                    ->values();

            if ($evaluatedTerms->count() === 1) {
                $entry = $evaluatedTerms->first();
                $term = $guidanceTerm = $entry['term'];
                $contextState = $entry['evaluation']['context_state'];
                $reason = $entry['evaluation']['reason'];
                $readiness = $entry['evaluation']['readiness'] ?? null;
            } else {
                $contextState = $evaluatedTerms->isEmpty() ? 'closed' : 'ambiguous';
                $viewer = auth()->user();
                $isStaffViewer = $viewer instanceof User
                    && (int) $viewer->id !== (int) $user->id
                    && $viewer->hasAnyRole(User::staffRoleNames());
                $reason = $evaluatedTerms->isEmpty()
                    ? ($isStaffViewer
                        ? 'Enrollment is not open for this student right now.'
                        : 'Enrollment is not open for you right now. Ask the Registrar about the next enrollment date.')
                    : ($isStaffViewer
                        ? 'Confirm which term this student can enroll in before starting enrollment.'
                        : 'The Registrar needs to confirm which term you can enroll in before you can start.');
            }
        } else {
            $applications = AdmissionApplication::query()->where('user_id', $user->id)->where('application_state', AdmissionApplication::StateAdmitted)->latest('id')->get();
            $ready = $applications->filter(fn (AdmissionApplication $candidate): bool => $this->readyApplicants->forApplication($candidate)['ready']);
            if ($ready->count() === 1) {
                $application = $ready->first();
                $application->loadMissing(['admissionCycle', 'program']);
                $term = $guidanceTerm = $application->term()->first();
                $deadline = $this->admissionDeadlines->for($application);
                $existingInProgress = $cases->first(fn (Enrollment $candidate): bool => (int) $candidate->term_id === (int) $term?->id
                    && (int) $candidate->admission_application_id === (int) $application->id
                    && $candidate->cancelled_at === null
                    && $candidate->canonical_outcome === Enrollment::OutcomeInProgress);

                if ($deadline['status'] === AdmissionDeadlineStatus::Closed
                    || ($deadline['status'] === AdmissionDeadlineStatus::Expired && ! $existingInProgress instanceof Enrollment)) {
                    $reason = $deadline['reason'] ?? 'Your admission deadline has passed. Contact Admissions support for guidance.';
                } else {
                    try {
                        $this->calendar->assertEnrollmentWindowOpen($term->id);
                        app(RegistrationWindowApplicability::class)->assertPermitted($term, $this->selectionBasis->forApplicant($application), true);
                        $readiness = $this->startReadiness->evaluate($term, $application->program, checkEnrollmentWindow: false);
                        if (! $readiness['ready']) {
                            $contextState = 'blocked_readiness';
                            $reason = $readiness['learner_message'];
                        } else {
                            $contextState = 'open';
                        }
                    } catch (CalendarGateViolation|ValidationException $exception) {
                        $reason = $exception->getMessage();
                        if ($exception instanceof CalendarGateViolation) {
                            $contextState = 'closed';
                        }
                    }
                }
            } else {
                $reason = $ready->isEmpty()
                    ? 'The Registrar needs to finish checking your admission requirements before you can enroll.'
                    : 'The Registrar needs to confirm which application you will use for enrollment.';
            }
        }
        $activeCases = $cases->filter(fn (Enrollment $candidate): bool => $candidate->term?->state === Term::StateActive);
        $unfinished = $activeCases->where('canonical_outcome', Enrollment::OutcomeInProgress);
        $case = $term instanceof Term ? $cases->firstWhere('term_id', $term->id)
            : ($unfinished->count() === 1 ? $unfinished->first() : ($activeCases->count() === 1 ? $activeCases->first() : ($activeCases->isEmpty() ? $cases->first() : null)));
        if (! $term instanceof Term && $activeCases->count() > 1 && $unfinished->count() !== 1) {
            $reason = 'The Registrar needs to confirm your current enrollment term. Your earlier enrollment records remain available.';
            $contextState = 'ambiguous';
        }
        if ($case instanceof Enrollment && ! $term instanceof Term) {
            $term = $case->term;
            $application ??= $case->admissionApplication;
        }

        $canStart = $user->canAuthenticate() && $term instanceof Term && ! $case instanceof Enrollment && $reason === null;
        $isBlockedBeforeStart = ! $canStart && ! $case instanceof Enrollment;
        $blockedReason = $isBlockedBeforeStart ? $reason : null;
        $blockedCode = null;

        if ($isBlockedBeforeStart) {
            $blockedCode = $readiness['blocked_code'] ?? match ($contextState) {
                'closed' => 'window_closed',
                'academic_restriction' => 'academic_restriction',
                'ambiguous' => 'ambiguous_term',
                default => $blockedReason !== null ? 'unavailable' : null,
            };
        }

        return [
            'term' => $term,
            'enrollment' => $case,
            'application' => $application,
            'student_profile' => $profile,
            'can_start' => $canStart,
            'reason' => $reason,
            'blocked_reason' => $blockedReason,
            'blocked_code' => $blockedCode,
            'missing_fee_plan' => $isBlockedBeforeStart && (bool) ($readiness['missing_fee_plan'] ?? false),
            'missing_timetable' => $isBlockedBeforeStart && (bool) ($readiness['missing_timetable'] ?? false),
            'guidance_term' => $guidanceTerm,
            'context_state' => $contextState,
        ];
    }

    /** @return array{keep: bool, context_state: string, reason: ?string, readiness: ?array<string, mixed>} */
    private function evaluateContinuingTerm(Term $candidate, StudentProfile $profile, bool $checkReadyApplicants): array
    {
        try {
            $this->calendar->assertEnrollmentWindowOpen($candidate->id);

            if ($checkReadyApplicants && $candidate->registration_applicability === 'ReadyApplicants') {
                return ['keep' => false, 'context_state' => 'unavailable', 'reason' => null, 'readiness' => null];
            }

            $basis = $this->selectionBasis->forContinuingStudent($profile, $candidate);
            app(RegistrationWindowApplicability::class)->assertPermitted($candidate, $basis, false);

            $blockingMessage = app(HoldEvaluationService::class)
                ->blockingEnrollmentMessage($profile, term: $candidate);
            if ($blockingMessage !== null) {
                return [
                    'keep' => true,
                    'context_state' => 'blocked_financial',
                    'reason' => $blockingMessage,
                    'readiness' => null,
                ];
            }

            $readiness = $this->startReadiness->evaluate($candidate, $profile->program, checkEnrollmentWindow: false);
            if (! $readiness['ready']) {
                return [
                    'keep' => true,
                    'context_state' => 'blocked_readiness',
                    'reason' => $readiness['learner_message'],
                    'readiness' => $readiness,
                ];
            }

            return ['keep' => true, 'context_state' => 'open', 'reason' => null, 'readiness' => $readiness];
        } catch (CalendarGateViolation $exception) {
            return ['keep' => false, 'context_state' => 'closed', 'reason' => $exception->getMessage(), 'readiness' => null];
        } catch (ValidationException $exception) {
            $isAcademicRestriction = isset($exception->errors()['academic_effect']);

            return [
                'keep' => $isAcademicRestriction,
                'context_state' => $isAcademicRestriction ? 'academic_restriction' : 'unavailable',
                'reason' => $exception->getMessage(),
                'readiness' => null,
            ];
        }
    }
}
