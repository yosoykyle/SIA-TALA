<?php

namespace App\Filament\Student\Pages;

use App\Actions\Academics\CumulativeGwaProjection;
use App\Actions\Academics\CurriculumEvaluation;
use App\Actions\Academics\GradeOutcomePresenter;
use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Academics\StudentYearLevelResolver;
use App\Actions\Completion\OfficialOutputRestrictionService;
use App\Actions\Enrollment\CurrentOfficialEnrollmentResolver;
use App\Actions\Enrollment\RegistrationEntryContext;
use App\Actions\Finance\EnrollmentPaymentRequirementProjection;
use App\Actions\Finance\TermAccountProjection;
use App\Actions\StudentHub\StudentHubPriorityResolver;
use App\Actions\StudentHub\StudentStudyContext;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\ApplicantIntake;
use App\Models\CourseEnrollment;
use App\Models\CurriculumVersion;
use App\Models\DegreeConferral;
use App\Models\Enrollment as EnrollmentRecord;
use App\Models\Hold;
use App\Models\IrregularEnrollmentRequest;
use App\Models\OfficialOutputRestriction;
use App\Models\PaymentEvidenceVersion;
use App\Models\PriorAcademicCredit;
use App\Models\PublicNotice;
use App\Models\RegistrationProposalVersion;
use App\Models\StudentProfile;
use App\Models\User;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;

class Dashboard extends BaseDashboard
{
    protected static ?string $title = 'Overview';

    protected static ?string $navigationLabel = 'Overview';

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.student.pages.enrollment-summary')->viewData(function (): array {
                $user = auth()->user();
                abort_unless($user instanceof User && $user->hasRole('student'), 403);

                $student = $user->studentProfile;
                $student?->loadMissing(['program', 'entryAcademicYear', 'entryTerm.academicYear', 'applicantIntake']);

                $context = app(RegistrationEntryContext::class)->forUser($user);
                $activeOfficialEnrollments = app(CurrentOfficialEnrollmentResolver::class)->allActiveForStudent($user);
                $currentOfficialEnrollment = $activeOfficialEnrollments->first();
                $case = $context['enrollment'] ?? $currentOfficialEnrollment;
                $case?->loadMissing([
                    'term.academicYear',
                    'studentSection',
                    'admissionApplication',
                    'termAccount',
                    'currentProposalVersion.confirmation',
                    'currentProposalVersion.items.termOffering.curriculumEntry.courseSpecification',
                ]);

                $isCompleted = $student?->lifecycle_status === StudentProfile::LifecycleCompleted;
                $isLifecycleBlocked = $student instanceof StudentProfile
                    && $student->blocksEnrollmentByLifecycle()
                    && ! $isCompleted;
                $official = $case instanceof EnrollmentRecord
                    && $case->canonical_outcome === EnrollmentRecord::OutcomeOfficiallyEnrolled
                    && ! $isCompleted
                    && ! $isLifecycleBlocked
                    && $case->status !== 'withdrawn';

                $notice = $student !== null ? app(StudentHubPriorityResolver::class)->resolve($student) : null;
                $activeHolds = $student?->holds()
                    ->where('status', Hold::StatusActive)
                    ->where(fn ($query) => $query->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->get() ?? collect();
                $torRestrictions = $student !== null
                    ? app(OfficialOutputRestrictionService::class)->activeFor($student)
                    : collect();

                $requirement = $case !== null ? app(EnrollmentPaymentRequirementProjection::class)->forEnrollment($case) : null;
                $position = $case?->termAccount !== null ? app(TermAccountProjection::class)->forAccount($case->termAccount) : null;
                $latestEvidence = $case?->termAccount?->paymentEvidenceVersions()->latest('version')->first();
                $irregularRequest = (! $official && $case?->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised)
                    ? IrregularEnrollmentRequest::query()->where('enrollment_id', $case->id)->first()
                    : null;

                $noticeTier = $notice['tier'] ?? null;
                $suppressCompletedGuidance = $isCompleted && $noticeTier === 'Academic Guidance';
                $suppressRedundantPendingReview = $noticeTier === 'Pending Review'
                    && $case instanceof EnrollmentRecord
                    && $case->canonical_outcome === EnrollmentRecord::OutcomeInProgress;

                $urgentNotice = ($suppressCompletedGuidance
                    || $suppressRedundantPendingReview
                    || in_array($noticeTier, ['Schedule Available', 'COR Available', 'Grades Released', 'Informational Notice'], true))
                    ? null
                    : $notice;

                if (! $isCompleted
                    && ! $isLifecycleBlocked
                    && $latestEvidence?->state === PaymentEvidenceVersion::StateRejected
                    && $urgentNotice === null) {
                    $urgentNotice = [
                        'tier' => 'Payment Pending or Rejected',
                        'student_reason' => 'Your last submitted receipt was rejected.',
                        'required_action' => 'Submit a replacement receipt for review.',
                        'office_to_contact' => 'Accounting Office',
                    ];
                }
                if (! $isCompleted && ! $isLifecycleBlocked && $urgentNotice === null && $student !== null) {
                    $incWarnings = app(IrregularStudentReasons::class)->forStudent($student)['inc_warnings'] ?? [];
                    if ($incWarnings !== []) {
                        $urgentNotice = [
                            'tier' => 'INC Grace Warning',
                            'student_reason' => $incWarnings[0]['message'],
                            'required_action' => 'Coordinate with your instructor to complete the missing requirement before the deadline.',
                            'office_to_contact' => 'Faculty / Registrar Office',
                            'inc_warnings' => $incWarnings,
                        ];
                    }
                }
                $infoNotice = in_array($noticeTier, ['Grades Released', 'Informational Notice'], true)
                    ? $notice
                    : null;

                $studyContext = app(StudentStudyContext::class)->forStudent($user);
                $academicSnapshot = $this->academicSnapshot($student, $official ? $case : null, $case);
                $priorCreditsSummary = $this->priorCreditsSummary($student);
                $conferredDegree = $isCompleted
                    ? DegreeConferral::query()
                        ->where('student_profile_id', $student->id)
                        ->latest('conferred_on')
                        ->latest('id')
                        ->first()
                    : null;

                $identityMeta = $this->resolveStudentIdentityMeta(
                    student: $student,
                    case: $case,
                    studyContext: $studyContext,
                    priorCreditsSummary: $priorCreditsSummary,
                    requirement: $requirement,
                    latestEvidence: $latestEvidence,
                    context: $context,
                    activeHolds: $activeHolds,
                    torRestrictions: $torRestrictions,
                    irregularRequest: $irregularRequest,
                    official: $official,
                    isCompleted: $isCompleted,
                    isLifecycleBlocked: $isLifecycleBlocked,
                    academicSnapshot: $academicSnapshot,
                    urgentNotice: $urgentNotice,
                );

                return [
                    'academicSnapshot' => $academicSnapshot,
                    'priorCreditsSummary' => $priorCreditsSummary,
                    'announcements' => PublicNotice::query()->effective()->orderBy('display_order')->orderBy('id')->limit(3)->get(),
                    'context' => $context,
                    'case' => $case,
                    'studyContext' => $studyContext,
                    'requirement' => $requirement,
                    'position' => $position,
                    'notice' => $urgentNotice,
                    'infoNotice' => $infoNotice,
                    'latestEvidence' => $latestEvidence,
                    'activeHolds' => $activeHolds,
                    'activeFinancialHolds' => $activeHolds->where('hold_type', Hold::TypeFinancial)->values(),
                    'torRestrictions' => $torRestrictions,
                    'irregularRequest' => $irregularRequest,
                    'conferredDegree' => $conferredDegree,
                    'isCompleted' => $isCompleted,
                    'isLifecycleBlocked' => $isLifecycleBlocked,
                    'isOfficial' => $official,
                    'identityMeta' => $identityMeta,
                ];
            }),
        ]);
    }

    /**
     * Read-only counts for the Overview KPI strip, result, and study plan cards, from the same projections as Academics.
     *
     * @return array{subjects:int, registered_units:float, released:int, incomplete:int, open_inc_count:int, proposed_subjects:int, proposed_units:float, proposed_level_label:?string, cumulative_gwa:?string, cumulative_gwa_through:?string, completed_units:float, total_units:float, plan:array{done:int, active:int, attention:int, later:int}}|null
     */
    private function academicSnapshot(?StudentProfile $student, ?EnrollmentRecord $officialCase, ?EnrollmentRecord $activeCase): ?array
    {
        if (! $student instanceof StudentProfile) {
            return null;
        }

        $allResults = app(OfficialCourseResultProjection::class)->forStudent($student);
        $current = $officialCase?->canonical_outcome === EnrollmentRecord::OutcomeOfficiallyEnrolled
            ? $allResults->filter(fn (array $result): bool => ($result['course_enrollment'] ?? null) instanceof CourseEnrollment
                && (int) $result['course_enrollment']->enrollment_id === (int) $officialCase->id
                && $result['course_enrollment']->is_current
                && $result['course_enrollment']->status === CourseEnrollment::StatusActive)
            : collect();

        $openIncCount = $allResults
            ->filter(fn (array $result): bool => ($result['result'] ?? null) === 'INC' && ($result['inc_settled'] ?? false) === false)
            ->count();

        $proposalItems = ($activeCase?->canonical_outcome === EnrollmentRecord::OutcomeInProgress && $activeCase->status !== 'withdrawn')
            ? ($activeCase->currentProposalVersion?->items ?? collect())
            : collect();
        $proposedLevels = $proposalItems->map(fn ($item): ?string => $item->termOffering?->curriculumEntry?->year_level)->filter();
        $proposedLevelLabel = $proposedLevels->isNotEmpty()
            ? app(StudentYearLevelResolver::class)->forStudent($student, $proposedLevels)['display_label']
            : null;
        $proposedUnits = (float) $proposalItems->sum(
            fn ($item): float => (float) ($item->termOffering?->curriculumEntry?->courseSpecification?->credit_units ?? 0),
        );

        $cumulative = app(CumulativeGwaProjection::class)->forStudent($student);
        $curriculum = app(CurriculumEvaluation::class)->forStudent($student);
        $rows = collect($curriculum['required']);

        return [
            'subjects' => $current->count(),
            'registered_units' => (float) $current->sum(fn (array $result): float => (float) $result['units']),
            'released' => $current->whereNotNull('outcome_source')->count(),
            'incomplete' => $current->where('result', 'INC')->count(),
            'open_inc_count' => $openIncCount,
            'proposed_subjects' => $proposalItems->count(),
            'proposed_units' => $proposedUnits,
            'proposed_level_label' => $proposedLevelLabel,
            'cumulative_gwa' => $cumulative['value'],
            'cumulative_gwa_through' => $cumulative['through'],
            'completed_units' => (float) $curriculum['completed_units'],
            'total_units' => (float) $rows->sum(fn (array $row): float => (float) $row['curriculum_entry']->courseSpecification?->credit_units),
            'plan' => [
                'done' => $rows->whereIn('status', ['Completed', 'Approved credit'])->count(),
                'active' => $rows->where('status', 'In progress')->count(),
                'attention' => $rows->where('status', 'Deficient')->count(),
                'later' => $rows->where('status', 'Not taken')->count(),
            ],
        ];
    }

    /**
     * Summary of active prior academic credits for continuing/migrated student onboarding surfaces.
     *
     * @return array{count:int, passed_count:int, units:float, inc_count:int, failed_count:int, external_transfer_count:int}
     */
    private function priorCreditsSummary(?StudentProfile $student): array
    {
        if (! $student instanceof StudentProfile) {
            return [
                'count' => 0,
                'passed_count' => 0,
                'units' => 0.0,
                'inc_count' => 0,
                'failed_count' => 0,
                'external_transfer_count' => 0,
            ];
        }

        $credits = PriorAcademicCredit::query()
            ->active()
            ->where('student_profile_id', $student->id)
            ->get();

        $passing = $credits->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing());

        return [
            'count' => $credits->count(),
            'passed_count' => $passing->count(),
            'units' => (float) $passing->sum(fn (PriorAcademicCredit $credit): float => (float) $credit->units),
            'inc_count' => $credits->filter(fn (PriorAcademicCredit $credit): bool => $credit->effectiveResultCode() === 'INC')->count(),
            'failed_count' => $credits->filter(fn (PriorAcademicCredit $credit): bool => $credit->result_status === PriorAcademicCredit::ResultFailed
                || GradeOutcomePresenter::isFailingNumericResult($credit->effectiveResultCode()))->count(),
            'external_transfer_count' => $credits->filter(fn (PriorAcademicCredit $credit): bool => CurriculumEvaluation::isExternalTransferPriorCredit($credit))->count(),
        ];
    }

    /**
     * Single source of truth for Hero status pills and Enrollment card copy across all 12+ student states.
     *
     * @param  array<string, mixed>  $studyContext
     * @param  array{count:int, passed_count:int, units:float, inc_count:int, failed_count:int, external_transfer_count:int}  $priorCreditsSummary
     * @param  array<string, mixed>|null  $requirement
     * @param  array<string, mixed>  $context
     * @param  Collection<int, Hold>  $activeHolds
     * @param  Collection<int, OfficialOutputRestriction>  $torRestrictions
     * @param  array<string, mixed>|null  $academicSnapshot
     * @param  array<string, mixed>|null  $urgentNotice
     * @return array{
     *     enrollment_status_label:string,
     *     enrollment_status_color:string,
     *     student_type_label:string,
     *     student_type_color:string,
     *     year_level_label:?string,
     *     section_or_batch_label:?string,
     *     enrollment_card_title:string,
     *     enrollment_card_description:string
     * }
     */
    private function resolveStudentIdentityMeta(
        ?StudentProfile $student,
        ?EnrollmentRecord $case,
        array $studyContext,
        array $priorCreditsSummary,
        ?array $requirement,
        ?PaymentEvidenceVersion $latestEvidence,
        array $context,
        Collection $activeHolds,
        Collection $torRestrictions,
        ?IrregularEnrollmentRequest $irregularRequest,
        bool $official,
        bool $isCompleted,
        bool $isLifecycleBlocked,
        ?array $academicSnapshot,
        ?array $urgentNotice,
    ): array {
        $confirmed = $case?->currentProposalVersion?->confirmation !== null;
        $proposalState = $case?->currentProposalVersion?->state;
        $reqState = $requirement['state'] ?? 'Unavailable';
        $evState = $latestEvidence?->state;
        $proposedCount = (int) ($academicSnapshot['proposed_subjects'] ?? 0);
        $proposedUnits = (float) ($academicSnapshot['proposed_units'] ?? 0.0);
        $formatUnits = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        // 1. Enrollment status label, badge color, and accurate Enrollment card copy (never contradicting Enrollment or Finance).
        if ($isCompleted) {
            $statusLabel = 'Graduated';
            $statusColor = 'success';
            $cardTitle = 'Program completed';
            $cardDescription = 'Your program requirements are complete. View your grades, study plan, or historical records anytime.';
        } elseif ($isLifecycleBlocked && $student instanceof StudentProfile) {
            $statusLabel = StudentProfile::lifecycleStatusLabel($student->lifecycle_status);
            $statusColor = StudentProfile::lifecycleStatusColor($student->lifecycle_status);
            $cardTitle = 'Enrollment paused · '.$statusLabel;
            $cardDescription = 'Your current student status is '.$statusLabel.'. Contact the Registrar Office before resuming enrollment.';
        } elseif ($official) {
            $statusLabel = 'Officially enrolled';
            $statusColor = 'success';
            $cardTitle = 'Your enrollment is official';
            $cardDescription = 'Open your enrollment record to check subjects and document availability.';
        } elseif ($case !== null && in_array($case->canonical_outcome, EnrollmentRecord::reopenableOutcomes(), true)) {
            $statusLabel = 'Enrollment closed';
            $statusColor = 'gray';
            $cardTitle = 'This enrollment is closed';
            $cardDescription = $context['reason'] ?? 'Open your enrollment record to review closed case details.';
        } elseif ($case !== null && $case->canonical_outcome !== EnrollmentRecord::OutcomeInProgress) {
            $statusLabel = 'Needs Registrar review';
            $statusColor = 'warning';
            $cardTitle = 'Ask the Registrar about this enrollment';
            $cardDescription = $context['reason'] ?? 'Your enrollment record needs a Registrar review before continuing.';
        } elseif ($case !== null && $confirmed && $reqState === 'Cleared') {
            $statusLabel = 'Awaiting finalization';
            $statusColor = 'warning';
            $cardTitle = 'Your enrollment needs Registrar attention';
            $cardDescription = 'Your subjects and payment clearance are recorded. Open Enrollment to check final registration placement.';
        } elseif ($case !== null && $confirmed && $evState === PaymentEvidenceVersion::StateSubmitted) {
            $statusLabel = 'Receipt under review';
            $statusColor = 'warning';
            $cardTitle = 'Subjects confirmed · Receipt under review';
            $cardDescription = 'Your subjects and fees are confirmed. Your enrollment becomes official once Accounting verifies your receipt.';
        } elseif ($case !== null && $confirmed && $evState === PaymentEvidenceVersion::StateRejected && $reqState !== 'Unavailable') {
            $statusLabel = 'Receipt needs correction';
            $statusColor = 'danger';
            $cardTitle = 'Subjects confirmed · Receipt needs correction';
            $cardDescription = 'Your subjects and fee assessment are confirmed. Upload a corrected receipt or pay onsite at the Campus Cashier to finalize enrollment.';
        } elseif ($case !== null && $confirmed && $reqState === 'ActionNeeded') {
            $statusLabel = 'Payment needed';
            $statusColor = 'warning';
            $cardTitle = 'Complete your enrollment payment';
            $cardDescription = 'Your subjects and fee assessment are confirmed. Pay the required enrollment amount to make your enrollment official.';
        } elseif ($case !== null && $confirmed) {
            $statusLabel = 'Awaiting fee assessment';
            $statusColor = 'warning';
            $cardTitle = 'Subjects confirmed · Awaiting fee assessment';
            $cardDescription = 'Your subjects are confirmed. Accounting is preparing your fee assessment before payment.';
        } elseif ($case !== null && $context['reason'] !== null && in_array($context['context_state'] ?? null, ['academic_restriction', 'ambiguous'], true)) {
            $statusLabel = 'Needs Registrar review';
            $statusColor = 'warning';
            $cardTitle = 'Your enrollment needs an office update';
            $cardDescription = (string) $context['reason'];
        } elseif ($case !== null && $proposalState === RegistrationProposalVersion::StateIssued) {
            $statusLabel = 'Subjects ready to review';
            $statusColor = 'success';
            $cardTitle = 'Your subjects are ready to review';
            $cardDescription = 'Review your proposed subjects and fees, then confirm your load to proceed to payment.';
        } elseif ($case !== null && $case->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised && $case->currentProposalVersion === null) {
            $statusLabel = $irregularRequest?->state === IrregularEnrollmentRequest::StateSubmitted
                ? 'Under Registrar review'
                : 'Advising required';
            $statusColor = $irregularRequest?->state === IrregularEnrollmentRequest::StateSubmitted
                ? 'gray'
                : 'warning';
            $cardTitle = match ($irregularRequest?->state) {
                IrregularEnrollmentRequest::StateSubmitted => 'Irregular application submitted',
                IrregularEnrollmentRequest::StateReturned => 'Irregular application returned for correction',
                default => 'Apply for irregular enrollment',
            };
            $cardDescription = match ($irregularRequest?->state) {
                IrregularEnrollmentRequest::StateSubmitted => 'Waiting for the Registrar to review and prepare your advised subjects.',
                IrregularEnrollmentRequest::StateReturned => 'Review the Registrar note and resubmit your subject selection in Enrollment.',
                default => 'Choose your retakes and subjects in Enrollment so the Registrar can prepare your load and fees.',
            };
        } elseif ($case !== null) {
            $statusLabel = 'Classes being prepared';
            $statusColor = 'gray';
            $cardTitle = 'The Registrar is preparing your enrollment';
            $cardDescription = $proposedCount > 0
                ? 'Your '.$proposedCount.' proposed '.($proposedCount === 1 ? 'subject' : 'subjects').' ('.$formatUnits($proposedUnits).' units) and fee assessment are being prepared. You can confirm once ready.'
                : 'Review your subjects and fees when the Registrar has prepared them.';
        } else {
            $hasFinancialHold = $activeHolds->where('hold_type', Hold::TypeFinancial)->isNotEmpty();
            $hasTorHold = $torRestrictions->isNotEmpty();
            $needsAdvising = ($urgentNotice['tier'] ?? null) === 'Academic Guidance'
                || ($academicSnapshot['open_inc_count'] ?? 0) > 0;

            $statusLabel = match (true) {
                $hasFinancialHold || $activeHolds->isNotEmpty() || $hasTorHold => 'On hold',
                $needsAdvising => 'Advising required',
                default => 'Not yet enrolled',
            };
            $statusColor = match (true) {
                $hasFinancialHold || $activeHolds->isNotEmpty() || $hasTorHold => 'danger',
                $needsAdvising => 'warning',
                default => 'gray',
            };
            $cardTitle = 'Start your next enrollment';
            $cardDescription = 'Enrollment is ready when you are.';
        }

        // 2. Student Type / Standing (Regular, Irregular, Transferee, Alumni).
        $isTransferee = ($priorCreditsSummary['external_transfer_count'] ?? 0) > 0
            || $case?->admissionApplication?->application_path === AdmissionApplication::PathTransferee
            || $student?->applicantIntake?->admission_category === ApplicantIntake::AdmissionCategoryTransfer;
        $isIrregular = $student?->academic_standing === StudentProfile::StandingIrregular
            || $case?->student_type === 'irregular'
            || $case?->selection_basis === EnrollmentRecord::SelectionIndividuallyAdvised;

        if ($isCompleted) {
            $studentTypeLabel = 'Alumni';
            $studentTypeColor = 'success';
        } elseif ($isTransferee) {
            $studentTypeLabel = 'Transferee';
            $studentTypeColor = 'warning';
        } elseif ($isIrregular) {
            $studentTypeLabel = 'Irregular';
            $studentTypeColor = 'warning';
        } else {
            $standing = trim((string) ($student?->academic_standing ?? ''));
            $studentTypeLabel = ($standing !== '' && $standing !== StudentProfile::StandingNotYetEvaluated)
                ? $standing
                : 'Regular';
            $studentTypeColor = $studentTypeLabel === 'Regular' ? 'gray' : 'warning';
        }

        // 3. Year Level & Section (or Entry batch when no section is assigned yet).
        $yearLevelLabel = match (true) {
            ($studyContext['study_level_label'] ?? 'Unavailable') !== 'Unavailable' => $studyContext['is_official']
                ? $studyContext['study_level_label']
                : $studyContext['study_level_label'].' (provisional)',
            filled($academicSnapshot['proposed_level_label'] ?? null) => (string) $academicSnapshot['proposed_level_label'],
            default => null,
        };

        $resolvedEntryYear = $student?->resolvedEntryAcademicYear();
        $batchLabel = $resolvedEntryYear instanceof AcademicYear
            ? 'Batch '.CurriculumVersion::formatBatchShort($resolvedEntryYear)
            : null;
        $sectionRef = $case?->studentSection?->reference;
        $sectionOrBatchLabel = filled($sectionRef)
            ? 'Sec. '.$sectionRef
            : $batchLabel;

        return [
            'enrollment_status_label' => $statusLabel,
            'enrollment_status_color' => $statusColor,
            'student_type_label' => $studentTypeLabel,
            'student_type_color' => $studentTypeColor,
            'year_level_label' => $yearLevelLabel,
            'section_or_batch_label' => $sectionOrBatchLabel,
            'enrollment_card_title' => $cardTitle,
            'enrollment_card_description' => $cardDescription,
        ];
    }

    /**
     * @return array<class-string>
     */
    public function getWidgets(): array
    {
        return [];
    }
}
