<?php

namespace App\Actions\StudentProfiles;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\AcademicSetup\CurriculumSpreadsheetParser;
use App\Actions\Completion\CompletionReadinessProjection;
use App\Actions\Completion\SupersedeTranscriptSnapshots;
use App\Models\AcademicYear;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\PriorAcademicCredit;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordPriorAcademicCredits
{
    public function __construct(
        private readonly CompletionReadinessProjection $completionReadiness,
        private readonly SupersedeTranscriptSnapshots $supersedeTranscripts,
    ) {}

    /**
     * Append prior academic credit rows to a student profile, skipping exact active duplicates.
     *
     * @param  list<array{
     *     course_specification_id: int,
     *     curriculum_entry_id?: int|null,
     *     term_id?: int|null,
     *     academic_year_label?: string|null,
     *     term_label?: string|null,
     *     year_level?: int|null,
     *     units?: float|int|string|null,
     *     final_grade?: string|null,
     *     result_status?: string|null,
     *     source_school?: string|null,
     *     is_external_transfer?: bool|null
     * }>  $items
     * @return array{created: int, skipped_duplicates: int}
     */
    public function appendCredits(StudentProfile $profile, array $items, User $actor): array
    {
        $this->authorizeRegistrar($actor);

        if ($items === []) {
            return ['created' => 0, 'skipped_duplicates' => 0];
        }

        $result = DB::transaction(function () use ($profile, $items, $actor): array {
            $curriculumEntriesBySpec = $profile->curriculum_version_id !== null
                ? CurriculumEntry::query()
                    ->where('curriculum_version_id', $profile->curriculum_version_id)
                    ->get()
                    ->keyBy('course_specification_id')
                : collect();

            $existingActive = PriorAcademicCredit::query()
                ->where('student_profile_id', $profile->id)
                ->where('state', PriorAcademicCredit::StateActive)
                ->lockForUpdate()
                ->get();

            $existingKeys = $existingActive
                ->map(fn (PriorAcademicCredit $credit): string => $this->dedupeKey(
                    courseSpecId: (int) $credit->course_specification_id,
                    termId: $credit->term_id,
                    academicYearLabel: $credit->academic_year_label,
                    termLabel: $credit->term_label,
                    yearLevel: $credit->year_level,
                ))
                ->flip()
                ->all();

            $specIds = collect($items)->pluck('course_specification_id')->filter()->unique()->values();
            $specs = CourseSpecification::query()->whereIn('id', $specIds)->get()->keyBy('id');

            $created = 0;
            $skipped = 0;

            foreach ($items as $index => $item) {
                $specId = (int) $item['course_specification_id'];
                $spec = $specs->get($specId);

                if (! $spec instanceof CourseSpecification) {
                    continue;
                }

                $this->assertAllowedSpecification($spec, "prior_credits.{$index}.course_specification_id");

                $entry = isset($item['curriculum_entry_id']) && $item['curriculum_entry_id'] !== null
                    ? CurriculumEntry::query()->find((int) $item['curriculum_entry_id'])
                    : $curriculumEntriesBySpec->get($specId);

                $termId = isset($item['term_id']) && $item['term_id'] !== null ? (int) $item['term_id'] : null;
                $ayLabel = filled($item['academic_year_label'] ?? null) ? trim((string) $item['academic_year_label']) : null;
                $termLabel = filled($item['term_label'] ?? null)
                    ? trim((string) $item['term_label'])
                    : ($entry instanceof CurriculumEntry && filled($entry->term_label) ? (string) $entry->term_label : null);
                $entryYear = $entry instanceof CurriculumEntry ? $this->parseYearLevel($entry->year_level) : null;
                $yearLevel = isset($item['year_level']) && $item['year_level'] !== null && $item['year_level'] !== ''
                    ? (int) $item['year_level']
                    : $entryYear;

                $key = $this->dedupeKey($specId, $termId, $ayLabel, $termLabel, $yearLevel);
                if (isset($existingKeys[$key])) {
                    $skipped++;

                    continue;
                }

                $units = isset($item['units']) && $item['units'] !== null && $item['units'] !== ''
                    ? round((float) $item['units'], 2)
                    : round((float) $spec->credit_units, 2);

                $isExternalTransfer = (bool) ($item['is_external_transfer'] ?? false);
                [$resultStatus, $finalGrade] = $this->validateAndNormalizeOutcome(
                    status: $item['result_status'] ?? null,
                    finalGrade: $item['final_grade'] ?? null,
                    isExternalTransfer: $isExternalTransfer,
                    fieldPrefix: "prior_credits.{$index}",
                );

                $this->assertNoActiveEnrollmentCollision($profile, $spec, "prior_credits.{$index}.course_specification_id", lock: true);

                PriorAcademicCredit::query()->create([
                    'student_profile_id' => $profile->id,
                    'course_specification_id' => $specId,
                    'curriculum_entry_id' => $entry?->id,
                    'term_id' => $termId,
                    'academic_year_label' => $ayLabel,
                    'term_label' => $termLabel,
                    'year_level' => $yearLevel,
                    'units' => $units,
                    'final_grade' => $finalGrade,
                    'result_status' => $resultStatus,
                    'source_school' => filled($item['source_school'] ?? null) ? trim((string) $item['source_school']) : null,
                    'is_external_transfer' => $isExternalTransfer,
                    'state' => PriorAcademicCredit::StateActive,
                    'recorded_by' => $actor->id,
                    'recorded_at' => now(),
                ]);

                $existingKeys[$key] = true;
                $created++;
            }

            if ($created > 0) {
                activity('academic_records')
                    ->performedOn($profile)
                    ->causedBy($actor)
                    ->event('prior_academic_credits_recorded')
                    ->withProperties([
                        'student_number' => $profile->student_number,
                        'created_count' => $created,
                        'skipped_duplicates' => $skipped,
                    ])
                    ->log("Recorded {$created} prior academic credit(s)");
            }

            return ['created' => $created, 'skipped_duplicates' => $skipped];
        }, attempts: 3);

        if ($result['created'] > 0) {
            $this->syncDownstreamProjections($profile, $actor, 'Prior academic credits recorded.');
        }

        return $result;
    }

    /**
     * Create or update a single prior academic credit row (e.g., upgrading CREDIT to an exact grade or editing a record).
     *
     * @param  array{
     *     id?: int|null,
     *     course_specification_id?: int|null,
     *     curriculum_entry_id?: int|null,
     *     term_id?: int|null,
     *     academic_year_label?: string|null,
     *     term_label?: string|null,
     *     year_level?: int|null,
     *     units?: float|int|string|null,
     *     final_grade?: string|null,
     *     result_status?: string|null,
     *     source_school?: string|null,
     *     is_external_transfer?: bool|null
     * }  $item
     */
    public function upsertPriorCredit(StudentProfile $profile, array $item, User $actor): PriorAcademicCredit
    {
        $this->authorizeRegistrar($actor);

        $credit = DB::transaction(function () use ($profile, $item, $actor): PriorAcademicCredit {
            $existing = null;
            if (filled($item['id'] ?? null)) {
                $existing = PriorAcademicCredit::query()
                    ->where('student_profile_id', $profile->id)
                    ->where('state', PriorAcademicCredit::StateActive)
                    ->lockForUpdate()
                    ->find((int) $item['id']);

                if (! $existing instanceof PriorAcademicCredit) {
                    throw ValidationException::withMessages([
                        'id' => 'The selected active prior academic credit could not be found for this student.',
                    ]);
                }
            }

            $entry = filled($item['curriculum_entry_id'] ?? null)
                ? CurriculumEntry::query()->with('courseSpecification')->find((int) $item['curriculum_entry_id'])
                : $existing?->curriculumEntry;

            $specId = filled($item['course_specification_id'] ?? null)
                ? (int) $item['course_specification_id']
                : (int) ($entry?->course_specification_id ?? $existing?->course_specification_id ?? 0);

            $spec = CourseSpecification::query()->find($specId);
            if (! $spec instanceof CourseSpecification) {
                throw ValidationException::withMessages([
                    'course_specification_id' => 'Choose a valid course specification for the prior academic credit.',
                ]);
            }

            $this->assertAllowedSpecification($spec, 'course_specification_id');
            $this->assertNoActiveEnrollmentCollision($profile, $spec, 'course_specification_id', lock: true);

            if (! $entry instanceof CurriculumEntry && $profile->curriculum_version_id !== null) {
                $entry = CurriculumEntry::query()
                    ->where('curriculum_version_id', $profile->curriculum_version_id)
                    ->where('course_specification_id', $spec->id)
                    ->first();
            }

            $termId = array_key_exists('term_id', $item)
                ? (filled($item['term_id']) ? (int) $item['term_id'] : null)
                : $existing?->term_id;

            $ayLabel = array_key_exists('academic_year_label', $item)
                ? (filled($item['academic_year_label']) ? trim((string) $item['academic_year_label']) : null)
                : ($existing?->academic_year_label ?? 'Prior Institutional Record');

            $termLabel = array_key_exists('term_label', $item)
                ? (filled($item['term_label']) ? trim((string) $item['term_label']) : null)
                : ($existing?->term_label
                    ?? ($entry instanceof CurriculumEntry && filled($entry->term_label)
                        ? (string) $entry->term_label
                        : ($entry instanceof CurriculumEntry ? $this->termLabelFromType($entry->term_type) : null)));

            $entryYear = $entry instanceof CurriculumEntry ? $this->parseYearLevel($entry->year_level) : null;
            $yearLevel = array_key_exists('year_level', $item)
                ? (filled($item['year_level']) ? (int) $item['year_level'] : null)
                : ($existing?->year_level ?? $entryYear);

            $units = array_key_exists('units', $item) && $item['units'] !== null && $item['units'] !== ''
                ? round((float) $item['units'], 2)
                : ($existing instanceof PriorAcademicCredit ? round((float) $existing->units, 2) : round((float) $spec->credit_units, 2));

            $isExternalTransfer = array_key_exists('is_external_transfer', $item)
                ? (bool) $item['is_external_transfer']
                : ($existing?->isExternalTransfer() ?? false);

            $sourceSchool = array_key_exists('source_school', $item)
                ? (filled($item['source_school']) ? trim((string) $item['source_school']) : null)
                : $existing?->source_school;

            [$resultStatus, $finalGrade] = $this->validateAndNormalizeOutcome(
                status: $item['result_status'] ?? null,
                finalGrade: $item['final_grade'] ?? null,
                isExternalTransfer: $isExternalTransfer,
            );

            if (! $existing instanceof PriorAcademicCredit) {
                $candidates = PriorAcademicCredit::query()
                    ->where('student_profile_id', $profile->id)
                    ->where('course_specification_id', $spec->id)
                    ->where('state', PriorAcademicCredit::StateActive)
                    ->lockForUpdate()
                    ->get();

                $targetKey = $this->dedupeKey($spec->id, $termId, $ayLabel, $termLabel, $yearLevel);
                $existing = $candidates->first(fn (PriorAcademicCredit $candidate): bool => $this->dedupeKey(
                    courseSpecId: (int) $candidate->course_specification_id,
                    termId: $candidate->term_id,
                    academicYearLabel: $candidate->academic_year_label,
                    termLabel: $candidate->term_label,
                    yearLevel: $candidate->year_level,
                ) === $targetKey)
                    ?? $candidates->first(function (PriorAcademicCredit $candidate) use ($termId, $ayLabel, $termLabel, $yearLevel): bool {
                        if ($candidate->term_id !== null || $termId !== null) {
                            return false;
                        }

                        if ($candidate->year_level !== null && $yearLevel !== null && (int) $candidate->year_level !== $yearLevel) {
                            return false;
                        }

                        return $this->dedupeKey((int) $candidate->course_specification_id, null, $candidate->academic_year_label, $candidate->term_label, null)
                            === $this->dedupeKey((int) $candidate->course_specification_id, null, $ayLabel, $termLabel, null);
                    })
                    ?? $candidates->first(fn (PriorAcademicCredit $candidate): bool => $candidate->result_status === PriorAcademicCredit::ResultCredited
                        && strtoupper((string) ($candidate->final_grade ?? '')) === 'CREDIT');
            }

            if ($existing instanceof PriorAcademicCredit) {
                $previousGrade = $existing->final_grade;
                $previousStatus = $existing->result_status;

                $existing->forceFill([
                    'course_specification_id' => $spec->id,
                    'curriculum_entry_id' => $entry?->id,
                    'term_id' => $termId,
                    'academic_year_label' => $ayLabel,
                    'term_label' => $termLabel,
                    'year_level' => $yearLevel,
                    'units' => $units,
                    'final_grade' => $finalGrade,
                    'result_status' => $resultStatus,
                    'source_school' => $sourceSchool,
                    'is_external_transfer' => $isExternalTransfer,
                ])->save();

                activity('academic_records')
                    ->performedOn($profile)
                    ->causedBy($actor)
                    ->event('prior_academic_credit_upserted')
                    ->withProperties([
                        'student_number' => $profile->student_number,
                        'prior_academic_credit_id' => $existing->id,
                        'course_specification_id' => $spec->id,
                        'previous_grade' => $previousGrade,
                        'new_grade' => $finalGrade,
                        'previous_status' => $previousStatus,
                        'new_status' => $resultStatus,
                        'is_external_transfer' => $isExternalTransfer,
                    ])
                    ->log('Updated prior academic credit');

                return $existing->refresh();
            }

            $created = PriorAcademicCredit::query()->create([
                'student_profile_id' => $profile->id,
                'course_specification_id' => $spec->id,
                'curriculum_entry_id' => $entry?->id,
                'term_id' => $termId,
                'academic_year_label' => $ayLabel,
                'term_label' => $termLabel,
                'year_level' => $yearLevel,
                'units' => $units,
                'final_grade' => $finalGrade,
                'result_status' => $resultStatus,
                'source_school' => $sourceSchool,
                'is_external_transfer' => $isExternalTransfer,
                'state' => PriorAcademicCredit::StateActive,
                'recorded_by' => $actor->id,
                'recorded_at' => now(),
            ]);

            activity('academic_records')
                ->performedOn($profile)
                ->causedBy($actor)
                ->event('prior_academic_credit_upserted')
                ->withProperties([
                    'student_number' => $profile->student_number,
                    'prior_academic_credit_id' => $created->id,
                    'course_specification_id' => $spec->id,
                    'new_grade' => $finalGrade,
                    'new_status' => $resultStatus,
                    'is_external_transfer' => $isExternalTransfer,
                ])
                ->log('Recorded prior academic credit');

            return $created;
        }, attempts: 3);

        $this->syncDownstreamProjections($profile, $actor, 'Prior academic credit updated.');

        return $credit;
    }

    /**
     * Settle an active pre-TALA INC record to a completed numeric grade (1.00–4.00) or lapsed failing grade (5.00).
     */
    public function settlePriorInc(
        PriorAcademicCredit $credit,
        string $finalGrade,
        User $actor,
        ?string $resultStatus = null,
        ?string $reason = null,
    ): PriorAcademicCredit {
        $this->authorizeRegistrar($actor);

        $settled = DB::transaction(function () use ($credit, $finalGrade, $actor, $resultStatus, $reason): PriorAcademicCredit {
            $locked = PriorAcademicCredit::query()
                ->with('studentProfile')
                ->lockForUpdate()
                ->findOrFail($credit->id);

            if ($locked->state !== PriorAcademicCredit::StateActive) {
                throw ValidationException::withMessages([
                    'final_grade' => 'Only an active prior INC record can be settled.',
                ]);
            }

            if ($locked->result_status !== PriorAcademicCredit::ResultInc && $locked->effectiveResultCode() !== 'INC') {
                throw ValidationException::withMessages([
                    'final_grade' => 'This prior academic record is not currently marked INC.',
                ]);
            }

            $cleanGrade = strtoupper(trim($finalGrade));
            if ($cleanGrade === '' || $cleanGrade === 'INC') {
                throw ValidationException::withMessages([
                    'final_grade' => 'Enter a final passing grade (1.00–4.00) or 5.00 to settle this prior INC record.',
                ]);
            }

            [$normalizedStatus, $normalizedGrade] = $this->validateAndNormalizeOutcome(
                status: $resultStatus,
                finalGrade: $finalGrade,
                isExternalTransfer: $locked->isExternalTransfer(),
            );

            if ($normalizedStatus === PriorAcademicCredit::ResultInc) {
                throw ValidationException::withMessages([
                    'result_status' => 'Settling a prior INC record requires a resolved outcome (passed, failed, credited, or dropped).',
                ]);
            }

            $previousGrade = $locked->final_grade;

            $locked->forceFill([
                'final_grade' => $normalizedGrade,
                'result_status' => $normalizedStatus,
            ])->save();

            activity('academic_records')
                ->performedOn($locked->studentProfile)
                ->causedBy($actor)
                ->event('prior_inc_settled')
                ->withProperties([
                    'student_number' => $locked->studentProfile?->student_number,
                    'prior_academic_credit_id' => $locked->id,
                    'previous_grade' => $previousGrade,
                    'new_grade' => $normalizedGrade,
                    'result_status' => $normalizedStatus,
                    'reason' => filled($reason) ? trim((string) $reason) : null,
                ])
                ->log("Settled prior INC record to {$normalizedGrade}");

            return $locked->refresh();
        }, attempts: 3);

        $profile = $settled->studentProfile;
        if ($profile instanceof StudentProfile) {
            $this->syncDownstreamProjections($profile, $actor, 'Pre-TALA INC record settled.');
        }

        return $settled;
    }

    /**
     * Revoke an active prior academic credit while preserving immutable audit history.
     */
    public function revokePriorCredit(PriorAcademicCredit $credit, User $actor, ?string $reason = null): PriorAcademicCredit
    {
        $this->authorizeRegistrar($actor);

        $wasActive = false;
        $revoked = DB::transaction(function () use ($credit, $actor, $reason, &$wasActive): PriorAcademicCredit {
            $locked = PriorAcademicCredit::query()
                ->with('studentProfile')
                ->lockForUpdate()
                ->findOrFail($credit->id);

            if ($locked->state === PriorAcademicCredit::StateRevoked) {
                return $locked;
            }

            $wasActive = true;
            $locked->forceFill([
                'state' => PriorAcademicCredit::StateRevoked,
                'revoked_by' => $actor->id,
                'revoked_at' => now(),
            ])->save();

            activity('academic_records')
                ->performedOn($locked->studentProfile)
                ->causedBy($actor)
                ->event('prior_academic_credit_revoked')
                ->withProperties([
                    'student_number' => $locked->studentProfile?->student_number,
                    'prior_academic_credit_id' => $locked->id,
                    'course_specification_id' => $locked->course_specification_id,
                    'reason' => filled($reason) ? trim((string) $reason) : null,
                ])
                ->log('Revoked prior academic credit');

            return $locked->refresh();
        }, attempts: 3);

        if ($wasActive && $revoked->studentProfile instanceof StudentProfile) {
            $this->syncDownstreamProjections($revoked->studentProfile, $actor, 'Prior academic credit revoked.');
        }

        return $revoked;
    }

    /**
     * Normalize raw prior-exception input (string tokens or structured item arrays) into canonical items.
     *
     * Supported states: `failed` (`5.00`), `inc` (`INC`), `dropped` (`DRP`/`W`), `not_taken`.
     *
     * @return list<array{
     *     curriculum_entry_id: int|null,
     *     course_specification_id: int|null,
     *     course_code: string|null,
     *     status: string,
     *     final_grade: string|null,
     *     academic_year_label: string|null,
     *     term_label: string|null,
     *     year_level: int|null,
     *     source_school: string|null
     * }>
     */
    public static function normalizeExceptionItems(mixed $rawExceptions): array
    {
        if ($rawExceptions === null || $rawExceptions === '' || $rawExceptions === []) {
            return [];
        }

        $items = [];
        if (is_string($rawExceptions)) {
            $tokens = preg_split('/[;,\r\n]+/', $rawExceptions) ?: [];
            foreach ($tokens as $token) {
                $clean = trim($token);
                if ($clean === '') {
                    continue;
                }

                $code = $clean;
                $rawState = 'failed';
                $rawGrade = null;

                if (preg_match('/^(.+?)\s*(?::|=|\()\s*([^()]+?)\s*\)?$/', $clean, $matches) === 1) {
                    $code = trim($matches[1]);
                    $rawState = trim($matches[2]);
                }

                [$status, $grade] = self::normalizeExceptionStatusAndGrade($rawState, $rawGrade);
                $items[] = [
                    'curriculum_entry_id' => null,
                    'course_specification_id' => null,
                    'course_code' => $code,
                    'status' => $status,
                    'final_grade' => $grade,
                    'academic_year_label' => null,
                    'term_label' => null,
                    'year_level' => null,
                    'source_school' => null,
                ];
            }

            return $items;
        }

        if (! is_array($rawExceptions)) {
            return [];
        }

        foreach ($rawExceptions as $row) {
            if (is_string($row)) {
                array_push($items, ...self::normalizeExceptionItems($row));

                continue;
            }

            if (! is_array($row)) {
                continue;
            }

            $entryId = filled($row['curriculum_entry_id'] ?? null) ? (int) $row['curriculum_entry_id'] : null;
            $specId = filled($row['course_specification_id'] ?? null) ? (int) $row['course_specification_id'] : null;
            $code = filled($row['course_code'] ?? ($row['code'] ?? null))
                ? trim((string) ($row['course_code'] ?? $row['code']))
                : null;

            if ($entryId === null && $specId === null && $code === null) {
                continue;
            }

            $rawState = (string) ($row['status'] ?? ($row['result_status'] ?? ($row['state'] ?? ($row['final_grade'] ?? 'failed'))));
            $rawGrade = filled($row['final_grade'] ?? null) ? trim((string) $row['final_grade']) : null;
            [$status, $grade] = self::normalizeExceptionStatusAndGrade($rawState, $rawGrade);

            $items[] = [
                'curriculum_entry_id' => $entryId,
                'course_specification_id' => $specId,
                'course_code' => $code,
                'status' => $status,
                'final_grade' => $grade,
                'academic_year_label' => filled($row['academic_year_label'] ?? null) ? trim((string) $row['academic_year_label']) : null,
                'term_label' => filled($row['term_label'] ?? null) ? trim((string) $row['term_label']) : null,
                'year_level' => filled($row['year_level'] ?? null) ? (int) $row['year_level'] : null,
                'source_school' => filled($row['source_school'] ?? null) ? trim((string) $row['source_school']) : null,
            ];
        }

        return $items;
    }

    /**
     * Validate normalized exceptions against a curriculum version and resolve each item to a CurriculumEntry.
     *
     * @param  list<array<string, mixed>>  $exceptions
     * @return array<int, array{
     *     entry: CurriculumEntry,
     *     status: string,
     *     final_grade: string|null,
     *     academic_year_label: string|null,
     *     term_label: string|null,
     *     year_level: int|null,
     *     source_school: string|null
     * }>
     */
    public static function resolveCurriculumExceptions(int $curriculumVersionId, array $exceptions): array
    {
        if ($exceptions === []) {
            return [];
        }

        $entries = CurriculumEntry::query()
            ->with('courseSpecification.course')
            ->where('curriculum_version_id', $curriculumVersionId)
            ->orderBy('year_level')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        $byEntryId = $entries->keyBy('id');
        $bySpecId = $entries->keyBy('course_specification_id');
        $byExactCode = [];
        $byNormalizedCode = [];

        foreach ($entries as $entry) {
            $code = (string) ($entry->courseSpecification?->course?->code ?? '');
            if ($code === '') {
                continue;
            }

            $exact = strtoupper(trim((string) preg_replace('/\s+/', ' ', $code)));
            $norm = CurriculumSpreadsheetParser::normalizeMatchCode($code);
            $byExactCode[$exact] ??= $entry;
            if ($norm !== '') {
                $byNormalizedCode[$norm] ??= $entry;
            }
        }

        $resolved = [];
        foreach ($exceptions as $index => $item) {
            $entry = null;
            if (filled($item['curriculum_entry_id'] ?? null)) {
                $entry = $byEntryId->get((int) $item['curriculum_entry_id']);
            } elseif (filled($item['course_specification_id'] ?? null)) {
                $entry = $bySpecId->get((int) $item['course_specification_id']);
            } elseif (filled($item['course_code'] ?? null)) {
                $rawCode = trim((string) $item['course_code']);
                $exact = strtoupper((string) preg_replace('/\s+/', ' ', $rawCode));
                $norm = CurriculumSpreadsheetParser::normalizeMatchCode($rawCode);
                $entry = $byExactCode[$exact] ?? ($norm !== '' ? ($byNormalizedCode[$norm] ?? null) : null);
            }

            if (! $entry instanceof CurriculumEntry) {
                $label = $item['course_code'] ?? $item['curriculum_entry_id'] ?? $item['course_specification_id'] ?? ('#'.($index + 1));
                throw ValidationException::withMessages([
                    'prior_exceptions' => "Prior exception subject '{$label}' was not found in the assigned curriculum version.",
                ]);
            }

            $resolved[(int) $entry->id] = [
                'entry' => $entry,
                'status' => (string) $item['status'],
                'final_grade' => $item['final_grade'] ?? null,
                'academic_year_label' => $item['academic_year_label'] ?? null,
                'term_label' => $item['term_label'] ?? null,
                'year_level' => $item['year_level'] ?? null,
                'source_school' => $item['source_school'] ?? null,
            ];
        }

        return $resolved;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private static function normalizeExceptionStatusAndGrade(string $rawState, ?string $rawGrade): array
    {
        $cleanState = strtolower(str_replace(['_', '-'], ' ', trim($rawState)));
        $cleanState = (string) preg_replace('/\s+/', ' ', $cleanState);
        $upperGrade = strtoupper(trim((string) ($rawGrade ?? '')));

        if (in_array($cleanState, ['not taken', 'nottaken', 'skip', 'skipped', 'unencoded', 'none'], true)) {
            return ['not_taken', null];
        }

        if (in_array($cleanState, ['inc', 'incomplete', 'incomplete (inc)'], true)) {
            return [PriorAcademicCredit::ResultInc, 'INC'];
        }

        if (in_array($cleanState, ['drp', 'w', 'drop', 'dropped', 'dropped (drp)', 'withdrawn'], true)) {
            return [PriorAcademicCredit::ResultDropped, $upperGrade === 'W' ? 'W' : 'DRP'];
        }

        if (in_array($cleanState, ['failed', 'fail', 'failed (5.00)', '5', '5.0', '5.00'], true)
            || (is_numeric($cleanState) && (float) $cleanState > 4.00 && (float) $cleanState <= 5.00)) {
            $grade = $rawGrade !== null && is_numeric($rawGrade) && (float) $rawGrade > 4.00 && (float) $rawGrade <= 5.00
                ? number_format((float) $rawGrade, 2, '.', '')
                : (is_numeric($cleanState) ? number_format((float) $cleanState, 2, '.', '') : '5.00');

            return [PriorAcademicCredit::ResultFailed, $grade];
        }

        throw ValidationException::withMessages([
            'prior_exceptions' => "Unsupported prior exception state '{$rawState}'. Use Failed (5.00), INC, DRP, or Not Taken.",
        ]);
    }

    /**
     * Idempotently credit all curriculum subjects up to and including (yearLevel, termType) with CREDIT,
     * applying any explicit exceptions (`failed`, `inc`, `dropped`, or `not_taken`) with their originating period.
     *
     * @param  list<array<string, mixed>>  $exceptions
     * @return array{created: int, skipped_duplicates: int, exceptions_recorded: int}
     */
    public function applyCompletedThroughTerm(
        StudentProfile $profile,
        int $yearLevel,
        string $termType,
        User $actor,
        ?string $academicYearLabel = null,
        ?string $sourceSchool = null,
        array $exceptions = [],
    ): array {
        $this->authorizeRegistrar($actor);

        $targetTermOrder = $this->termTypeOrder($termType);
        if ($yearLevel < 1 || $targetTermOrder === null) {
            throw ValidationException::withMessages([
                'completed_through_term_type' => 'Specify a valid completed-through year level and term type.',
            ]);
        }

        if ($profile->curriculum_version_id === null) {
            throw ValidationException::withMessages([
                'curriculum_version_id' => 'Student profile must have an assigned curriculum version before applying cohort credits.',
            ]);
        }

        $normalizedExceptions = self::normalizeExceptionItems($exceptions);
        $resolvedExceptions = self::resolveCurriculumExceptions((int) $profile->curriculum_version_id, $normalizedExceptions);

        $result = DB::transaction(function () use (
            $profile,
            $yearLevel,
            $termType,
            $targetTermOrder,
            $actor,
            $academicYearLabel,
            $sourceSchool,
            $resolvedExceptions,
        ): array {
            $entries = CurriculumEntry::query()
                ->with('courseSpecification')
                ->where('curriculum_version_id', $profile->curriculum_version_id)
                ->orderBy('year_level')
                ->orderBy('sequence')
                ->orderBy('id')
                ->get()
                ->filter(function (CurriculumEntry $entry) use ($yearLevel, $targetTermOrder): bool {
                    $entryYear = $this->parseYearLevel($entry->year_level);
                    $entryTermOrder = $this->termTypeOrder($entry->term_type) ?? 1;

                    if ($entryYear === null) {
                        return false;
                    }

                    return $entryYear < $yearLevel
                        || ($entryYear === $yearLevel && $entryTermOrder <= $targetTermOrder);
                })
                ->values();

            $activeCredits = PriorAcademicCredit::query()
                ->where('student_profile_id', $profile->id)
                ->where('state', PriorAcademicCredit::StateActive)
                ->lockForUpdate()
                ->get();

            $passingSpecIds = $activeCredits
                ->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing())
                ->pluck('course_specification_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->flip()
                ->all();

            $existingPeriodKeys = $activeCredits
                ->map(fn (PriorAcademicCredit $credit): string => $this->dedupeKey(
                    courseSpecId: (int) $credit->course_specification_id,
                    termId: $credit->term_id,
                    academicYearLabel: $credit->academic_year_label,
                    termLabel: $credit->term_label,
                    yearLevel: $credit->year_level,
                ))
                ->flip()
                ->all();

            $created = 0;
            $skipped = 0;
            $exceptionsRecorded = 0;
            $handledExceptionEntryIds = [];
            $cleanSchool = filled($sourceSchool) ? trim((string) $sourceSchool) : null;

            foreach ($entries as $entry) {
                $spec = $entry->courseSpecification;
                if (! $spec instanceof CourseSpecification || $spec->state === CourseSpecification::StateDraft) {
                    continue;
                }

                $entryYear = $this->parseYearLevel($entry->year_level);
                $entryAy = $this->resolveAcademicYearLabelForEntry($profile, $entryYear, $academicYearLabel);

                $exception = $resolvedExceptions[(int) $entry->id] ?? null;
                if ($exception !== null) {
                    $handledExceptionEntryIds[(int) $entry->id] = true;

                    if ($exception['status'] === 'not_taken') {
                        continue;
                    }

                    $recorded = $this->createExceptionCreditIfAbsent(
                        profile: $profile,
                        entry: $entry,
                        spec: $spec,
                        exception: $exception,
                        defaultAy: $academicYearLabel,
                        defaultSchool: $cleanSchool,
                        actor: $actor,
                        existingPeriodKeys: $existingPeriodKeys,
                    );

                    if ($recorded) {
                        $created++;
                        $exceptionsRecorded++;
                    } else {
                        $skipped++;
                    }

                    continue;
                }

                if (isset($passingSpecIds[(int) $spec->id])) {
                    $skipped++;

                    continue;
                }

                $this->assertNoActiveEnrollmentCollision($profile, $spec, 'completed_through_term_type', lock: true);

                PriorAcademicCredit::query()->create([
                    'student_profile_id' => $profile->id,
                    'course_specification_id' => (int) $spec->id,
                    'curriculum_entry_id' => (int) $entry->id,
                    'term_id' => null,
                    'academic_year_label' => $entryAy,
                    'term_label' => filled($entry->term_label) ? (string) $entry->term_label : $this->termLabelFromType($entry->term_type),
                    'year_level' => $entryYear,
                    'units' => round((float) $spec->credit_units, 2),
                    'final_grade' => 'CREDIT',
                    'result_status' => PriorAcademicCredit::ResultCredited,
                    'source_school' => $cleanSchool,
                    'is_external_transfer' => false,
                    'state' => PriorAcademicCredit::StateActive,
                    'recorded_by' => $actor->id,
                    'recorded_at' => now(),
                ]);

                $passingSpecIds[(int) $spec->id] = true;
                $created++;
            }

            foreach ($resolvedExceptions as $entryId => $exception) {
                if (isset($handledExceptionEntryIds[$entryId]) || $exception['status'] === 'not_taken') {
                    continue;
                }

                $entry = $exception['entry'];
                $spec = $entry->courseSpecification;
                if (! $spec instanceof CourseSpecification || $spec->state === CourseSpecification::StateDraft) {
                    continue;
                }

                $recorded = $this->createExceptionCreditIfAbsent(
                    profile: $profile,
                    entry: $entry,
                    spec: $spec,
                    exception: $exception,
                    defaultAy: $academicYearLabel,
                    defaultSchool: $cleanSchool,
                    actor: $actor,
                    existingPeriodKeys: $existingPeriodKeys,
                );

                if ($recorded) {
                    $created++;
                    $exceptionsRecorded++;
                } else {
                    $skipped++;
                }
            }

            if ($created > 0) {
                activity('academic_records')
                    ->performedOn($profile)
                    ->causedBy($actor)
                    ->event('prior_cohort_credits_applied')
                    ->withProperties([
                        'student_number' => $profile->student_number,
                        'completed_through_year_level' => $yearLevel,
                        'completed_through_term_type' => $termType,
                        'created_count' => $created,
                        'skipped_duplicates' => $skipped,
                        'exceptions_recorded' => $exceptionsRecorded,
                    ])
                    ->log("Applied {$created} prior cohort credit(s) through Year {$yearLevel}");
            }

            return [
                'created' => $created,
                'skipped_duplicates' => $skipped,
                'exceptions_recorded' => $exceptionsRecorded,
            ];
        }, attempts: 3);

        if ($result['created'] > 0) {
            $this->syncDownstreamProjections($profile, $actor, 'Prior cohort credits applied.');
        }

        return $result;
    }

    /**
     * Synchronize prior subjects from the 3-state checklist (`passed` | `deficient` | `not_taken`),
     * preserving existing numeric grades and multi-attempt retake history while allowing explicit
     * passing numeric grades (`1.00–4.00`) and failure-origin recording (`Failed`, `INC`, `DRP`) with Year/Term/AY metadata.
     *
     * @param  array<int, array{
     *     status: string,
     *     passed_grade?: string|null,
     *     result_status?: string|null,
     *     final_grade?: string|null,
     *     academic_year_label?: string|null,
     *     term_label?: string|null,
     *     year_level?: int|null
     * }>  $outcomesByEntryId
     * @return array{added: int, updated: int, revoked: int}
     */
    public function syncChecklistWithOutcomes(
        StudentProfile $profile,
        array $outcomesByEntryId,
        User $actor,
        ?string $academicYearLabel = null,
        ?string $sourceSchool = null,
        bool $isExternalTransfer = false,
    ): array {
        $this->authorizeRegistrar($actor);

        $result = DB::transaction(function () use (
            $profile,
            $outcomesByEntryId,
            $actor,
            $academicYearLabel,
            $sourceSchool,
            $isExternalTransfer,
        ): array {
            $entries = CurriculumEntry::query()
                ->with('courseSpecification')
                ->where('curriculum_version_id', $profile->curriculum_version_id)
                ->get()
                ->keyBy('id');

            $activeCredits = PriorAcademicCredit::query()
                ->where('student_profile_id', $profile->id)
                ->where('state', PriorAcademicCredit::StateActive)
                ->lockForUpdate()
                ->get();

            $activeByEntryId = $activeCredits
                ->filter(fn (PriorAcademicCredit $credit): bool => $credit->curriculum_entry_id !== null)
                ->groupBy('curriculum_entry_id');

            $activePassingBySpecId = $activeCredits
                ->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing())
                ->groupBy('course_specification_id');

            $added = 0;
            $updated = 0;
            $revoked = 0;
            $cleanSchool = filled($sourceSchool) ? trim((string) $sourceSchool) : null;

            foreach ($outcomesByEntryId as $rawEntryId => $outcome) {
                $entryId = (int) $rawEntryId;
                $entry = $entries->get($entryId);
                if (! $entry instanceof CurriculumEntry || ! $entry->courseSpecification instanceof CourseSpecification) {
                    continue;
                }

                $spec = $entry->courseSpecification;
                if ($spec->state === CourseSpecification::StateDraft) {
                    continue;
                }

                $state = strtolower(trim((string) ($outcome['status'] ?? 'not_taken')));
                /** @var Collection<int, PriorAcademicCredit> $entryCredits */
                $entryCredits = $activeByEntryId->get($entryId, collect());

                if ($state === 'not_taken') {
                    foreach ($entryCredits as $credit) {
                        $credit->forceFill([
                            'state' => PriorAcademicCredit::StateRevoked,
                            'revoked_by' => $actor->id,
                            'revoked_at' => now(),
                        ])->save();
                        $revoked++;
                    }

                    continue;
                }

                if ($state === 'passed') {
                    $hasPassedGradeKey = array_key_exists('passed_grade', $outcome);
                    $rawPassedGrade = $hasPassedGradeKey
                        ? trim((string) ($outcome['passed_grade'] ?? ''))
                        : '';
                    $explicitPassingFinalGrade = null;
                    if (! $hasPassedGradeKey && filled($outcome['final_grade'] ?? null)) {
                        $candidate = trim((string) $outcome['final_grade']);
                        $upperCandidate = strtoupper($candidate);
                        if ((is_numeric($candidate) && (float) $candidate >= 1.00 && (float) $candidate <= 4.00)
                            || in_array($upperCandidate, ['CREDIT', 'CREDITED', 'TC'], true)) {
                            $explicitPassingFinalGrade = $candidate;
                        }
                    }

                    $hasExplicitPassingGradeInput = $hasPassedGradeKey || $explicitPassingFinalGrade !== null;
                    $effectiveGradeInput = $hasPassedGradeKey ? $rawPassedGrade : (string) ($explicitPassingFinalGrade ?? '');

                    [$targetStatus, $targetGrade] = $this->resolveChecklistPassedOutcome(
                        rawGrade: $effectiveGradeInput,
                        isExternalTransfer: $isExternalTransfer,
                        fieldKey: "entry_outcomes.e{$entryId}.passed_grade",
                    );

                    $entryYear = $this->parseYearLevel($entry->year_level);
                    $targetAy = $this->resolveAcademicYearLabelForEntry($profile, $entryYear, $academicYearLabel);
                    $targetTerm = filled($entry->term_label) ? (string) $entry->term_label : $this->termLabelFromType($entry->term_type);

                    /** @var PriorAcademicCredit|null $existingPassing */
                    $existingPassing = $entryCredits->first(fn (PriorAcademicCredit $credit): bool => $credit->isPassing());
                    $hasOtherPassingBySpec = $activePassingBySpecId->get((int) $spec->id, collect())
                        ->contains(fn (PriorAcademicCredit $credit): bool => (int) $credit->curriculum_entry_id !== $entryId);

                    if (! $existingPassing instanceof PriorAcademicCredit && ! $hasOtherPassingBySpec) {
                        $this->assertNoActiveEnrollmentCollision($profile, $spec, "entry_outcomes.e{$entryId}.passed_grade", lock: true);

                        // Only revoke a non-passing row on the same entry if the Registrar flipped it from deficient -> passed with no other passing record.
                        foreach ($entryCredits as $credit) {
                            if (! $credit->isPassing()) {
                                $credit->forceFill([
                                    'state' => PriorAcademicCredit::StateRevoked,
                                    'revoked_by' => $actor->id,
                                    'revoked_at' => now(),
                                ])->save();
                                $revoked++;
                            }
                        }

                        $created = PriorAcademicCredit::query()->create([
                            'student_profile_id' => $profile->id,
                            'course_specification_id' => (int) $spec->id,
                            'curriculum_entry_id' => (int) $entry->id,
                            'term_id' => null,
                            'academic_year_label' => $targetAy,
                            'term_label' => $targetTerm,
                            'year_level' => $entryYear,
                            'units' => round((float) $spec->credit_units, 2),
                            'final_grade' => $targetGrade,
                            'result_status' => $targetStatus,
                            'source_school' => $cleanSchool,
                            'is_external_transfer' => $isExternalTransfer,
                            'state' => PriorAcademicCredit::StateActive,
                            'recorded_by' => $actor->id,
                            'recorded_at' => now(),
                        ]);
                        $activePassingBySpecId->put((int) $spec->id, collect([$created]));
                        $added++;
                    } elseif ($existingPassing instanceof PriorAcademicCredit) {
                        $nextIsExternal = $hasExplicitPassingGradeInput
                            ? $isExternalTransfer
                            : $existingPassing->isExternalTransfer();
                        $nextAy = ($existingPassing->academic_year_label === null || strcasecmp((string) $existingPassing->academic_year_label, 'Prior Institutional Record') === 0)
                            && $targetAy !== 'Prior Institutional Record'
                            ? $targetAy
                            : $existingPassing->academic_year_label;

                        $shouldUpdateGrade = $hasExplicitPassingGradeInput && (
                            $existingPassing->result_status !== $targetStatus
                            || $existingPassing->effectiveResultCode() !== $targetGrade
                            || $existingPassing->isExternalTransfer() !== $nextIsExternal
                        );
                        $shouldUpgradeAy = $nextAy !== $existingPassing->academic_year_label;

                        if ($shouldUpdateGrade || $shouldUpgradeAy) {
                            $this->assertNoActiveEnrollmentCollision($profile, $spec, "entry_outcomes.e{$entryId}.passed_grade", lock: true);

                            $updates = ['academic_year_label' => $nextAy];
                            if ($shouldUpdateGrade) {
                                $updates['result_status'] = $targetStatus;
                                $updates['final_grade'] = $targetGrade;
                                $updates['is_external_transfer'] = $nextIsExternal;
                                if ($cleanSchool !== null) {
                                    $updates['source_school'] = $cleanSchool;
                                }
                            }
                            $existingPassing->forceFill($updates)->save();
                            $updated++;
                        }
                    }

                    continue;
                }

                if ($state === 'deficient') {
                    $targetYear = filled($outcome['year_level'] ?? null)
                        ? (int) $outcome['year_level']
                        : $this->parseYearLevel($entry->year_level);
                    $targetTerm = filled($outcome['term_label'] ?? null)
                        ? trim((string) $outcome['term_label'])
                        : (filled($entry->term_label) ? (string) $entry->term_label : $this->termLabelFromType($entry->term_type));
                    $rawOutcomeAy = filled($outcome['academic_year_label'] ?? null)
                        ? trim((string) $outcome['academic_year_label'])
                        : null;
                    $targetAy = ($rawOutcomeAy !== null && strcasecmp($rawOutcomeAy, 'Prior Institutional Record') !== 0)
                        ? $rawOutcomeAy
                        : $this->resolveAcademicYearLabelForEntry($profile, $targetYear, $academicYearLabel);

                    [$normalizedStatus, $normalizedGrade] = $this->validateAndNormalizeOutcome(
                        status: $outcome['result_status'] ?? PriorAcademicCredit::ResultFailed,
                        finalGrade: $outcome['final_grade'] ?? null,
                        isExternalTransfer: false,
                        fieldPrefix: "entry_outcomes.e{$entryId}",
                    );

                    // Revoke any active passing CREDIT/TC placeholder on this entry if switching from passed -> deficient.
                    foreach ($entryCredits as $credit) {
                        if ($credit->isPassing()) {
                            $credit->forceFill([
                                'state' => PriorAcademicCredit::StateRevoked,
                                'revoked_by' => $actor->id,
                                'revoked_at' => now(),
                            ])->save();
                            $revoked++;
                        }
                    }

                    $targetKey = $this->dedupeKey((int) $spec->id, null, $targetAy, $targetTerm, $targetYear);
                    $existingDeficient = $entryCredits->first(fn (PriorAcademicCredit $credit): bool => ! $credit->isPassing()
                        && $this->dedupeKey((int) $credit->course_specification_id, $credit->term_id, $credit->academic_year_label, $credit->term_label, $credit->year_level) === $targetKey)
                        ?? $entryCredits->first(fn (PriorAcademicCredit $credit): bool => ! $credit->isPassing());

                    if ($existingDeficient instanceof PriorAcademicCredit) {
                        $changed = $existingDeficient->result_status !== $normalizedStatus
                            || $existingDeficient->effectiveResultCode() !== $normalizedGrade
                            || $existingDeficient->academic_year_label !== $targetAy
                            || $existingDeficient->term_label !== $targetTerm
                            || (int) ($existingDeficient->year_level ?? 0) !== (int) ($targetYear ?? 0);

                        if ($changed) {
                            $this->assertNoActiveEnrollmentCollision($profile, $spec, "entry_outcomes.e{$entryId}.final_grade", lock: true);

                            $existingDeficient->forceFill([
                                'academic_year_label' => $targetAy,
                                'term_label' => $targetTerm,
                                'year_level' => $targetYear,
                                'final_grade' => $normalizedGrade,
                                'result_status' => $normalizedStatus,
                            ])->save();
                            $updated++;
                        }
                    } else {
                        $this->assertNoActiveEnrollmentCollision($profile, $spec, "entry_outcomes.e{$entryId}.final_grade", lock: true);

                        PriorAcademicCredit::query()->create([
                            'student_profile_id' => $profile->id,
                            'course_specification_id' => (int) $spec->id,
                            'curriculum_entry_id' => (int) $entry->id,
                            'term_id' => null,
                            'academic_year_label' => $targetAy,
                            'term_label' => $targetTerm,
                            'year_level' => $targetYear,
                            'units' => round((float) $spec->credit_units, 2),
                            'final_grade' => $normalizedGrade,
                            'result_status' => $normalizedStatus,
                            'source_school' => $cleanSchool,
                            'is_external_transfer' => false,
                            'state' => PriorAcademicCredit::StateActive,
                            'recorded_by' => $actor->id,
                            'recorded_at' => now(),
                        ]);
                        $added++;
                    }
                }
            }

            if ($added > 0 || $updated > 0 || $revoked > 0) {
                activity('academic_records')
                    ->performedOn($profile)
                    ->causedBy($actor)
                    ->event('prior_academic_credits_updated')
                    ->withProperties([
                        'student_number' => $profile->student_number,
                        'added' => $added,
                        'updated' => $updated,
                        'revoked' => $revoked,
                    ])
                    ->log("Updated prior academic credits (+{$added}, ~{$updated}, -{$revoked})");
            }

            return ['added' => $added, 'updated' => $updated, 'revoked' => $revoked];
        }, attempts: 3);

        if ($result['added'] > 0 || $result['updated'] > 0 || $result['revoked'] > 0) {
            $this->syncDownstreamProjections($profile, $actor, 'Prior academic credits updated.');
        }

        return $result;
    }

    /**
     * Synchronize prior credited subjects from the checklist while preserving ACTIVE / REVOKED history.
     * Only touches passing/credited rows and never revokes historical failed, INC, or dropped records.
     *
     * @param  list<int>  $selectedEntryIds
     * @return array{added: int, revoked: int}
     */
    public function syncChecklistCredits(
        StudentProfile $profile,
        array $selectedEntryIds,
        User $actor,
        ?string $academicYearLabel = null,
        ?string $sourceSchool = null,
        bool $isExternalTransfer = false,
    ): array {
        $this->authorizeRegistrar($actor);

        $selectedIds = array_values(array_unique(array_filter(array_map('intval', $selectedEntryIds), fn (int $id): bool => $id > 0)));

        $result = DB::transaction(function () use ($profile, $selectedIds, $actor, $academicYearLabel, $sourceSchool, $isExternalTransfer): array {
            $entries = CurriculumEntry::query()
                ->with('courseSpecification')
                ->where('curriculum_version_id', $profile->curriculum_version_id)
                ->get()
                ->keyBy('id');

            $activeCredits = PriorAcademicCredit::query()
                ->where('student_profile_id', $profile->id)
                ->where('state', PriorAcademicCredit::StateActive)
                ->lockForUpdate()
                ->get();

            $activePassingCredits = $activeCredits
                ->filter(fn (PriorAcademicCredit $credit): bool => $credit->isPassing());

            $activePassingByEntryId = $activePassingCredits
                ->filter(fn (PriorAcademicCredit $credit): bool => $credit->curriculum_entry_id !== null)
                ->groupBy('curriculum_entry_id');

            $revoked = 0;
            foreach ($activePassingByEntryId as $entryId => $group) {
                if (! in_array((int) $entryId, $selectedIds, true)) {
                    foreach ($group as $credit) {
                        $credit->forceFill([
                            'state' => PriorAcademicCredit::StateRevoked,
                            'revoked_by' => $actor->id,
                            'revoked_at' => now(),
                        ])->save();
                        $revoked++;
                    }
                }
            }

            $added = 0;
            $cleanSchool = filled($sourceSchool) ? trim((string) $sourceSchool) : null;

            foreach ($selectedIds as $entryId) {
                if ($activePassingByEntryId->has($entryId)) {
                    continue;
                }

                $entry = $entries->get($entryId);
                if (! $entry instanceof CurriculumEntry || $entry->courseSpecification === null) {
                    continue;
                }

                if ($entry->courseSpecification->state === CourseSpecification::StateDraft) {
                    continue;
                }

                $alreadyPassingBySpec = $activePassingCredits->contains(
                    fn (PriorAcademicCredit $credit): bool => (int) $credit->course_specification_id === (int) $entry->course_specification_id
                        && $credit->state === PriorAcademicCredit::StateActive,
                );
                if ($alreadyPassingBySpec) {
                    continue;
                }

                $this->assertNoActiveEnrollmentCollision($profile, $entry->courseSpecification, 'selected_entry_ids', lock: true);

                $entryYear = $this->parseYearLevel($entry->year_level);

                PriorAcademicCredit::query()->create([
                    'student_profile_id' => $profile->id,
                    'course_specification_id' => (int) $entry->course_specification_id,
                    'curriculum_entry_id' => (int) $entry->id,
                    'term_id' => null,
                    'academic_year_label' => $this->resolveAcademicYearLabelForEntry($profile, $entryYear, $academicYearLabel),
                    'term_label' => filled($entry->term_label) ? (string) $entry->term_label : $this->termLabelFromType($entry->term_type),
                    'year_level' => $entryYear,
                    'units' => round((float) $entry->courseSpecification->credit_units, 2),
                    'final_grade' => $isExternalTransfer ? 'TC' : 'CREDIT',
                    'result_status' => PriorAcademicCredit::ResultCredited,
                    'source_school' => $cleanSchool,
                    'is_external_transfer' => $isExternalTransfer,
                    'state' => PriorAcademicCredit::StateActive,
                    'recorded_by' => $actor->id,
                    'recorded_at' => now(),
                ]);
                $added++;
            }

            if ($added > 0 || $revoked > 0) {
                activity('academic_records')
                    ->performedOn($profile)
                    ->causedBy($actor)
                    ->event('prior_academic_credits_updated')
                    ->withProperties([
                        'student_number' => $profile->student_number,
                        'added' => $added,
                        'revoked' => $revoked,
                    ])
                    ->log("Updated prior academic credits (+{$added}, -{$revoked})");
            }

            return ['added' => $added, 'revoked' => $revoked];
        }, attempts: 3);

        if ($result['added'] > 0 || $result['revoked'] > 0) {
            $this->syncDownstreamProjections($profile, $actor, 'Prior academic credits updated.');
        }

        return $result;
    }

    /**
     * Record standalone prior exceptions (when completed-through quick-credit is not used).
     *
     * @param  list<array<string, mixed>>  $exceptions
     * @return array{created: int, skipped_duplicates: int}
     */
    public function applyCurriculumExceptions(
        StudentProfile $profile,
        array $exceptions,
        User $actor,
        ?string $academicYearLabel = null,
        ?string $sourceSchool = null,
    ): array {
        $this->authorizeRegistrar($actor);

        $normalized = self::normalizeExceptionItems($exceptions);
        if ($normalized === [] || $profile->curriculum_version_id === null) {
            return ['created' => 0, 'skipped_duplicates' => 0];
        }

        $resolved = self::resolveCurriculumExceptions((int) $profile->curriculum_version_id, $normalized);

        $result = DB::transaction(function () use ($profile, $resolved, $actor, $academicYearLabel, $sourceSchool): array {
            $activeCredits = PriorAcademicCredit::query()
                ->where('student_profile_id', $profile->id)
                ->where('state', PriorAcademicCredit::StateActive)
                ->lockForUpdate()
                ->get();

            $existingPeriodKeys = $activeCredits
                ->map(fn (PriorAcademicCredit $credit): string => $this->dedupeKey(
                    courseSpecId: (int) $credit->course_specification_id,
                    termId: $credit->term_id,
                    academicYearLabel: $credit->academic_year_label,
                    termLabel: $credit->term_label,
                    yearLevel: $credit->year_level,
                ))
                ->flip()
                ->all();

            $created = 0;
            $skipped = 0;
            $cleanSchool = filled($sourceSchool) ? trim((string) $sourceSchool) : null;

            foreach ($resolved as $exception) {
                if ($exception['status'] === 'not_taken') {
                    continue;
                }

                $entry = $exception['entry'];
                $spec = $entry->courseSpecification;
                if (! $spec instanceof CourseSpecification || $spec->state === CourseSpecification::StateDraft) {
                    continue;
                }

                if ($this->createExceptionCreditIfAbsent($profile, $entry, $spec, $exception, $academicYearLabel, $cleanSchool, $actor, $existingPeriodKeys)) {
                    $created++;
                } else {
                    $skipped++;
                }
            }

            return ['created' => $created, 'skipped_duplicates' => $skipped];
        }, attempts: 3);

        if ($result['created'] > 0) {
            $this->syncDownstreamProjections($profile, $actor, 'Prior curriculum exceptions recorded.');
        }

        return $result;
    }

    /**
     * Derive the Academic Year label for a curriculum entry using `Entry AY + (yearLevel - 1)`,
     * preserving distinct explicit overrides and falling back to `Prior Institutional Record` only
     * when neither an entry AY nor an explicit label is present.
     */
    public function resolveAcademicYearLabelForEntry(
        StudentProfile $profile,
        ?int $yearLevel,
        ?string $explicitAcademicYearLabel = null,
    ): string {
        $cleanExplicit = filled($explicitAcademicYearLabel) ? trim((string) $explicitAcademicYearLabel) : null;
        if ($cleanExplicit !== null && strcasecmp($cleanExplicit, 'Prior Institutional Record') === 0) {
            $cleanExplicit = null;
        }

        $profile->loadMissing(['entryAcademicYear', 'entryTerm.academicYear']);
        $entryAy = $profile->resolvedEntryAcademicYear();

        if ($entryAy instanceof AcademicYear) {
            $matrix = app(CohortGradeMatrixService::class);
            $effectiveYear = max(1, (int) ($yearLevel ?? 1));
            $derived = $matrix->deriveAcademicYearLabel($entryAy, $effectiveYear);
            $yearOneLabel = $matrix->deriveAcademicYearLabel($entryAy, 1);

            $matchesCohortDefault = $cleanExplicit !== null && (
                strcasecmp($cleanExplicit, trim((string) $entryAy->label)) === 0
                || (filled($yearOneLabel) && strcasecmp($cleanExplicit, (string) $yearOneLabel) === 0)
            );

            if (filled($derived) && ($cleanExplicit === null || ($effectiveYear > 1 && $matchesCohortDefault))) {
                return $derived;
            }
        }

        return $cleanExplicit ?? 'Prior Institutional Record';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveChecklistPassedOutcome(
        string $rawGrade,
        bool $isExternalTransfer,
        string $fieldKey,
    ): array {
        $clean = trim($rawGrade);
        $upper = strtoupper($clean);

        if ($clean === '' || in_array($upper, ['CREDIT', 'CREDITED', 'TC'], true)) {
            return [
                PriorAcademicCredit::ResultCredited,
                $isExternalTransfer ? 'TC' : ($upper === 'TC' ? 'TC' : 'CREDIT'),
            ];
        }

        if (is_numeric($clean)) {
            $numeric = (float) $clean;
            if ($numeric >= 1.00 && $numeric <= 4.00) {
                if ($isExternalTransfer) {
                    return [PriorAcademicCredit::ResultCredited, 'TC'];
                }

                return [PriorAcademicCredit::ResultPassed, number_format($numeric, 2, '.', '')];
            }
        }

        throw ValidationException::withMessages([
            $fieldKey => "Passing grade '{$clean}' must be between 1.00 and 4.00 (or leave blank for CREDIT / TC).",
        ]);
    }

    /**
     * @param  array<string, mixed>  $exception
     * @param  array<string, mixed>  $existingPeriodKeys
     */
    private function createExceptionCreditIfAbsent(
        StudentProfile $profile,
        CurriculumEntry $entry,
        CourseSpecification $spec,
        array $exception,
        ?string $defaultAy,
        ?string $defaultSchool,
        User $actor,
        array &$existingPeriodKeys,
    ): bool {
        $exYear = $exception['year_level'] ?? $this->parseYearLevel($entry->year_level);
        $rawExAy = filled($exception['academic_year_label'] ?? null)
            ? trim((string) $exception['academic_year_label'])
            : null;
        $exAy = ($rawExAy !== null && strcasecmp($rawExAy, 'Prior Institutional Record') !== 0)
            ? $rawExAy
            : $this->resolveAcademicYearLabelForEntry($profile, $exYear, $defaultAy);
        $exTerm = $exception['term_label'] ?? (filled($entry->term_label) ? (string) $entry->term_label : $this->termLabelFromType($entry->term_type));
        $exKey = $this->dedupeKey((int) $spec->id, null, $exAy, $exTerm, $exYear);

        if (isset($existingPeriodKeys[$exKey])) {
            return false;
        }

        [$exStatus, $exGrade] = $this->validateAndNormalizeOutcome(
            status: $exception['status'],
            finalGrade: $exception['final_grade'],
            isExternalTransfer: false,
            fieldPrefix: 'prior_exceptions',
        );

        $this->assertNoActiveEnrollmentCollision($profile, $spec, 'prior_exceptions', lock: true);

        PriorAcademicCredit::query()->create([
            'student_profile_id' => $profile->id,
            'course_specification_id' => (int) $spec->id,
            'curriculum_entry_id' => (int) $entry->id,
            'term_id' => null,
            'academic_year_label' => $exAy,
            'term_label' => $exTerm,
            'year_level' => $exYear,
            'units' => round((float) $spec->credit_units, 2),
            'final_grade' => $exGrade,
            'result_status' => $exStatus,
            'source_school' => $exception['source_school'] ?? $defaultSchool,
            'is_external_transfer' => false,
            'state' => PriorAcademicCredit::StateActive,
            'recorded_by' => $actor->id,
            'recorded_at' => now(),
        ]);

        $existingPeriodKeys[$exKey] = true;

        return true;
    }

    private function authorizeRegistrar(User $actor): void
    {
        if (! $actor->hasRole(User::StaffRoleRegistrar)) {
            throw new AuthorizationException('Only an authorized Registrar may record prior academic credits.');
        }
    }

    private function assertAllowedSpecification(CourseSpecification $spec, string $field): void
    {
        if ($spec->state === CourseSpecification::StateDraft) {
            throw ValidationException::withMessages([
                $field => 'Draft course specifications cannot be used for prior academic credits. Use an Active or Retired course specification.',
            ]);
        }
    }

    /**
     * Find active open-term or unreleased-roster CourseEnrollment collisions indexed by `[student_profile_id][course_specification_id]`.
     *
     * @param  list<int>  $studentProfileIds
     * @param  list<int>  $courseSpecificationIds
     * @return array<int, array<int, array{
     *     course_enrollment_id: int,
     *     course_specification_id: int,
     *     course_id: int|null,
     *     course_code: string,
     *     term_label: string,
     *     is_closed_term_unreleased_row: bool
     * }>>
     */
    public function activeEnrollmentCollisionsByProfileAndCourse(
        array $studentProfileIds,
        array $courseSpecificationIds = [],
        bool $lock = false,
    ): array {
        $profileIds = array_values(array_unique(array_filter(array_map('intval', $studentProfileIds), fn (int $id): bool => $id > 0)));
        $specIds = array_values(array_unique(array_filter(array_map('intval', $courseSpecificationIds), fn (int $id): bool => $id > 0)));

        if ($profileIds === [] || $specIds === []) {
            return [];
        }

        $targetSpecs = CourseSpecification::query()
            ->with('course:id,code')
            ->whereIn('id', $specIds)
            ->get(['id', 'course_id']);

        if ($targetSpecs->isEmpty()) {
            return [];
        }

        $courseIds = $targetSpecs
            ->pluck('course_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $enrollments = $this->activeCourseEnrollmentCollisionsQuery($profileIds, $specIds, $courseIds)
            ->with([
                'enrollment:id,student_profile_id,term_id',
                'enrollment.term.academicYear:id,label',
                'termOffering:id,term_id,curriculum_entry_id',
                'termOffering.term.academicYear:id,label',
                'termOffering.curriculumEntry:id,course_specification_id',
                'termOffering.curriculumEntry.courseSpecification:id,course_id',
                'termOffering.curriculumEntry.courseSpecification.course:id,code',
            ])
            ->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())
            ->orderByDesc('id')
            ->get();

        if ($enrollments->isEmpty()) {
            return [];
        }

        $collisions = [];

        foreach ($enrollments as $courseEnrollment) {
            $sid = (int) ($courseEnrollment->enrollment?->student_profile_id ?? 0);
            if ($sid <= 0) {
                continue;
            }

            $matchedSpec = $courseEnrollment->termOffering?->curriculumEntry?->courseSpecification;
            $ceSpecId = (int) ($matchedSpec?->id ?? 0);
            $ceCourseId = $matchedSpec?->course_id !== null ? (int) $matchedSpec->course_id : null;
            $term = $courseEnrollment->termOffering?->term ?? $courseEnrollment->enrollment?->term;
            $termLabel = trim((string) ($term?->label ?? 'current term'));
            $ayLabel = trim((string) ($term?->academicYear?->label ?? ''));
            $termDescription = $ayLabel !== '' ? "{$termLabel} ({$ayLabel})" : $termLabel;
            $isClosedTerm = $term instanceof Term && $term->state === Term::StateClosed;

            foreach ($targetSpecs as $targetSpec) {
                $targetSpecId = (int) $targetSpec->id;
                $targetCourseId = $targetSpec->course_id !== null ? (int) $targetSpec->course_id : null;

                $matchesSpec = $ceSpecId > 0 && $targetSpecId === $ceSpecId;
                $matchesCourse = $ceCourseId !== null && $targetCourseId !== null && $ceCourseId === $targetCourseId;

                if (! $matchesSpec && ! $matchesCourse) {
                    continue;
                }

                if (isset($collisions[$sid][$targetSpecId])) {
                    continue;
                }

                $courseCode = (string) ($matchedSpec?->course?->code ?? $targetSpec->course?->code ?? 'this course');

                $collisions[$sid][$targetSpecId] = [
                    'course_enrollment_id' => (int) $courseEnrollment->id,
                    'course_specification_id' => $ceSpecId > 0 ? $ceSpecId : $targetSpecId,
                    'course_id' => $ceCourseId ?? $targetCourseId,
                    'course_code' => $courseCode,
                    'term_label' => $termDescription,
                    'is_closed_term_unreleased_row' => $isClosedTerm,
                ];
            }
        }

        return $collisions;
    }

    /**
     * Format a plain-language error explaining why a prior-credit import collides with an active enrollment.
     *
     * @param  array{
     *     course_code?: string,
     *     term_label?: string,
     *     is_closed_term_unreleased_row?: bool
     * }  $collision
     */
    public function formatActiveEnrollmentCollisionMessage(
        StudentProfile $profile,
        string $courseCode,
        array $collision,
    ): string {
        $studentLabel = filled($profile->student_number)
            ? "Student {$profile->student_number}"
            : 'This student';
        $resolvedCode = trim($courseCode) !== '' ? trim($courseCode) : (string) ($collision['course_code'] ?? 'this course');
        $termLabel = trim((string) ($collision['term_label'] ?? 'the current term'));

        if (! empty($collision['is_closed_term_unreleased_row'])) {
            return "{$studentLabel} still has an unreleased grade sheet entry for {$resolvedCode} ({$termLabel}). Grade or release it through the class grade sheet instead of prior-credit import.";
        }

        return "{$studentLabel} is currently enrolled in {$resolvedCode} for {$termLabel} (active term). Grade this subject through the class grade sheet instead of prior-credit import.";
    }

    private function assertNoActiveEnrollmentCollision(
        StudentProfile $profile,
        CourseSpecification $spec,
        string $field,
        bool $lock = false,
    ): void {
        $spec->loadMissing('course:id,code');
        $collisions = $this->activeEnrollmentCollisionsByProfileAndCourse(
            studentProfileIds: [(int) $profile->id],
            courseSpecificationIds: [(int) $spec->id],
            lock: $lock,
        );

        $collision = $collisions[(int) $profile->id][(int) $spec->id] ?? null;
        if ($collision === null) {
            return;
        }

        throw ValidationException::withMessages([
            $field => $this->formatActiveEnrollmentCollisionMessage(
                profile: $profile,
                courseCode: (string) ($spec->course?->code ?? $collision['course_code']),
                collision: $collision,
            ),
        ]);
    }

    /**
     * @param  list<int>  $studentProfileIds
     * @param  list<int>  $courseSpecificationIds
     * @param  list<int>  $courseIds
     * @return Builder<CourseEnrollment>
     */
    private function activeCourseEnrollmentCollisionsQuery(
        array $studentProfileIds,
        array $courseSpecificationIds,
        array $courseIds,
    ): Builder {
        return CourseEnrollment::query()
            ->where('status', CourseEnrollment::StatusActive)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('course_enrollments as successor')
                    ->whereColumn('successor.supersedes_course_enrollment_id', 'course_enrollments.id');
            })
            ->whereHas('enrollment', function (Builder $enrollmentQuery) use ($studentProfileIds): void {
                $enrollmentQuery
                    ->whereIn('student_profile_id', $studentProfileIds)
                    ->whereNotIn('canonical_outcome', Enrollment::reopenableOutcomes())
                    ->whereNull('dropped_at')
                    ->whereNull('withdrawn_at');
            })
            ->whereHas('termOffering.curriculumEntry.courseSpecification', function (Builder $specQuery) use ($courseSpecificationIds, $courseIds): void {
                $specQuery->where(function (Builder $courseMatch) use ($courseSpecificationIds, $courseIds): void {
                    $courseMatch->whereIn('id', $courseSpecificationIds);
                    if ($courseIds !== []) {
                        $courseMatch->orWhereIn('course_id', $courseIds);
                    }
                });
            })
            ->where(function (Builder $activeScope): void {
                $activeScope
                    ->whereHas('termOffering.term', fn (Builder $termQuery): Builder => $termQuery
                        ->where('state', '!=', Term::StateClosed))
                    ->orWhere(function (Builder $fallbackTermScope): void {
                        $fallbackTermScope
                            ->whereDoesntHave('termOffering.term')
                            ->whereHas('enrollment.term', fn (Builder $termQuery): Builder => $termQuery
                                ->where('state', '!=', Term::StateClosed));
                    })
                    ->orWhereHas('gradeRosterRow', fn (Builder $rowQuery): Builder => $rowQuery
                        ->where('is_current_membership', true)
                        ->whereNull('released_at')
                        ->whereDoesntHave('outcomeEvents', fn (Builder $eventQuery): Builder => $eventQuery
                            ->whereNotNull('released_at')));
            });
    }

    /**
     * Validate and normalize a (result_status, final_grade) pair, rejecting contradictory combinations.
     *
     * @return array{0: string, 1: string}
     */
    private function validateAndNormalizeOutcome(
        ?string $status,
        ?string $finalGrade,
        bool $isExternalTransfer = false,
        string $fieldPrefix = '',
    ): array {
        $gradeField = $fieldPrefix !== '' ? "{$fieldPrefix}.final_grade" : 'final_grade';
        $statusField = $fieldPrefix !== '' ? "{$fieldPrefix}.result_status" : 'result_status';

        $rawStatus = strtolower(trim((string) ($status ?? '')));
        $rawGrade = trim((string) ($finalGrade ?? ''));
        $upperGrade = strtoupper($rawGrade);

        if ($rawStatus !== '' && ! in_array($rawStatus, PriorAcademicCredit::resultStatuses(), true)) {
            throw ValidationException::withMessages([
                $statusField => "Unsupported prior credit status '{$status}'.",
            ]);
        }

        $isNumericGrade = $rawGrade !== '' && is_numeric($rawGrade);
        if ($isNumericGrade) {
            $numericValue = (float) $rawGrade;
            if ($numericValue < 1.00 || $numericValue > 5.00) {
                throw ValidationException::withMessages([
                    $gradeField => 'Numeric grades must be within the institutional 1.00 to 5.00 scale.',
                ]);
            }
        } elseif ($rawGrade !== '' && ! in_array($upperGrade, ['CREDIT', 'CREDITED', 'TC', 'INC', 'DRP', 'W', 'DROPPED'], true)) {
            throw ValidationException::withMessages([
                $gradeField => "Unsupported prior grade code '{$rawGrade}'.",
            ]);
        }

        $normalizedStatus = $rawStatus !== ''
            ? $rawStatus
            : $this->inferResultStatusFromGrade($rawGrade, $isExternalTransfer);

        // Enforce strict consistency between status and grade when both are supplied.
        if ($rawGrade !== '') {
            if ($normalizedStatus === PriorAcademicCredit::ResultPassed) {
                if (($isNumericGrade && (float) $rawGrade > 4.00)
                    || in_array($upperGrade, ['INC', 'DRP', 'W', 'DROPPED'], true)) {
                    throw ValidationException::withMessages([
                        $gradeField => "Grade '{$rawGrade}' contradicts a 'passed' result status.",
                    ]);
                }
            } elseif ($normalizedStatus === PriorAcademicCredit::ResultCredited) {
                if (($isNumericGrade && (float) $rawGrade > 4.00)
                    || in_array($upperGrade, ['INC', 'DRP', 'W', 'DROPPED'], true)) {
                    throw ValidationException::withMessages([
                        $gradeField => "Grade '{$rawGrade}' contradicts a 'credited' result status.",
                    ]);
                }
            } elseif ($normalizedStatus === PriorAcademicCredit::ResultFailed) {
                if (($isNumericGrade && (float) $rawGrade <= 4.00)
                    || in_array($upperGrade, ['CREDIT', 'CREDITED', 'TC', 'INC', 'DRP', 'W', 'DROPPED'], true)) {
                    throw ValidationException::withMessages([
                        $gradeField => "Grade '{$rawGrade}' contradicts a 'failed' result status.",
                    ]);
                }
            } elseif ($normalizedStatus === PriorAcademicCredit::ResultInc) {
                if ($upperGrade !== 'INC') {
                    throw ValidationException::withMessages([
                        $gradeField => "Grade '{$rawGrade}' contradicts an 'inc' result status.",
                    ]);
                }
            } elseif ($normalizedStatus === PriorAcademicCredit::ResultDropped) {
                if (! in_array($upperGrade, ['DRP', 'W', 'DROPPED'], true)) {
                    throw ValidationException::withMessages([
                        $gradeField => "Grade '{$rawGrade}' contradicts a 'dropped' result status.",
                    ]);
                }
            }
        }

        $normalizedGrade = $this->normalizeFinalGrade($rawGrade, $normalizedStatus, $isExternalTransfer);

        return [$normalizedStatus, $normalizedGrade];
    }

    private function inferResultStatusFromGrade(string $rawGrade, bool $isExternalTransfer): string
    {
        $upper = strtoupper(trim($rawGrade));
        if ($upper === '') {
            return PriorAcademicCredit::ResultCredited;
        }
        if (in_array($upper, ['CREDIT', 'TC', 'CREDITED'], true)) {
            return PriorAcademicCredit::ResultCredited;
        }
        if ($upper === 'INC') {
            return PriorAcademicCredit::ResultInc;
        }
        if (in_array($upper, ['DRP', 'W', 'DROPPED'], true)) {
            return PriorAcademicCredit::ResultDropped;
        }
        if (is_numeric($upper)) {
            return (float) $upper <= 4.00
                ? ($isExternalTransfer ? PriorAcademicCredit::ResultCredited : PriorAcademicCredit::ResultPassed)
                : PriorAcademicCredit::ResultFailed;
        }

        return PriorAcademicCredit::ResultPassed;
    }

    private function normalizeFinalGrade(string $clean, string $resultStatus, bool $isExternalTransfer): string
    {
        if ($clean === '') {
            return match ($resultStatus) {
                PriorAcademicCredit::ResultCredited => $isExternalTransfer ? 'TC' : 'CREDIT',
                PriorAcademicCredit::ResultInc => 'INC',
                PriorAcademicCredit::ResultDropped => 'DRP',
                PriorAcademicCredit::ResultFailed => '5.00',
                default => $isExternalTransfer ? 'TC' : 'CREDIT',
            };
        }

        $upper = strtoupper($clean);
        if ($upper === 'CREDITED') {
            return $isExternalTransfer ? 'TC' : 'CREDIT';
        }
        if ($upper === 'DROPPED') {
            return 'DRP';
        }
        if (in_array($upper, ['CREDIT', 'TC', 'INC', 'DRP', 'W'], true)) {
            return $upper;
        }

        if (is_numeric($clean)) {
            return number_format((float) $clean, 2, '.', '');
        }

        return $clean;
    }

    private function syncDownstreamProjections(StudentProfile $profile, User $actor, string $reason): void
    {
        Cache::forget(IrregularStudentReasons::ReviewCountCacheKey);

        $profile->loadMissing('user');
        $cause = $profile->user?->email_verified_at !== null ? 'source-change' : 'prior-credit-change';

        $this->completionReadiness->persist($profile, $actor, $cause);
        $this->supersedeTranscripts->execute($profile, $actor, null, $reason);
    }

    private function dedupeKey(
        int $courseSpecId,
        ?int $termId,
        ?string $academicYearLabel,
        ?string $termLabel,
        ?int $yearLevel = null,
    ): string {
        if ($termId !== null) {
            return $courseSpecId.'|term:'.$termId;
        }

        $ay = strtolower(trim((string) ($academicYearLabel ?? '')));
        if ($ay === '') {
            $ay = 'prior institutional record';
        }

        $term = strtolower(trim((string) ($termLabel ?? '')));
        if ($term === '') {
            $term = 'prior term';
        }

        return $courseSpecId.'|prior:'.$ay.'|'.$term.'|'.($yearLevel ?? 0);
    }

    private function termTypeOrder(?string $termType): ?int
    {
        return match ($termType) {
            Term::TypeFirstSemester => 1,
            Term::TypeSecondSemester => 2,
            Term::TypeSpecialTerm => 3,
            default => null,
        };
    }

    private function parseYearLevel(mixed $yearLevel): ?int
    {
        $parsed = CurriculumEntry::parseYearLevelNumber($yearLevel);

        return $parsed > 0 ? $parsed : null;
    }

    private function termLabelFromType(?string $termType): string
    {
        return match ($termType) {
            Term::TypeFirstSemester => 'First Semester',
            Term::TypeSecondSemester => 'Second Semester',
            Term::TypeSpecialTerm => 'Summer',
            default => 'Prior Term',
        };
    }
}
