<?php

namespace App\Actions\Finance;

use App\Actions\Enrollment\RegistrationPlacementValidator;
use App\Actions\Enrollment\RegistrationReadinessQuery;
use App\Models\Assessment;
use App\Models\Enrollment;
use App\Models\OfficialOutputRestriction;
use App\Models\PaymentEvidenceVersion;
use App\Models\RegistrationProposalVersion;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TranscriptRequest;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

class AccountingNotificationService
{
    public function notifyReceiptSubmitted(Enrollment $enrollment, string $actorName, string $formattedAmount): void
    {
        $enrollmentId = (int) $enrollment->id;

        DB::afterCommit(function () use ($enrollmentId, $actorName, $formattedAmount): void {
            $url = $this->enrollmentUrl($enrollmentId, 'payment_proof');

            $this->sendToAccountingStaff(
                title: 'New payment receipt submitted',
                body: "{$actorName} submitted a {$formattedAmount} payment receipt for verification.",
                actionName: 'reviewReceipts',
                actionLabel: 'Review receipt',
                url: $url,
            );
        });
    }

    public function notifyCourseDropForAssessmentReview(Enrollment $enrollment): void
    {
        $enrollment->loadMissing(['studentProfile', 'credentialUser', 'admissionApplication']);
        $enrollmentId = (int) $enrollment->id;
        $learnerName = AccountingDisplay::learnerName($enrollment, 'A student');

        DB::afterCommit(function () use ($enrollmentId, $learnerName): void {
            $url = $this->enrollmentUrl($enrollmentId, 'assessment_required');

            $this->sendToAccountingStaff(
                title: 'Course drop needs assessment review',
                body: "{$learnerName} had a course drop recorded by the Registrar. Review charges and balance.",
                actionName: 'reviewAssessment',
                actionLabel: 'Review account',
                url: $url,
            );
        });
    }

    public function notifyLifecycleChangeForReview(Enrollment $enrollment, string $changeTypeLabel): void
    {
        $enrollment->loadMissing(['studentProfile', 'credentialUser', 'admissionApplication']);
        $enrollmentId = (int) $enrollment->id;
        $learnerName = AccountingDisplay::learnerName($enrollment, 'A student');

        DB::afterCommit(function () use ($enrollmentId, $learnerName, $changeTypeLabel): void {
            $url = $this->enrollmentUrl($enrollmentId, 'student_changes');

            $this->sendToAccountingStaff(
                title: 'Student status change needs review',
                body: "{$learnerName} has an applied {$changeTypeLabel} awaiting Accounting review.",
                actionName: 'reviewStatusChange',
                actionLabel: 'Review change',
                url: $url,
            );
        });
    }

    public function notifyTranscriptRequestRecorded(TranscriptRequest $request): void
    {
        $request->loadMissing('studentProfile');
        $student = $request->studentProfile;
        $studentName = $this->studentFullName($student);
        $studentNumber = $student?->student_number;
        $reference = $request->external_request_reference;

        DB::afterCommit(function () use ($studentName, $studentNumber, $reference): void {
            $url = WorkspaceNotificationMeta::relativeUrl(
                'filament.admin.resources.transcript-requests.index',
                array_filter(['search' => $studentNumber]),
            );

            $this->sendToAccountingStaff(
                title: 'New TOR request recorded',
                body: "{$studentName} ({$reference}) requested a Transcript of Records. Check for any payment hold.",
                actionName: 'reviewTorRequest',
                actionLabel: 'Check TOR restrictions',
                url: $url,
            );
        });
    }

    public function notifyReceiptRejected(PaymentEvidenceVersion $evidence): void
    {
        $evidenceId = (int) $evidence->id;

        DB::afterCommit(function () use ($evidenceId): void {
            $loaded = PaymentEvidenceVersion::query()
                ->with([
                    'termAccount.enrollment.studentProfile.user',
                    'termAccount.credentialUser',
                    'termAccount.term',
                ])
                ->find($evidenceId);

            if (! $loaded instanceof PaymentEvidenceVersion || $loaded->state !== PaymentEvidenceVersion::StateRejected) {
                return;
            }

            $profile = $loaded->termAccount?->enrollment?->studentProfile;
            $recipient = ($profile instanceof StudentProfile ? $profile->user : null)
                ?? $loaded->termAccount?->credentialUser;

            if (! $recipient instanceof User) {
                return;
            }

            $isStudent = $recipient->hasRole('student');
            $isApplicant = ! $isStudent && $recipient->hasRole('applicant');

            if (! $isStudent && ! $isApplicant) {
                return;
            }

            $routeName = $isStudent
                ? 'filament.student.pages.finance'
                : 'filament.applicant.pages.dashboard';
            $url = WorkspaceNotificationMeta::relativeUrl($routeName);

            $note = trim((string) $loaded->review_note);
            $termLabel = $loaded->termAccount?->term instanceof Term
                ? (string) $loaded->termAccount->term->label
                : 'your current term';

            $body = $note !== ''
                ? "Your payment receipt for {$termLabel} was not accepted: {$note}"
                : "Your payment receipt for {$termLabel} was not accepted. Review the details and submit a replacement receipt.";

            $notification = Notification::make()
                ->title('Payment receipt needs attention')
                ->body($body)
                ->warning();

            if ($url !== null) {
                $notification->actions([
                    Action::make('reviewReceipt')
                        ->label('Review and resubmit')
                        ->url($url),
                ]);
            }

            WorkspaceNotificationMeta::tag($notification, $isStudent ? 'student' : 'applicant');
            $notification->sendToDatabase($recipient);
        });
    }

    public function notifyTorHoldPlaced(OfficialOutputRestriction $restriction): void
    {
        $restrictionId = (int) $restriction->id;

        DB::afterCommit(function () use ($restrictionId): void {
            $loaded = OfficialOutputRestriction::query()
                ->with('studentProfile')
                ->find($restrictionId);

            if (! $loaded instanceof OfficialOutputRestriction || $loaded->resolved_at !== null) {
                return;
            }

            $student = $loaded->studentProfile;
            $studentName = $this->studentFullName($student);
            $url = $this->registrarTorUrl($student?->student_number);

            $this->sendToRegistrarStaff(
                title: 'TOR payment hold placed',
                body: "{$studentName} has an active TOR payment hold recorded by Accounting: {$loaded->reason}",
                actionName: 'reviewTorQueue',
                actionLabel: 'Review TOR requests',
                url: $url,
                level: 'warning',
            );
        });
    }

    public function notifyTorHoldLifted(OfficialOutputRestriction $restriction): void
    {
        $restrictionId = (int) $restriction->id;

        DB::afterCommit(function () use ($restrictionId): void {
            $loaded = OfficialOutputRestriction::query()
                ->with('studentProfile')
                ->find($restrictionId);

            if (! $loaded instanceof OfficialOutputRestriction || $loaded->resolved_at === null) {
                return;
            }

            $student = $loaded->studentProfile;
            $studentName = $this->studentFullName($student);
            $url = $this->registrarTorUrl($student?->student_number);

            $this->sendToRegistrarStaff(
                title: 'TOR payment hold lifted',
                body: "Accounting lifted the TOR payment hold for {$studentName}.",
                actionName: 'reviewTorQueue',
                actionLabel: 'Open Completion & TOR',
                url: $url,
                level: 'success',
            );
        });
    }

    public function notifyEnrollmentNeedsAssessment(Enrollment $enrollment): void
    {
        $enrollment->loadMissing(['studentProfile', 'credentialUser', 'admissionApplication', 'term']);
        $enrollmentId = (int) $enrollment->id;
        $learnerName = AccountingDisplay::learnerName($enrollment, 'A learner');
        $termLabel = $enrollment->term instanceof Term ? (string) $enrollment->term->label : 'the current term';

        DB::afterCommit(function () use ($enrollmentId, $learnerName, $termLabel): void {
            $fresh = Enrollment::query()
                ->with(['currentProposalVersion', 'termAccount.assessments'])
                ->find($enrollmentId);

            if (! $fresh instanceof Enrollment
                || $fresh->canonical_outcome !== Enrollment::OutcomeInProgress
                || $fresh->current_proposal_version_id === null
                || $fresh->currentProposalVersion?->purpose !== RegistrationProposalVersion::PurposeInitial) {
                return;
            }

            $hasActiveAssessment = $fresh->termAccount?->assessments
                ->contains(fn (Assessment $assessment): bool => $assessment->state === Assessment::StateActive
                    && (int) $assessment->source_proposal_version_id === (int) $fresh->current_proposal_version_id) ?? false;

            if ($hasActiveAssessment) {
                return;
            }

            try {
                app(RegistrationPlacementValidator::class)->assertCurrent($fresh, $fresh->currentProposalVersion, requireConfirmation: false);
                app(RegistrationReadinessQuery::class)->assertSourcesCurrent($fresh, $fresh->currentProposalVersion);
            } catch (ValidationException) {
                return;
            }

            $url = $this->enrollmentUrl($enrollmentId, 'assessment_required');

            $this->sendToAccountingStaff(
                title: 'Enrollment needs assessment review',
                body: "{$learnerName} has reserved subjects for {$termLabel} awaiting Accounting assessment.",
                actionName: 'reviewAssessment',
                actionLabel: 'Review assessment',
                url: $url,
            );
        });
    }

    private function enrollmentUrl(int $enrollmentId, string $tab): ?string
    {
        if (Route::has('filament.admin.resources.enrollments.view')) {
            return WorkspaceNotificationMeta::relativeUrl('filament.admin.resources.enrollments.view', [
                'record' => $enrollmentId,
                'from_tab' => $tab,
            ]);
        }

        if (Route::has('filament.admin.resources.enrollments.index')) {
            return WorkspaceNotificationMeta::relativeUrl('filament.admin.resources.enrollments.index', ['tab' => $tab]);
        }

        return null;
    }

    private function registrarTorUrl(?string $studentNumber): ?string
    {
        if (Route::has('filament.admin.pages.completion-and-tor')) {
            return WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.completion-and-tor', array_filter([
                'work' => 'tor',
                'find' => $studentNumber,
            ]));
        }

        if (Route::has('filament.admin.resources.transcript-requests.index')) {
            return WorkspaceNotificationMeta::relativeUrl('filament.admin.resources.transcript-requests.index', array_filter([
                'search' => $studentNumber,
            ]));
        }

        return null;
    }

    private function studentFullName(?StudentProfile $student): string
    {
        if (! $student instanceof StudentProfile) {
            return 'A student';
        }

        $name = trim(implode(' ', array_filter([$student->first_name, $student->middle_name, $student->last_name])));

        return $name !== '' ? $name : 'A student';
    }

    private function sendToAccountingStaff(
        string $title,
        string $body,
        string $actionName,
        string $actionLabel,
        ?string $url,
        string $level = 'info',
    ): void {
        $this->sendToRoleStaff(
            role: User::StaffRoleAccounting,
            title: $title,
            body: $body,
            actionName: $actionName,
            actionLabel: $actionLabel,
            url: $url,
            level: $level,
        );
    }

    private function sendToRegistrarStaff(
        string $title,
        string $body,
        string $actionName,
        string $actionLabel,
        ?string $url,
        string $level = 'info',
    ): void {
        $this->sendToRoleStaff(
            role: User::StaffRoleRegistrar,
            title: $title,
            body: $body,
            actionName: $actionName,
            actionLabel: $actionLabel,
            url: $url,
            level: $level,
        );
    }

    private function sendToRoleStaff(
        string $role,
        string $title,
        string $body,
        string $actionName,
        string $actionLabel,
        ?string $url,
        string $level = 'info',
    ): void {
        $staff = User::query()
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn ($query) => $query->where('name', $role))
            ->get();

        if ($staff->isEmpty()) {
            return;
        }

        $notification = Notification::make()
            ->title($title)
            ->body($body);

        match ($level) {
            'warning' => $notification->warning(),
            'success' => $notification->success(),
            default => $notification->info(),
        };

        if ($url !== null) {
            $notification->actions([
                Action::make($actionName)
                    ->label($actionLabel)
                    ->url($url),
            ]);
        }

        WorkspaceNotificationMeta::tag($notification, $role);
        $notification->sendToDatabase($staff);
    }
}
