<?php

namespace App\Models;

use Database\Factories\AdmissionRequirementFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AdmissionRequirement extends Model
{
    /** @use HasFactory<AdmissionRequirementFactory> */
    use HasFactory;

    public const SubmissionInPerson = 'InPerson';

    public const SubmissionSchoolToSchool = 'SchoolToSchool';

    public const SubmissionNone = 'None';

    public const DuePreliminaryReview = 'PreliminaryReview';

    public const DueEnrollmentReadiness = 'EnrollmentReadiness';

    public const DuePostEnrollmentFollowUp = 'PostEnrollmentFollowUp';

    public const ClassificationCoreFirstYearCompletionCredential = 'CoreFirstYearCompletionCredential';

    public const ClassificationCoreTransferCredential = 'CoreTransferCredential';

    public const ClassificationCoreOtherOfficialCredential = 'CoreOtherOfficialCredential';

    public const ClassificationNonCore = 'NonCore';

    /** @var list<string> */
    protected $fillable = [
        'admission_requirement_set_id',
        'code',
        'label',
        'authority_reference',
        'purpose',
        'credential_classification',
        'requires_preliminary_evidence',
        'official_submission_method',
        'due_stage',
        'applicant_instructions',
        'registrar_instructions',
        'exception_permitted',
        'required_approving_authority',
        'display_order',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'requires_preliminary_evidence' => 'boolean',
            'exception_permitted' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    /** @return BelongsTo<AdmissionRequirementSet, $this> */
    public function requirementSet(): BelongsTo
    {
        return $this->belongsTo(AdmissionRequirementSet::class, 'admission_requirement_set_id');
    }

    /** @return list<string> */
    public static function credentialClassifications(): array
    {
        return [
            self::ClassificationCoreFirstYearCompletionCredential,
            self::ClassificationCoreTransferCredential,
            self::ClassificationCoreOtherOfficialCredential,
            self::ClassificationNonCore,
        ];
    }

    /**
     * Authoritative predicate for whether this requirement needs a preliminary online upload
     * and preliminary Registrar review prior to admission decision.
     */
    public function requiresPreliminaryUpload(): bool
    {
        return (bool) $this->requires_preliminary_evidence;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeRequiringPreliminaryEvidence(Builder $query): Builder
    {
        return $query->where('requires_preliminary_evidence', true);
    }

    /**
     * The official paper is handed to the school in person, whether or not a preliminary copy is also uploaded.
     */
    public function isOnSite(): bool
    {
        return $this->official_submission_method === self::SubmissionInPerson;
    }

    /**
     * Applicant-facing wording for when an on-site paper is due (#110 item 4, owner decision Nov 27, 2026):
     * papers due during review or before enrollment share one label, because both mean bringing them in before enrollment.
     */
    public function applicantOnSiteDueLabel(): string
    {
        return match ($this->due_stage) {
            self::DuePreliminaryReview, self::DueEnrollmentReadiness => 'Bring before enrollment',
            self::DuePostEnrollmentFollowUp => 'Bring after enrollment',
            default => 'Bring when the Registrar asks',
        };
    }

    /**
     * Staff-facing wording for the review stage when the official paper is due.
     */
    public function dueStageLabel(): string
    {
        return match ($this->due_stage) {
            self::DuePreliminaryReview => 'During application review',
            self::DueEnrollmentReadiness => 'Before enrollment',
            self::DuePostEnrollmentFollowUp => 'After enrollment',
            default => 'When the Registrar asks',
        };
    }

    public static function isCoreClassification(?string $classification): bool
    {
        return in_array($classification, [
            self::ClassificationCoreFirstYearCompletionCredential,
            self::ClassificationCoreTransferCredential,
            self::ClassificationCoreOtherOfficialCredential,
        ], true);
    }

    protected static function booted(): void
    {
        static::saving(function (AdmissionRequirement $requirement): void {
            $requirementSet = AdmissionRequirementSet::query()->find(
                $requirement->admission_requirement_set_id,
            );

            if ($requirementSet?->state === AdmissionRequirementSet::StatePublished) {
                throw new LogicException('Requirements in a published set are immutable.');
            }
        });

        static::deleting(function (AdmissionRequirement $requirement): void {
            if ($requirement->requirementSet()->where('state', AdmissionRequirementSet::StatePublished)->exists()) {
                throw new LogicException('Requirements in a published set cannot be deleted.');
            }
        });
    }
}
