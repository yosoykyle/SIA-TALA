<?php

namespace App\Actions\Admissions;

use App\Models\AdmissionApplication;
use App\Models\AdmissionDecision;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RecordAdmissionOutcome
{
    public function execute(AdmissionApplication $application, User $actor, string $decision, string $reason,
        ?string $authorityReference, string $applicantExplanation, ?int $expectedCurrentDecisionId,
        ?int $expectedSubmissionVersionId, bool $papersConfirmed = false): AdmissionDecision
    {
        return DB::transaction(function () use ($application, $actor, $decision, $reason, $authorityReference, $applicantExplanation,
            $expectedCurrentDecisionId, $expectedSubmissionVersionId, $papersConfirmed): AdmissionDecision {
            $locked = AdmissionApplication::query()->lockForUpdate()->findOrFail($application->id);
            $locked->assertReviewSource($actor, $expectedSubmissionVersionId);
            $currentDecision = $locked->decisions()->whereDoesntHave('successor')->first();
            $currentClearance = $locked->enrollmentClearances()->whereDoesntHave('successor')->first();
            if ($currentDecision !== null && $currentDecision->supersedes_admission_decision_id === $expectedCurrentDecisionId
                && $currentDecision->application_submission_version_id === $expectedSubmissionVersionId
                && $currentDecision->decision === $decision && $currentDecision->reason === trim($reason)
                && $currentDecision->authority_reference === (filled($authorityReference) ? trim($authorityReference) : null)
                && $currentDecision->applicant_explanation === trim($applicantExplanation)
                && $currentDecision->decided_by === $actor->id
                && (! $papersConfirmed || ($currentClearance?->admission_decision_id === $currentDecision->id
                    && $currentClearance->result === 'Cleared' && $currentClearance->external_checks_confirmed))) {
                return $currentDecision;
            }
            $recorded = app(RecordAdmissionDecision::class)->execute($locked, $actor, $decision, $reason,
                $authorityReference, $applicantExplanation, $expectedCurrentDecisionId, $expectedSubmissionVersionId);
            if ($papersConfirmed && $decision === AdmissionDecision::DecisionAdmitted) {
                $freshApplication = $locked->fresh(['currentSubmissionVersion.requirementSet.requirements']);
                $checklist = app(AdmissionPaperChecklist::class);
                $requiredPaperIds = collect($checklist->categories($freshApplication))
                    ->flatMap(fn (array $category): array => $category['items'])
                    ->where('required', true)
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->values()
                    ->all();

                if ($requiredPaperIds !== []) {
                    $checklist->recordPassed(
                        $freshApplication,
                        $actor,
                        $requiredPaperIds,
                        filled($authorityReference) ? trim($authorityReference) : AdmissionPaperChecklist::PassedAuthority,
                    );
                }

                $current = $freshApplication->enrollmentClearances()->whereDoesntHave('successor')->first();
                app(RecordRegistrarEnrollmentClearance::class)->execute($freshApplication->fresh(), $actor, 'Cleared', true,
                    reason: $current !== null ? $reason : null,
                    authorityReference: $authorityReference, expectedCurrentClearanceId: $current?->id,
                    expectedDecisionId: $recorded->id, expectedSubmissionVersionId: $expectedSubmissionVersionId);
            }

            return $recorded;
        }, attempts: 3);
    }
}
