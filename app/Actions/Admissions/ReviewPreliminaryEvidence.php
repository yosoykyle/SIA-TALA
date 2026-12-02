<?php

namespace App\Actions\Admissions;

use App\Models\AdmissionApplication;
use App\Models\DocumentEvidence;
use App\Models\OperationalEvent;
use App\Models\PreliminaryEvidenceReview;
use App\Models\User;
use App\Support\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReviewPreliminaryEvidence
{
    public function __construct(private readonly AdmissionNotificationLedger $notifications) {}

    public function execute(
        DocumentEvidence $evidence,
        User $actor,
        string $result,
        ?string $reason,
        ?int $expectedCurrentReviewId = null,
        ?int $expectedSubmissionVersionId = null,
        bool $notifyApplicant = true,
    ): PreliminaryEvidenceReview {
        $subjectUserId = $evidence->admission_application_id !== null
            ? AdmissionApplication::query()->whereKey($evidence->admission_application_id)->value('user_id')
            : null;
        $this->authorize($actor, $subjectUserId !== null ? (int) $subjectUserId : null);
        $expectedSubmissionVersionId ??= $evidence->admissionApplication?->current_submission_version_id;
        $validated = Validator::make([
            'result' => $result,
            'reason' => filled($reason) ? trim((string) $reason) : null,
        ], [
            'result' => ['required', Rule::in([
                PreliminaryEvidenceReview::ResultUnderReview,
                PreliminaryEvidenceReview::ResultAccepted,
                PreliminaryEvidenceReview::ResultActionNeeded,
            ])],
            'reason' => [
                Rule::requiredIf($result === PreliminaryEvidenceReview::ResultActionNeeded),
                'nullable',
                'string',
                'max:2000',
            ],
        ])->validate();

        return DB::transaction(function () use ($notifyApplicant,
            $evidence,
            $actor,
            $validated,
            $expectedCurrentReviewId,
            $expectedSubmissionVersionId,
        ): PreliminaryEvidenceReview {
            $application = AdmissionApplication::query()->lockForUpdate()->findOrFail($evidence->admission_application_id);
            SeparationOfDuties::authorizeNotSelfApplication($actor, $application);
            $application->assertReviewSource($actor, $expectedSubmissionVersionId);
            $lockedEvidence = DocumentEvidence::query()->lockForUpdate()->findOrFail($evidence->id);

            if ($lockedEvidence->admission_application_id === null
                || $lockedEvidence->admission_requirement_id === null) {
                throw ValidationException::withMessages([
                    'evidence' => 'Only canonical admission evidence can receive a preliminary review.',
                ]);
            }

            $set = $application->currentSubmissionVersion()->firstOrFail()->requirementSet()->firstOrFail();
            if (! $set->requirements()->whereKey($lockedEvidence->admission_requirement_id)->where('requires_preliminary_evidence', true)->exists()
                || (int) $application->evidenceVersions()->where('admission_requirement_id', $lockedEvidence->admission_requirement_id)->max('id') !== $lockedEvidence->id) {
                throw ValidationException::withMessages(['evidence' => 'Only the current copy in the submitted requirement set may receive a review. Earlier copies remain in history.']);
            }

            $current = $lockedEvidence->preliminaryReviews()
                ->whereDoesntHave('successor')
                ->lockForUpdate()
                ->first();

            if (($current?->id) !== $expectedCurrentReviewId) {
                throw ValidationException::withMessages([
                    'result' => 'The current preliminary review changed. Refresh before recording a successor.',
                ]);
            }

            $review = $lockedEvidence->preliminaryReviews()->create([
                'result' => $validated['result'],
                'reason' => $validated['reason'],
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(config('app.timezone')),
                'supersedes_preliminary_evidence_review_id' => $current?->id,
            ]);

            // Tell the Applicant right away when one copy needs action, with the Registrar's remark.
            if ($notifyApplicant && $review->result === PreliminaryEvidenceReview::ResultActionNeeded && $application->user !== null) {
                $this->notifications->queuePending(
                    $application,
                    $application->user,
                    eventType: OperationalEvent::TypeAdmissionDocumentNeedsAction,
                    sourceKey: 'copy-review:'.$review->id,
                    safePayload: [
                        'application_reference' => $application->application_reference,
                        'document' => $lockedEvidence->admissionRequirement?->label ?? 'A submitted document',
                        'remark' => (string) $review->reason,
                    ],
                );
            }

            return $review;
        }, attempts: 3);
    }

    private function authorize(User $actor, ?int $subjectUserId = null): void
    {
        if (! $actor->hasRole(User::StaffRoleRegistrar)
            || ! $actor->canAuthenticate()
            || ! $actor->can('approve-documents')) {
            throw new AuthorizationException('Only an authorized Registrar may review preliminary evidence.');
        }

        SeparationOfDuties::authorizeNotSelf($actor, $subjectUserId);
    }
}
