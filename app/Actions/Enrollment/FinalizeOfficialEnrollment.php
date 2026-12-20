<?php

namespace App\Actions\Enrollment;

use App\Actions\Grades\SynchronizeOfficialGradeRoster;
use App\Models\AdmissionApplication;
use App\Models\Assessment;
use App\Models\CorVersion;
use App\Models\CourseEnrollment;
use App\Models\Enrollment;
use App\Models\EnrollmentSeatReservation;
use App\Models\RegistrationIdentityConfirmationVersion;
use App\Models\RegistrationProposalVersion;
use App\Models\StudentProfile;
use App\Models\TermAccount;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class FinalizeOfficialEnrollment
{
    public const AutomaticIssuerName = 'System — Auto-finalized on Registrar-approved load & Accounting-cleared fee';

    public function __construct(
        private readonly RegistrationReadinessQuery $readiness,
        private readonly RegistrationPlacementValidator $placementValidator,
        private readonly AllocateStudentNumber $studentNumbers,
        private readonly RegistrationNotificationLedger $notifications,
        private readonly SynchronizeOfficialGradeRoster $rosters,
        private readonly ConfirmRegistrationIdentity $identityConfirmations,
        private readonly ?ResolveEnrollmentStudentSection $studentSections = null,
    ) {}

    private function studentSections(): ResolveEnrollmentStudentSection
    {
        return $this->studentSections ?? app(ResolveEnrollmentStudentSection::class);
    }

    public function execute(
        Enrollment $enrollment,
        User $actor,
        ?string $remark = null,
        ?CarbonImmutable $recordedAt = null,
        ?int $expectedProposalVersionId = null,
    ): Enrollment {
        $this->assertNotSelfFinalization($enrollment, $actor);

        Gate::forUser($actor)->authorize('officiallyEnroll', $enrollment);

        return $this->finalize(
            enrollment: $enrollment,
            actor: $actor,
            trigger: null,
            remark: $remark,
            recordedAt: $recordedAt,
            expectedProposalVersionId: $expectedProposalVersionId,
        );
    }

    /**
     * Internal system finalization path invoked post-commit by AttemptAutoOfficialEnrollment.
     */
    public function executeAutomatic(
        Enrollment $enrollment,
        AutoFinalizationTrigger $trigger,
        ?CarbonImmutable $recordedAt = null,
    ): Enrollment {
        return $this->finalize(
            enrollment: $enrollment,
            actor: null,
            trigger: $trigger,
            remark: null,
            recordedAt: $recordedAt,
            expectedProposalVersionId: null,
        );
    }

    private function finalize(
        Enrollment $enrollment,
        ?User $actor,
        ?AutoFinalizationTrigger $trigger,
        ?string $remark,
        ?CarbonImmutable $recordedAt,
        ?int $expectedProposalVersionId,
    ): Enrollment {
        $isAutomatic = $actor === null;
        $recordedAt ??= CarbonImmutable::now(config('app.timezone'));
        $newlyFinalized = false;

        $official = DB::transaction(function () use (
            $enrollment,
            $actor,
            $trigger,
            $isAutomatic,
            $remark,
            $recordedAt,
            $expectedProposalVersionId,
            &$newlyFinalized,
        ): Enrollment {
            $locked = Enrollment::query()
                ->with([
                    'credentialUser.roles', 'admissionApplication.program', 'studentProfile.program', 'studentSection',
                    'currentProposalVersion.items.reservation', 'currentProposalVersion.items.section.cohorts', 'currentProposalVersion.timetableVersion',
                    'termAccount.assessments.obligations', 'term',
                ])
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $isAutomatic) {
                $this->assertNotSelfFinalization($locked, $actor);
            }

            if ($expectedProposalVersionId !== null
                && (int) $locked->current_proposal_version_id !== $expectedProposalVersionId) {
                throw ValidationException::withMessages([
                    'proposal' => 'The proposal changed after this decision was opened. Review the current subjects before finalizing enrollment.',
                ]);
            }

            if ($locked->canonical_outcome === Enrollment::OutcomeOfficiallyEnrolled
                && $locked->current_cor_version_id !== null) {
                $this->rosters->forSections($locked->courseEnrollments()->where('is_current', true)->where('status', CourseEnrollment::StatusActive)->pluck('section_id')->all(), $actor);

                return $locked;
            }

            if ($locked->canonical_outcome !== Enrollment::OutcomeInProgress) {
                throw ValidationException::withMessages(['case' => 'Only an active Registration Case may be finalized.']);
            }

            $locked->setRelation('credentialUser', User::query()->whereKey($locked->credential_user_id)->lockForUpdate()->firstOrFail());
            if (! TermAccount::query()->where('enrollment_id', $locked->id)->lockForUpdate()->first() instanceof TermAccount) {
                throw ValidationException::withMessages(['readiness' => 'Accounting must assess the current reserved proposal before finalization.']);
            }
            if ($locked->admission_application_id !== null) {
                $locked->setRelation('admissionApplication', AdmissionApplication::query()->whereKey($locked->admission_application_id)->lockForUpdate()->firstOrFail());
            }

            $proposal = RegistrationProposalVersion::query()
                ->with(['items.reservation', 'items.section.cohorts', 'confirmation', 'timetableVersion'])
                ->whereKey($locked->current_proposal_version_id)
                ->lockForUpdate()
                ->first();
            $assessment = Assessment::query()
                ->with('obligations')
                ->where('enrollment_id', $locked->id)
                ->where('state', Assessment::StateActive)
                ->latest('version')
                ->lockForUpdate()
                ->first();

            if (! $proposal instanceof RegistrationProposalVersion || ! $assessment instanceof Assessment) {
                throw ValidationException::withMessages(['readiness' => 'Current proposal and assessment authority are required.']);
            }

            EnrollmentSeatReservation::query()
                ->where('enrollment_id', $locked->id)
                ->lockForUpdate()
                ->get();

            $this->placementValidator->assertCurrent($locked, $proposal, lockForUpdate: true);

            $readiness = $this->readiness->for($locked);
            if ($readiness['ready'] !== true) {
                throw ValidationException::withMessages(['readiness' => 'Official enrollment is blocked by: '.implode(', ', $readiness['blockers']).'.']);
            }

            $this->rosters->assertSectionsAcceptAdditions($proposal->items->pluck('section_id')->all());

            $identityConfirmation = null;
            if (! ($locked->studentProfile instanceof StudentProfile)) {
                if ($locked->admissionApplication === null) {
                    throw ValidationException::withMessages(['identity' => 'A first Student activation requires the admitted Application source.']);
                }

                $identityConfirmation = $this->identityConfirmations->latestMatching($locked, $locked->admissionApplication);
            }

            $studentProfile = $this->activateStudent($locked, $proposal, $recordedAt, $identityConfirmation);
            $studentProfile->loadMissing('program');
            $officialCourses = [];

            foreach ($proposal->items as $item) {
                $reservation = $item->reservation;
                if (! $reservation instanceof EnrollmentSeatReservation
                    || $reservation->status !== EnrollmentSeatReservation::StatusActive) {
                    throw ValidationException::withMessages(['placement' => 'Every proposal item needs one active reservation.']);
                }

                $course = CourseEnrollment::query()->firstOrCreate(
                    [
                        'enrollment_id' => $locked->id,
                        'term_offering_id' => $item->term_offering_id,
                    ],
                    [
                        'section_id' => $item->section_id,
                        'registration_proposal_item_id' => $item->id,
                        'published_timetable_version_id' => $proposal->published_timetable_version_id,
                        'change_source' => 'InitialFinalization',
                        'effective_from' => $recordedAt,
                        'is_current' => true,
                        'status' => CourseEnrollment::StatusActive,
                        'units_snapshot' => $item->units_snapshot,
                        'added_at' => $recordedAt,
                        'status_reason' => 'Created atomically from the confirmed Registration Proposal.',
                    ],
                );
                $reservation->update([
                    'course_enrollment_id' => $course->id,
                    'status' => EnrollmentSeatReservation::StatusConverted,
                    'converted_at' => $recordedAt,
                    'lock_version' => $reservation->lock_version + 1,
                ]);
                $officialCourses[] = [
                    'course_enrollment_id' => $course->id,
                    'proposal_item_id' => $item->id,
                    'section_id' => $item->section_id,
                    'section_code' => $item->section?->code,
                    'course_code' => $item->course_code_snapshot,
                    'course_title' => $item->course_title_snapshot,
                    'units' => $item->units_snapshot,
                    'scheduling_treatment' => $item->scheduling_treatment_snapshot,
                    'contact_hours' => $item->contact_hours_snapshot,
                    'meetings' => $item->meeting_snapshot,
                ];
            }

            $financeSatisfaction = [
                'state' => 'Satisfied at finalization',
                'source' => 'EnrollmentPaymentRequirementProjection',
                'assessment_id' => $assessment->id,
                'assessment_version' => $assessment->version,
                'recorded_at' => $recordedAt->toIso8601String(),
            ];
            if ($trigger !== null) {
                $financeSatisfaction['trigger_type'] = $trigger->triggerType;
                $financeSatisfaction['trigger_reference'] = $trigger->triggerReference;
                $financeSatisfaction['payment_id'] = $trigger->paymentId;
                $financeSatisfaction['cleared_by_user_id'] = $trigger->clearedByUserId;
            }

            $finalizationMode = $isAutomatic
                ? Enrollment::FinalizationModeAutomatic
                : Enrollment::FinalizationModeManual;

            $hadStudentSection = $locked->student_section_id !== null;
            $resolvedStudentSection = $hadStudentSection
                ? $locked->studentSection
                : $this->studentSections()->resolveForEnrollment($locked, $proposal);

            $corSnapshot = [
                'case_reference' => $locked->case_reference,
                'student_number' => $studentProfile->student_number,
                'student_name' => collect([$studentProfile->first_name, $studentProfile->middle_name, $studentProfile->last_name])->filter()->implode(' '),
                'program_id' => $studentProfile->program_id,
                'program_code' => $studentProfile->program?->code,
                'program_name' => $studentProfile->program?->name,
                'curriculum_version_id' => $studentProfile->curriculum_version_id,
                'student_section_id' => $resolvedStudentSection?->id,
                'student_section_reference' => $resolvedStudentSection?->reference,
                // #117: every curriculum year the subjects come from, so the COR can show the highest one.
                'represented_curriculum_levels' => $this->representedCurriculumLevels($proposal),
                'term_id' => $locked->term_id,
                'term_label' => $locked->term?->label,
                'proposal_version_id' => $proposal->id,
                'selection_basis' => $locked->selection_basis,
                'identity_confirmation_version_id' => $identityConfirmation?->id,
                'identity_source_hash' => $locked->admissionApplication !== null
                    ? $this->identityConfirmations->sourceHash($this->identityConfirmations->sourceSnapshot($locked->admissionApplication))
                    : null,
                'published_timetable_version_id' => $proposal->published_timetable_version_id,
                'assessment_id' => $assessment->id,
                'assessment_version' => $assessment->version,
                'assessment_basis' => $assessment->assessment_basis,
                'fee_plan_id' => $assessment->fee_plan_id,
                'assessment_authority_reference' => $assessment->authority_reference,
                'assessment_authority_date' => $assessment->authority_date?->toDateString(),
                'assessment_total' => $assessment->total,
                'term_account_id' => $assessment->term_account_id,
                'finalization_mode' => $finalizationMode,
                'finance_satisfaction' => $financeSatisfaction,
                'fees' => $assessment->lines()->orderBy('id')->get()->map(fn ($line): array => [
                    'label' => $line->description_snapshot,
                    'amount' => $line->amount,
                ])->all(),
                'courses' => $officialCourses,
                'issued_by_user_id' => $actor?->id,
                'issued_by_name' => $isAutomatic ? self::AutomaticIssuerName : $actor->getFilamentName(),
                'issued_at' => $recordedAt->toIso8601String(),
            ];
            $cor = CorVersion::query()->firstOrCreate(
                ['enrollment_id' => $locked->id, 'version' => 1],
                [
                    'supersedes_version_id' => null,
                    'registration_proposal_version_id' => $proposal->id,
                    'assessment_id' => $assessment->id,
                    'published_timetable_version_id' => $proposal->published_timetable_version_id,
                    'snapshot' => $corSnapshot,
                    'content_hash' => hash('sha256', json_encode($corSnapshot, JSON_THROW_ON_ERROR)),
                    'issued_by' => $actor?->id,
                    'issued_at' => $recordedAt,
                ],
            );

            $locked->update([
                'student_profile_id' => $studentProfile->id,
                'student_section_id' => $locked->student_section_id ?? $resolvedStudentSection?->id,
                'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
                'status' => 'officially_enrolled',
                'current_cor_version_id' => $cor->id,
                'registered_at' => $locked->registered_at ?? $recordedAt,
                'officially_enrolled_at' => $recordedAt,
                'finalized_by' => $actor?->id,
                'finalization_mode' => $finalizationMode,
                'status_reason' => $isAutomatic
                    ? 'System automatically completed official enrollment after Registrar-approved load and Accounting clearance.'
                    : ($remark ?: 'Registrar completed official enrollment from current verified sources.'),
                'lock_version' => $locked->lock_version + 1,
            ]);

            if (! $hadStudentSection && $resolvedStudentSection instanceof TermCohort) {
                $activityLogger = activity()
                    ->performedOn($locked)
                    ->event('student_section_auto_assigned')
                    ->withProperties([
                        'term_id' => $locked->term_id,
                        'selection_basis' => $locked->selection_basis,
                        'after' => [
                            'id' => $resolvedStudentSection->id,
                            'reference' => $resolvedStudentSection->reference,
                        ],
                    ]);

                if ($actor instanceof User) {
                    $activityLogger->causedBy($actor);
                }

                $activityLogger->log('Student section automatically assigned on official enrollment');
            }

            $this->rosters->forSections($proposal->items->pluck('section_id')->all(), $actor);
            $newlyFinalized = true;

            return $locked->refresh()->load(['studentProfile.user', 'studentSection', 'courseEnrollments.section', 'currentCorVersion']);
        }, attempts: 3);

        if ($newlyFinalized || ! $isAutomatic) {
            $this->notifications->recordOfficialEnrollment($official, $trigger?->paymentSummary);
        }

        return $official;
    }

    private function activateStudent(
        Enrollment $enrollment,
        RegistrationProposalVersion $proposal,
        CarbonImmutable $recordedAt,
        ?RegistrationIdentityConfirmationVersion $identityConfirmation,
    ): StudentProfile {
        $existing = StudentProfile::query()->where('user_id', $enrollment->credential_user_id)->lockForUpdate()->first();
        if ($existing instanceof StudentProfile) {
            if ($existing->entry_academic_year_id === null) {
                $resolvedAcademicYearId = $existing->entryTerm?->academic_year_id ?? $enrollment->term?->academic_year_id;

                if ($resolvedAcademicYearId !== null) {
                    $existing->update(['entry_academic_year_id' => $resolvedAcademicYearId]);
                }
            }

            if ($enrollment->admission_application_id !== null) {
                $this->graduateUserToStudentRole($enrollment->credentialUser);
            }

            return $existing;
        }

        $application = $enrollment->admissionApplication;
        if ($application === null) {
            throw ValidationException::withMessages(['identity' => 'A first Student activation requires the admitted Application source.']);
        }

        $identity = $this->identityConfirmations->sourceSnapshot($application);

        $studentNumber = $this->studentNumbers->execute((int) $recordedAt->format('Y'));
        $profile = StudentProfile::query()->create([
            'user_id' => $enrollment->credential_user_id,
            'applicant_intake_id' => $application->id,
            'student_number' => $studentNumber,
            'entry_term_id' => $enrollment->term_id,
            'entry_academic_year_id' => $enrollment->term?->academic_year_id,
            'first_name' => $identity['first_name'],
            'middle_name' => $identity['middle_name'],
            'last_name' => $identity['last_name'],
            'birth_date' => $identity['birth_date'],
            'prior_identifier' => $identity['prior_identifier'],
            'program_id' => $application->program_id,
            'curriculum_version_id' => $proposal->curriculum_version_id,
            'lifecycle_status' => StudentProfile::LifecycleActive,
            'academic_standing' => StudentProfile::StandingNotYetEvaluated,
            'email' => $identity['email'],
            'phone' => $identity['phone'],
            'address' => $identity['address'],
        ]);

        $enrollment->credentialUser->forceFill([
            'status' => User::StatusActive,
            'username' => $studentNumber,
            'first_name' => $identity['first_name'],
            'middle_name' => $identity['middle_name'],
            'last_name' => $identity['last_name'],
        ])->save();
        $this->graduateUserToStudentRole($enrollment->credentialUser);

        return $profile;
    }

    /**
     * Grant the Student role, retire any Applicant role, and clear cached session roles if acting for self.
     */
    private function graduateUserToStudentRole(User $user): void
    {
        Role::findOrCreate('student', 'web');
        if (! $user->hasAssignedRole('student')) {
            $user->assignRole('student');
        }
        if ($user->hasAssignedRole('applicant')) {
            $user->removeRole('applicant');
        }

        if (auth()->check() && (int) auth()->id() === (int) $user->id) {
            auth()->user()?->unsetRelation('roles')->unsetRelation('studentProfile');
        }
    }

    /**
     * Prevent staff actors from manually finalizing their own enrollment record.
     */
    private function assertNotSelfFinalization(Enrollment $enrollment, User $actor): void
    {
        $subjectUserId = $enrollment->credential_user_id ?? $enrollment->studentProfile?->user_id;

        if ($subjectUserId !== null && (int) $actor->id === (int) $subjectUserId) {
            throw new AuthorizationException('You cannot review, approve, or process your own institutional record. Another authorized staff member must handle it.');
        }
    }

    /**
     * The distinct curriculum year levels of the confirmed subjects, falling back to the unit-load position.
     *
     * @return list<string>
     */
    private function representedCurriculumLevels(RegistrationProposalVersion $proposal): array
    {
        $levels = TermOffering::query()
            ->with('curriculumEntry')
            ->whereIn('id', $proposal->items->pluck('term_offering_id'))
            ->get()
            ->map(fn (TermOffering $offering): ?string => $offering->curriculumEntry?->year_level)
            ->filter(fn (?string $level): bool => filled($level))
            ->unique()
            ->values()
            ->all();

        return $levels !== [] ? $levels : array_values(array_filter([
            data_get($proposal->source_snapshot, 'unit_load.year_level'),
        ]));
    }
}
