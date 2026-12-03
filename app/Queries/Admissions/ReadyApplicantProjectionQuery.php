<?php

namespace App\Queries\Admissions;

use App\Actions\Calendar\CalendarPhaseGateService;
use App\Actions\Enrollment\EnrollmentStartReadinessQuery;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirement;
use App\Models\ApplicationSubmissionVersion;
use App\Models\Enrollment;
use App\Models\IdentityMatchReview;
use App\Models\PreliminaryEvidenceReview;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\TermCalendarWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * @phpstan-type ReadyApplicantProjection array{
 *     ready: bool,
 *     application_reference: string|null,
 *     application_id: int,
 *     user_id: int,
 *     program_id: int,
 *     term_id: int,
 *     path: string,
 *     decision_id: int|null,
 *     requirement_set_id: int|null,
 *     credential_result_ids: list<int>,
 *     submission_version_id: int|null,
 *     clearance_id: int|null,
 *     clearance_result: string|null,
 *     verified_identifiers: array{lrn: string|null, prior_college_identifier: string|null},
 *     ready_at: string|null,
 *     unresolved_post_enrollment_follow_ups: list<int>,
 *     registration_started: bool,
 *     blockers: list<array{source: string, owner: string, reason: string, recovery: string}>
 * }
 */
class ReadyApplicantProjectionQuery
{
    public function __construct(
        private readonly CalendarPhaseGateService $calendar,
        private readonly EnrollmentStartReadinessQuery $startReadiness,
    ) {}

    /** @return ReadyApplicantProjection */
    public function forApplication(AdmissionApplication $application): array
    {
        $application = AdmissionApplication::query()->findOrFail($application->id);
        $currentSubmission = $application->currentSubmissionVersion()->first();
        $requirementSet = $currentSubmission?->requirementSet()->first();
        $currentDecision = $application->decisions()
            ->whereDoesntHave('successor')
            ->first();
        $blockers = [];
        $snapshot = $currentSubmission instanceof ApplicationSubmissionVersion ? $currentSubmission->snapshot : [];

        if ($currentSubmission?->admission_application_id !== $application->id
            || $requirementSet?->admission_cycle_id !== $application->admission_cycle_id
            || $requirementSet?->application_path !== $application->application_path
            || $application->admissionCycle?->term_id !== $application->term_id
            || (isset($snapshot['term_id']) && (int) $snapshot['term_id'] !== $application->term_id)
            || (isset($snapshot['program_id']) && (int) $snapshot['program_id'] !== $application->program_id)) {
            $blockers[] = $this->blocker('Submitted Application source', 'Registrar',
                'The current submission, requirements or exact Term do not match this application.',
                'Restore the matching application and intake source before enrollment can begin.');
        }

        if (! $currentDecision instanceof AdmissionDecision
            || $currentDecision->decision !== AdmissionDecision::DecisionAdmitted
            || $application->application_state !== AdmissionApplication::StateAdmitted) {
            $blockers[] = $this->blocker(
                'Current Admission Decision',
                'Registrar',
                'The application has no current Admitted decision.',
                'Complete or correct the authorized admission decision.',
            );
        }

        if ($application->identityMatchReviews()
            ->where('outcome', IdentityMatchReview::OutcomePending)
            ->exists()) {
            $blockers[] = $this->blocker(
                'Identity Match Review',
                'Registrar',
                'A private identity warning is unresolved.',
                'Resolve the warning with authorized evidence.',
            );
        }

        if ($requirementSet === null) {
            $blockers[] = $this->blocker(
                'Submitted Application Version',
                'Registrar',
                'No retained requirement-set version is available.',
                'Restore the submitted source version; do not infer current requirements.',
            );
        }

        $clearance = $application->enrollmentClearances()->whereDoesntHave('successor')->first();
        $matchesCurrentSource = $clearance !== null
            && (int) $clearance->application_submission_version_id === (int) $currentSubmission?->id
            && (int) $clearance->admission_decision_id === (int) $currentDecision?->id
            && (int) $currentDecision?->application_submission_version_id === (int) $currentSubmission?->id
            && hash_equals($clearance->identity_source_hash, RegistrarEnrollmentClearance::identitySourceHash($application));

        if (! $matchesCurrentSource || $clearance->result !== RegistrarEnrollmentClearance::ResultCleared
            || ! $clearance->external_checks_confirmed) {
            $blockers[] = $this->blocker(
                'Registrar enrollment clearance',
                'Registrar',
                $matchesCurrentSource && $clearance->result === 'ActionNeeded'
                    ? 'External school checks need attention.'
                    : 'Awaiting current Registrar clearance.',
                $matchesCurrentSource && filled($clearance->safe_instruction)
                    ? $clearance->safe_instruction
                    : 'Contact the Registrar to complete the external checks and record a matching clearance.',
            );
        }

        $credentialResultIds = $application->credentialResults()->orderBy('id')->pluck('id')->all();
        $postEnrollmentFollowUps = [];
        $readyMoments = collect([$currentDecision?->decided_at, $clearance?->recorded_at]);
        $ready = $blockers === [];
        $readyAt = $ready
            ? $readyMoments->filter()->sortBy(fn ($date): int => $date->getTimestamp())->last()?->toIso8601String()
            : null;

        return [
            'ready' => $ready,
            'application_reference' => $application->application_reference,
            'application_id' => $application->id,
            'user_id' => $application->user_id,
            'program_id' => $application->program_id,
            'term_id' => $application->term_id,
            'path' => $application->application_path,
            'decision_id' => $currentDecision?->id,
            'requirement_set_id' => $requirementSet?->id,
            'credential_result_ids' => $credentialResultIds,
            'submission_version_id' => $currentSubmission?->id,
            'clearance_id' => $matchesCurrentSource ? $clearance->id : null,
            'clearance_result' => $matchesCurrentSource ? $clearance->result : null,
            'verified_identifiers' => [
                'lrn' => $application->lrn,
                'prior_college_identifier' => $application->prior_college_identifier,
            ],
            'ready_at' => $readyAt,
            'unresolved_post_enrollment_follow_ups' => $postEnrollmentFollowUps,
            'registration_started' => $this->registrationHasStarted($application),
            'blockers' => $blockers,
        ];
    }

    public function draftCycleIsOpen(AdmissionApplication $application): bool
    {
        $cycle = $application->admissionCycle;

        return $cycle !== null && $cycle->state === AdmissionCycle::StatePublished
            && $cycle->opens_at <= now() && $cycle->closes_at > now();
    }

    public function draftNextAction(AdmissionApplication $application): string
    {
        return $this->draftCycleIsOpen($application)
            ? 'Complete and submit the five-step Application.'
            : 'Inspect or discard your saved Draft. Its Admission Cycle is closed or canceled; saving, uploading, and first submission are unavailable. Contact the Registrar for Cycle guidance.';
    }

    public function preliminaryReviewIsComplete(AdmissionApplication $application): bool
    {
        $requirements = $application->currentSubmissionVersion?->requirementSet?->requirements;
        if ($requirements === null) {
            return false;
        }

        return $requirements
            ->filter(fn (AdmissionRequirement $requirement): bool => $requirement->requiresPreliminaryUpload())
            ->every(function (AdmissionRequirement $requirement) use ($application): bool {
                $evidence = $application->evidenceVersions()
                    ->where('admission_requirement_id', $requirement->id)->latest('id')->first();

                return ($evidence === null ? null : $application->currentPreliminaryReview($evidence))?->result
                    === PreliminaryEvidenceReview::ResultAccepted;
            });
    }

    public function submittedNextAction(AdmissionApplication $application): string
    {
        if (! $application->reviewHasStarted()) {
            return 'Start review of the current submitted application.';
        }
        if ($application->identityMatchReviews()->where('outcome', IdentityMatchReview::OutcomePending)->exists()) {
            return 'Resolve the current private identity warning.';
        }

        return $this->preliminaryReviewIsComplete($application)
            ? 'Record the admission decision using the current reviewed evidence.'
            : 'Review the current required preliminary copies.';
    }

    public function responsibleParty(AdmissionApplication $application): string
    {
        if ($application->application_state === AdmissionApplication::StateAdmitted) {
            $projection = $this->forApplication($application);
            if (! $projection['ready']) {
                return 'Applicant / Registrar';
            }

            return $projection['registration_started'] || ! $this->enrollmentAvailability($application)['available']
                ? 'Registrar'
                : 'Applicant';
        }

        return match ($application->application_state) {
            AdmissionApplication::StateDraft, AdmissionApplication::StateActionNeeded => 'Applicant',
            AdmissionApplication::StateSubmitted => 'Registrar',
            default => 'No active task',
        };
    }

    public function enrollmentNextAction(AdmissionApplication $application): string
    {
        if ($this->registrationHasStarted($application)) {
            return 'Follow the existing Registration Case and its current Registrar instructions; admissions readiness does not change official enrollment.';
        }

        $availability = $this->enrollmentAvailability($application);

        return $availability['available']
            ? 'Enrollment is open. Start enrollment to begin your Registration Case.'
            : $availability['explanation'];
    }

    /**
     * Applicant-facing next step once an admitted Applicant is ready for enrollment (#110 item 5).
     */
    public function applicantEnrollmentNextAction(AdmissionApplication $application): string
    {
        if ($this->registrationHasStarted($application)) {
            return 'Your enrollment has started. Open Enrollment to confirm your subjects and payment, then sign in to your Student account once you are officially enrolled.';
        }

        $availability = $this->enrollmentAvailability($application);

        return $availability['available']
            ? 'Enrollment is open. Open Enrollment to prepare your subjects.'
            : $availability['explanation'];
    }

    /** @return array{available: bool, status: string, explanation: string, opens_at: ?CarbonImmutable, closes_at: ?CarbonImmutable, missing_fee_plan?: bool, missing_timetable?: bool, blocked_code?: ?string} */
    public function enrollmentAvailability(AdmissionApplication $application): array
    {
        $term = $application->term;

        if (! $term) {
            return [
                'available' => false,
                'status' => 'unavailable',
                'explanation' => 'Term record is not found.',
                'opens_at' => null,
                'closes_at' => null,
            ];
        }

        $otherCase = Enrollment::query()->where('credential_user_id', $application->user_id)
            ->where('term_id', $application->term_id)
            ->whereNull('cancelled_at')
            ->whereIn('canonical_outcome', [Enrollment::OutcomeInProgress, Enrollment::OutcomeOfficiallyEnrolled])
            ->where(fn ($query) => $query->whereNull('admission_application_id')->orWhere('admission_application_id', '!=', $application->id))->first();
        if ($otherCase instanceof Enrollment) {
            return ['available' => false, 'status' => 'existing_case',
                'explanation' => 'Your existing Registration Case for this Term uses another retained application. Open that case from application history or contact the Registrar.',
                'opens_at' => null, 'closes_at' => null];
        }

        $package = $this->calendar->activePackage($term->id);

        if (! $package) {
            return [
                'available' => false,
                'status' => 'not_configured',
                'explanation' => 'Enrollment has not opened yet. The official academic calendar package is being prepared by the Registrar.',
                'opens_at' => null,
                'closes_at' => null,
            ];
        }

        $window = $package->windows()
            ->where('window_type', TermCalendarWindow::TypeEnrollment)
            ->first();

        if (! $window) {
            return [
                'available' => false,
                'status' => 'not_configured',
                'explanation' => 'Enrollment has not opened yet. The enrollment window has not been scheduled for this Term.',
                'opens_at' => null,
                'closes_at' => null,
            ];
        }

        $bounds = $this->calendar->windowBounds($window);
        $opensAt = $bounds['opens_at'];
        $closesAt = $bounds['closes_at'];
        $now = CarbonImmutable::now();

        if ($now->lt($opensAt)) {
            return [
                'available' => false,
                'status' => 'upcoming',
                'explanation' => 'Enrollment will open on '.$opensAt->timezone(config('app.display_timezone'))->format('F j, Y, g:i A').'.',
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
            ];
        }

        if ($now->gt($closesAt)) {
            return [
                'available' => false,
                'status' => 'closed',
                'explanation' => 'Ordinary enrollment for this Term closed on '.$closesAt->timezone(config('app.display_timezone'))->format('F j, Y, g:i A').'. Contact the Registrar if you require late-enrollment assistance.',
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
            ];
        }

        $application->loadMissing('program');
        $readiness = $this->startReadiness->evaluate($term, $application->program, checkEnrollmentWindow: false, at: $now);

        if (! $readiness['ready']) {
            return [
                'available' => false,
                'status' => $readiness['blocked_code'] ?? 'not_ready',
                'explanation' => (string) $readiness['learner_message'],
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
                'missing_fee_plan' => $readiness['missing_fee_plan'],
                'missing_timetable' => $readiness['missing_timetable'],
                'blocked_code' => $readiness['blocked_code'],
            ];
        }

        return [
            'available' => true,
            'status' => 'open',
            'explanation' => 'Enrollment is open until '.$closesAt->timezone(config('app.display_timezone'))->format('F j, Y, g:i A').'.',
            'opens_at' => $opensAt,
            'closes_at' => $closesAt,
            'missing_fee_plan' => false,
            'missing_timetable' => false,
            'blocked_code' => null,
        ];
    }

    /**
     * Cleared applications still moving toward enrollment. An officially enrolled case has left Admissions (#99 Scope 8).
     *
     * @return Collection<int, int>
     */
    public function readyApplicationIds(): Collection
    {
        return AdmissionApplication::query()
            ->canonical()
            ->where('application_state', AdmissionApplication::StateAdmitted)
            ->whereNotIn('id', $this->officiallyEnrolledApplicationIds())
            ->orderBy('id')
            ->get()
            ->filter(fn (AdmissionApplication $application): bool => $this->forApplication($application)['ready'])
            ->map(fn (AdmissionApplication $application): int => $application->id)
            ->values();
    }

    /**
     * Applications whose Registration Case is officially enrolled; they no longer belong in any Admissions queue.
     *
     * @return list<int>
     */
    public function officiallyEnrolledApplicationIds(): array
    {
        return Enrollment::query()
            ->whereNotNull('admission_application_id')
            ->where('canonical_outcome', Enrollment::OutcomeOfficiallyEnrolled)
            ->distinct()
            ->pluck('admission_application_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function registrationHasStarted(AdmissionApplication $application): bool
    {
        return Enrollment::query()
            ->where('credential_user_id', $application->user_id)
            ->where('admission_application_id', $application->id)
            ->where('term_id', $application->term_id)
            ->whereNull('cancelled_at')
            ->whereIn('canonical_outcome', [
                Enrollment::OutcomeInProgress,
                Enrollment::OutcomeOfficiallyEnrolled,
            ])
            ->exists();
    }

    /** @return array{source: string, owner: string, reason: string, recovery: string} */
    private function blocker(string $source, string $owner, string $reason, string $recovery): array
    {
        return compact('source', 'owner', 'reason', 'recovery');
    }
}
