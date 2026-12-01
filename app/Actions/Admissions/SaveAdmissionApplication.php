<?php

namespace App\Actions\Admissions;

use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionRequirement;
use App\Models\ApplicantIntake;
use App\Models\ApplicationCorrectionItem;
use App\Models\ApplicationCorrectionRequest;
use App\Models\DocumentEvidence;
use App\Models\Program;
use App\Models\User;
use App\Queries\Admissions\AdmissionDeadlineStatus;
use App\Queries\Admissions\AssistedDraftApplicantQuery;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SaveAdmissionApplication
{
    /** @param array<string, mixed> $data */
    public function execute(
        User $applicant,
        AdmissionCycle $cycle,
        array $data,
        ?AdmissionApplication $application = null,
        ?User $assistedBy = null,
        ?string $assistanceReason = null,
        ?string $assistanceAuthorityReference = null,
        ?string $assistanceEvidenceReference = null,
        array $evidenceFiles = [],
        ?int $expectedSubmissionVersionId = null,
        ?int $expectedRequirementSetId = null,
        ?string $operationId = null,
        bool $typeCorrectionCommit = false,
    ): AdmissionApplication {
        $assistance = $this->authorizeEntry(
            $applicant,
            $assistedBy,
            $assistanceReason,
            $assistanceAuthorityReference,
            $assistanceEvidenceReference,
        );
        if ($assistedBy instanceof User
            && (($data['optional_identity_consent'] ?? false) === true
                || filled($data['gender'] ?? null)
                || filled($data['civil_status'] ?? null))) {
            throw ValidationException::withMessages([
                'optional_identity_consent' => 'The Applicant must personally consent before optional identity details can be collected.',
            ]);
        }

        $validated = Validator::make($data, $this->draftRules($application))->validate();
        $this->assertGuardianIsNotApplicant($validated, $application);

        $expectedSubmissionVersionId = $expectedSubmissionVersionId === 0 ? null : ($expectedSubmissionVersionId ?? $application?->current_submission_version_id);
        $storedEvidence = [];

        try {
            return DB::transaction(function () use (
                $applicant,
                $cycle,
                $validated,
                $application,
                $assistedBy,
                $assistance,
                $evidenceFiles,
                $expectedSubmissionVersionId,
                $expectedRequirementSetId,
                $operationId,
                $typeCorrectionCommit,
                &$storedEvidence,
            ): AdmissionApplication {
                $this->authorizeEntry($applicant->fresh(), $assistedBy?->fresh(), $assistance['reason'], $assistance['authority_reference'], $assistance['evidence_reference']);
                $lockedCycle = AdmissionCycle::query()->lockForUpdate()->findOrFail($cycle->id);
                $lockedApplication = $application instanceof AdmissionApplication
                    ? AdmissionApplication::query()->lockForUpdate()->findOrFail($application->id)
                    : AdmissionApplication::query()
                        ->canonical()
                        ->where('user_id', $applicant->id)
                        ->where('admission_cycle_id', $lockedCycle->id)
                        ->lockForUpdate()
                        ->first();

                if ($lockedApplication instanceof AdmissionApplication
                    && ($lockedApplication->user_id !== $applicant->id
                        || $lockedApplication->admission_cycle_id !== $lockedCycle->id)) {
                    throw new AuthorizationException('Applicants may edit only their own application.');
                }

                if ($lockedApplication instanceof AdmissionApplication && $lockedApplication->current_submission_version_id !== $expectedSubmissionVersionId) {
                    throw ValidationException::withMessages(['application_state' => 'The submitted source changed. Reload the current application before saving changes.']);
                }
                if ($lockedApplication instanceof AdmissionApplication) {
                    $lockedApplication->setRelation('admissionCycle', $lockedCycle);
                    $deadline = app(AdmissionDeadlineStatus::class)->for($lockedApplication);
                    if ($deadline['status'] === AdmissionDeadlineStatus::Closed) {
                        throw ValidationException::withMessages([
                            'application_state' => $deadline['reason'] ?? 'The admission period has ended. This application is closed and can no longer be edited.',
                        ]);
                    }
                }
                if ($typeCorrectionCommit && (! $lockedApplication instanceof AdmissionApplication
                    || $lockedApplication->application_state !== AdmissionApplication::StateActionNeeded)) {
                    throw ValidationException::withMessages(['correction_scope' => 'A complete Student type correction requires the current active Registrar request.']);
                }

                if ($assistedBy instanceof User
                    && ! app(AssistedDraftApplicantQuery::class)
                        ->eligible($lockedApplication?->id, $lockedCycle->id)
                        ->whereKey($applicant->id)->exists()) {
                    throw ValidationException::withMessages([
                        'application_state' => 'This Applicant is no longer eligible for assisted draft preparation in this cycle. Return to Admissions and check their current application.',
                    ]);
                }

                if (! $lockedApplication instanceof AdmissionApplication) {
                    $this->assertCycleOpen($lockedCycle);
                    if (! $assistedBy instanceof User && filled($validated['program_id'] ?? null) && filled($validated['application_path'] ?? null)) {
                        $resolvedCycle = app(ResolveAdmissionEntryCycle::class)->resolve((int) $validated['program_id'], $validated['application_path']);
                        if ($resolvedCycle->id !== $lockedCycle->id) {
                            throw ValidationException::withMessages(['program_id' => 'The school intake changed. Review your Program and Student type before saving.']);
                        }
                    }
                    $lockedApplication = new AdmissionApplication([
                        'user_id' => $applicant->id,
                        'admission_cycle_id' => $lockedCycle->id,
                        'application_state' => AdmissionApplication::StateDraft,
                        'term_id' => $lockedCycle->term_id,
                        'email' => $applicant->email,
                        'status' => ApplicantIntake::StatusDraft,
                    ]);
                } elseif ($lockedApplication->application_state === AdmissionApplication::StateDraft) {
                    $this->assertCycleOpen($lockedCycle);
                } elseif ($lockedApplication->application_state === AdmissionApplication::StateActionNeeded) {
                    if ($assistedBy instanceof User) {
                        throw ValidationException::withMessages([
                            'application_state' => 'Registrar-assisted entry may prepare an unsubmitted Draft only. The Applicant must complete any scoped correction.',
                        ]);
                    }

                    $this->assertCorrectionScope($lockedApplication, [
                        ...array_keys($validated),
                        ...(($validated['optional_identity_consent'] ?? null) === false ? ['gender', 'civil_status'] : []),
                    ]);
                    $typeCorrection = $lockedApplication->correctionRequests()->where('state', ApplicationCorrectionRequest::StateActive)
                        ->whereNotNull('target_application_path')->lockForUpdate()->first();
                    if ($typeCorrection instanceof ApplicationCorrectionRequest) {
                        if (! $typeCorrectionCommit || ($validated['accuracy_declared'] ?? false) !== true
                            || ($validated['application_path'] ?? null) !== $typeCorrection->target_application_path) {
                            throw ValidationException::withMessages(['correction_scope' => 'Review the named Student type correction and submit its complete answers and copies together.']);
                        }
                        app(ResolveAdmissionRequirementSet::class)->forTypeCorrection($lockedApplication, $typeCorrection, true);
                    } elseif ($typeCorrectionCommit) {
                        throw ValidationException::withMessages(['correction_scope' => 'The confirmed Student type correction is no longer active. Reload the current instructions.']);
                    }
                } elseif ($lockedApplication->allowsSubmittedEdit() && ! $assistedBy instanceof User) {
                    if (($validated['accuracy_declared'] ?? false) !== true) {
                        throw ValidationException::withMessages(['accuracy_declared' => 'Confirm the accuracy of this complete update before submitting application changes.']);
                    }
                    if ($lockedApplication->current_submission_version_id !== $expectedSubmissionVersionId) {
                        throw ValidationException::withMessages(['application_state' => 'The submitted version changed. Reload it before committing your changes.']);
                    }
                } else {
                    if ($assistedBy instanceof User) {
                        throw ValidationException::withMessages([
                            'application_state' => 'Registrar-assisted entry may prepare an unsubmitted Draft only.',
                        ]);
                    }

                    throw ValidationException::withMessages([
                        'application_state' => 'Submitted application facts are read-only unless a Registrar correction names them.',
                    ]);
                }

                if ($lockedApplication->term_id !== $lockedCycle->term_id) {
                    throw ValidationException::withMessages(['admission_cycle_id' => 'The bound intake and Term disagree. Contact the Registrar to restore the source; no changes were saved.']);
                }

                $candidate = [...$lockedApplication->getAttributes(), ...$validated];
                $this->assertApplicationScope($lockedCycle, $candidate);
                $attributes = Arr::only($validated, $this->editableAttributes());

                if (($validated['privacy_acknowledged'] ?? false) === true) {
                    $attributes['privacy_notice_reference'] = $lockedCycle->privacy_notice_reference;
                    $attributes['privacy_acknowledged_at'] = now(config('app.timezone'));
                }

                if (($validated['accuracy_declared'] ?? false) === true) {
                    $attributes['accuracy_declared_at'] = now(config('app.timezone'));
                }

                if (($validated['optional_identity_consent'] ?? false) === true) {
                    $attributes['optional_identity_notice_reference'] = $lockedCycle->privacy_notice_reference;
                    $attributes['optional_identity_consent_purpose'] = 'Identity-record comparison';
                    $attributes['optional_identity_consented_at'] = $lockedApplication->optional_identity_consented_at ?? now(config('app.timezone'));
                } elseif (array_key_exists('optional_identity_consent', $validated)) {
                    $attributes['gender'] = null;
                    $attributes['civil_status'] = null;
                    $attributes['optional_identity_notice_reference'] = null;
                    $attributes['optional_identity_consent_purpose'] = null;
                    $attributes['optional_identity_consented_at'] = null;
                }

                $lockedApplication->fill($attributes);
                $canonical = [
                    'admission_cycle_id' => $lockedCycle->id,
                    'term_id' => $lockedCycle->term_id,
                    'email' => $applicant->email,
                ];

                if ($lockedApplication->application_path === AdmissionApplication::PathTransferee) {
                    $canonical['admission_category'] = ApplicantIntake::AdmissionCategoryTransfer;
                } elseif ($lockedApplication->application_path === AdmissionApplication::PathFirstYear) {
                    $canonical['admission_category'] = ApplicantIntake::AdmissionCategoryFirstTimeCollege;

                    if ($lockedApplication->application_state === AdmissionApplication::StateDraft || $lockedApplication->allowsSubmittedEdit() || $typeCorrectionCommit) {
                        $canonical['prior_college_identifier'] = null;
                    }
                }

                $lockedApplication->forceFill($canonical)->save();

                if ($lockedApplication->application_state === AdmissionApplication::StateSubmitted || $typeCorrectionCommit) {
                    foreach ($evidenceFiles as $requirementId => $file) {
                        if (! $file instanceof UploadedFile) {
                            throw ValidationException::withMessages(["evidence.{$requirementId}" => 'Choose a new private copy or retain the current upload.']);
                        }
                        $requirement = AdmissionRequirement::query()->findOrFail($requirementId);
                        $existing = $lockedApplication->evidenceVersions()->where('admission_requirement_id', $requirementId)->latest('id')->first();
                        $storedEvidence[] = $existing instanceof DocumentEvidence
                            ? app(AdmissionEvidenceService::class)->replace($existing, $applicant, $file, submittedCommit: true)
                            : app(AdmissionEvidenceService::class)->store($lockedApplication, $requirement, $applicant, $file, submittedCommit: true);
                    }

                    return app(SubmitAdmissionApplication::class)->execute($lockedApplication, $applicant, $expectedRequirementSetId, submittedCommit: true, operationId: $operationId);
                }

                if ($assistedBy instanceof User) {
                    activity()
                        ->performedOn($lockedApplication)
                        ->causedBy($assistedBy)
                        ->event('admission_assisted_draft_saved')
                        ->withProperties([
                            'applicant_user_id' => $applicant->id,
                            'authority_reference' => $assistance['authority_reference'],
                            'evidence_reference' => $assistance['evidence_reference'],
                            'reason' => $assistance['reason'],
                        ])
                        ->log('Registrar-assisted Application Draft saved for the Applicant owner.');
                }

                return $lockedApplication->refresh();
            }, attempts: $evidenceFiles === [] ? 3 : 1);
        } catch (Throwable $exception) {
            foreach ($storedEvidence as $evidence) {
                if (! DocumentEvidence::query()->whereKey($evidence->id)->exists()) {
                    Storage::disk($evidence->disk)->delete($evidence->path);
                }
            }
            throw $exception;
        }
    }

    /** @return array{reason: string|null, authority_reference: string|null, evidence_reference: string|null} */
    private function authorizeEntry(
        User $applicant,
        ?User $assistedBy,
        ?string $assistanceReason,
        ?string $assistanceAuthorityReference,
        ?string $assistanceEvidenceReference,
    ): array {
        if (! $applicant->hasRole('applicant')
            || ! $applicant->canAuthenticate()
            || ! $applicant->hasVerifiedEmail()) {
            throw new AuthorizationException('Only an active Applicant may save an admission application.');
        }

        if (! $assistedBy instanceof User) {
            return [
                'reason' => null,
                'authority_reference' => null,
                'evidence_reference' => null,
            ];
        }

        if (! $assistedBy->hasRole(User::StaffRoleRegistrar)
            || ! $assistedBy->canAuthenticate()
            || ! $assistedBy->can('approve-documents')) {
            throw new AuthorizationException('Only an active Registrar with application-review authority may prepare an assisted Draft.');
        }

        return Validator::make([
            'reason' => trim((string) $assistanceReason),
            'authority_reference' => filled($assistanceAuthorityReference) ? trim((string) $assistanceAuthorityReference) : null,
            'evidence_reference' => filled($assistanceEvidenceReference) ? trim((string) $assistanceEvidenceReference) : null,
        ], [
            'reason' => ['required', 'string', 'max:1000'],
            'authority_reference' => ['nullable', 'string', 'max:255'],
            'evidence_reference' => ['nullable', 'string', 'max:255'],
        ])->validate();
    }

    private function assertCycleOpen(AdmissionCycle $cycle): void
    {
        $now = CarbonImmutable::now(config('app.timezone'));

        if ($cycle->state !== AdmissionCycle::StatePublished
            || $cycle->opens_at === null
            || $cycle->closes_at === null
            || $now->lessThan($cycle->opens_at)
            || ! $now->lessThan($cycle->closes_at)) {
            throw ValidationException::withMessages([
                'admission_cycle_id' => 'This Admission Cycle is not currently accepting draft changes or first submissions.',
            ]);
        }
    }

    /** @param list<string> $keys */
    private function assertCorrectionScope(AdmissionApplication $application, array $keys): void
    {
        $activeRequest = $application->correctionRequests()
            ->where('state', ApplicationCorrectionRequest::StateActive)
            ->with('items')
            ->lockForUpdate()
            ->first();
        $allowedFields = $activeRequest?->items
            ->where('scope_type', ApplicationCorrectionItem::ScopeField)
            ->pluck('scope_key')
            ->all() ?? [];
        $submissionDeclarations = ['privacy_acknowledged', 'accuracy_declared'];
        if (array_intersect($allowedFields, ['gender', 'civil_status']) !== []) {
            $submissionDeclarations[] = 'optional_identity_consent';
        }
        if (in_array('lrn', $allowedFields, true)) {
            $submissionDeclarations[] = 'lrn_availability';
        }
        $unscoped = array_values(array_diff($keys, $allowedFields, $submissionDeclarations));

        if (! $activeRequest instanceof ApplicationCorrectionRequest || $unscoped !== []) {
            throw ValidationException::withMessages([
                'correction_scope' => 'Only fields named by the active Registrar correction request may be edited.',
            ]);
        }
    }

    /**
     * Rejects a guardian or emergency contact that names the Applicant themself (#110 item 1).
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertGuardianIsNotApplicant(array $validated, ?AdmissionApplication $application): void
    {
        $value = fn (string $key): ?string => array_key_exists($key, $validated) ? $validated[$key] : $application?->getAttribute($key);

        if (AdmissionApplication::guardianNameMatchesApplicant(
            $value('guardian_full_name'),
            $value('first_name'),
            $value('middle_name'),
            $value('last_name'),
            $value('extension_name'),
        )) {
            throw ValidationException::withMessages([
                'guardian_full_name' => AdmissionApplication::GuardianIsApplicantMessage,
            ]);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function assertApplicationScope(AdmissionCycle $cycle, array $attributes): void
    {
        if (filled($attributes['citizenship_country_code'] ?? null)
            && $attributes['citizenship_country_code'] !== 'PH') {
            throw ValidationException::withMessages([
                'citizenship_country_code' => 'This Applicant path currently supports Philippine citizenship records only. Contact the Registrar at '.config('institution.public.support_phone').' for the authorized process; no unsupported change was saved.',
            ]);
        }

        if (filled($attributes['prior_school_country_code'] ?? null)
            && $attributes['prior_school_country_code'] !== 'PH') {
            throw ValidationException::withMessages([
                'prior_school_country_code' => 'This Applicant path currently supports Philippine prior-school records only. Contact the Registrar at '.config('institution.public.support_phone').' for the authorized process; no unsupported change was saved.',
            ]);
        }

        if (in_array($attributes['lrn_availability'] ?? null, ['NotIssued', 'NotAvailable'], true) && filled($attributes['lrn'] ?? null)) {
            throw ValidationException::withMessages(['lrn' => 'Clear the LRN when its availability is Not issued or Not available.']);
        }

        $path = $attributes['application_path'] ?? null;
        $programId = $attributes['program_id'] ?? null;

        if (blank($path) || blank($programId)) {
            return;
        }

        $pivotFlag = $path === AdmissionApplication::PathTransferee
            ? 'accepts_transferee'
            : 'accepts_first_year';
        $accepts = $cycle->programs()
            ->whereKey($programId)
            ->where('is_active', true)
            ->wherePivot($pivotFlag, true)
            ->exists();

        if (! $accepts) {
            throw ValidationException::withMessages([
                'program_id' => 'Select an active Program accepting this application path.',
            ]);
        }

        $allowedCredentialBases = $path === AdmissionApplication::PathTransferee
            ? [AdmissionApplication::CredentialTransfer]
            : [
                AdmissionApplication::CredentialSeniorHighSchool,
                AdmissionApplication::CredentialAlsAe,
                AdmissionApplication::CredentialPept,
            ];

        if (filled($attributes['credential_basis'] ?? null)
            && ! in_array($attributes['credential_basis'], $allowedCredentialBases, true)) {
            throw ValidationException::withMessages([
                'credential_basis' => 'Select a credential basis published for this application path.',
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function draftRules(?AdmissionApplication $application = null): array
    {
        return [
            'program_id' => ['sometimes', 'nullable', 'integer', Rule::exists((new Program)->getTable(), 'id')],
            'application_path' => ['sometimes', 'nullable', Rule::in([
                AdmissionApplication::PathFirstYear,
                AdmissionApplication::PathTransferee,
            ])],
            'credential_basis' => ['sometimes', 'nullable', 'string', 'max:64'],
            'first_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'middle_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'extension_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            'birth_date' => ['sometimes', 'nullable', 'date', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
            'citizenship_country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'phone' => ['sometimes', 'nullable', 'regex:/^09\d{9}$/'],
            'current_city_municipality' => ['sometimes', 'nullable', 'string', 'between:1,120'],
            'current_province' => ['sometimes', 'nullable', 'string', 'between:1,120'],
            'prior_school_name' => ['sometimes', 'nullable', 'string', 'between:1,160'],
            'prior_school_country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'prior_school_completion_year' => ['sometimes', 'nullable', 'integer', 'digits:4', 'max:'.now('Asia/Manila')->year],
            'lrn' => ['sometimes', 'nullable', 'regex:/^\d{12}$/'],
            'prior_college_identifier' => ['sometimes', 'nullable', 'string', 'between:1,64'],
            'guardian_full_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'guardian_relationship' => ['sometimes', 'nullable', 'string', 'between:1,60'],
            'guardian_mobile' => ['sometimes', 'nullable', 'regex:/^09\d{9}$/'],
            'privacy_acknowledged' => ['sometimes', 'boolean'],
            'accuracy_declared' => ['sometimes', 'boolean'],
            'optional_identity_consent' => ['sometimes', 'boolean'],
            'gender' => ['sometimes', 'nullable', 'string', 'between:1,40', 'prohibited_unless:optional_identity_consent,true', Rule::in(AdmissionApplication::choicesKeepingRecorded(AdmissionApplication::SexChoices, $application?->getRawOriginal('gender')))],
            'civil_status' => ['sometimes', 'nullable', 'string', 'between:1,40', 'prohibited_unless:optional_identity_consent,true', Rule::in(AdmissionApplication::choicesKeepingRecorded(AdmissionApplication::CivilStatusChoices, $application?->getRawOriginal('civil_status')))],
            'lrn_availability' => ['sometimes', 'nullable', Rule::in(['Provided', 'NotIssued', 'NotAvailable'])],
            'current_barangay' => ['sometimes', 'nullable', 'string', 'between:1,120'],
            'current_street_address' => ['sometimes', 'nullable', 'string', 'between:1,160'],
            'current_postal_code' => ['sometimes', 'nullable', 'regex:/^\\d{4}$/'],
            'prior_school_address' => ['sometimes', 'nullable', 'string', 'between:1,160'],
        ];
    }

    /** @return list<string> */
    private function editableAttributes(): array
    {
        return [
            'program_id',
            'application_path',
            'credential_basis',
            'first_name',
            'middle_name',
            'last_name',
            'extension_name',
            'birth_date',
            'citizenship_country_code',
            'phone',
            'current_city_municipality',
            'current_province',
            'prior_school_name',
            'prior_school_country_code',
            'prior_school_completion_year',
            'lrn',
            'lrn_availability',
            'gender',
            'civil_status',
            'current_barangay',
            'current_street_address',
            'current_postal_code',
            'prior_school_address',
            'prior_college_identifier',
            'guardian_full_name',
            'guardian_relationship',
            'guardian_mobile',
        ];
    }
}
