<?php

namespace App\Actions\Scheduling;

use App\Models\CandidateScheduleRow;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleGenerationRun;
use App\Models\Section;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SchedulePublishService
{
    /** @var list<string> */
    private const QualityHierarchy = [
        'cohort_mode_switches',
        'cohort_idle_time',
        'faculty_load_imbalance',
        'faculty_idle_time',
        'room_seat_waste',
        'stable_earlier_placement',
    ];

    public function __construct(
        private readonly ScheduleAssignmentRevalidationService $revalidator,
        private readonly SchedulePublicationImpactService $impactService,
        private readonly ScheduleReleaseNotificationService $releaseNotifications,
        private readonly PublishTimetableVersion $publishTimetableVersion,
    ) {}

    public function publish(
        ScheduleGenerationRun $run,
        User $publisher,
        ?string $note = null,
        ?string $authorityReference = null,
    ): ScheduleGenerationRun {
        Gate::forUser($publisher)->authorize('publish', $run);
        $note = $this->normalizedNote($note);
        $authorityReference = $this->normalizedNote($authorityReference);

        $outcome = DB::transaction(function () use ($run, $publisher, $note, $authorityReference): array {
            $lockedTerm = Term::query()
                ->whereKey($run->term_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTerm->state === Term::StateClosed) {
                throw ValidationException::withMessages([
                    'term_id' => 'This term is closed and cannot publish a timetable.',
                    'state' => 'This term is closed and cannot publish a timetable.',
                ]);
            }

            $termRunIds = ScheduleGenerationRun::query()
                ->where('term_id', $run->term_id)
                ->orderBy('id')
                ->pluck('id');

            $termRuns = $termRunIds->isEmpty()
                ? collect()
                : ScheduleGenerationRun::query()
                    ->whereKey($termRunIds)
                    ->lockForUpdate()
                    ->get();

            $lockedRun = $termRuns->firstWhere('id', $run->getKey());

            if (! $lockedRun instanceof ScheduleGenerationRun) {
                abort(404);
            }

            Gate::forUser($publisher)->authorize('publish', $lockedRun);

            $candidateRows = CandidateScheduleRow::query()
                ->where('schedule_run_id', $lockedRun->id)
                ->with([
                    'schedulingDemand.sectionDeliveryGroup',
                    'schedulingDemand.termOffering',
                    'room',
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $this->assertPublishable($lockedRun, $candidateRows);

            $validation = $this->revalidator->validateCandidateSet(
                $lockedRun,
                $candidateRows
                    ->map(fn (CandidateScheduleRow $row): array => $this->candidatePayload($row))
                    ->values()
                    ->all(),
            );
            $this->storeCurrentRevalidation($lockedRun, $validation, $publisher);

            if (! $validation->passes()) {
                return [
                    'run' => $lockedRun->fresh(),
                    'validation' => $validation,
                ];
            }

            $reasonRequirement = $this->publicationReasonRequirement($lockedRun, $candidateRows);
            $this->assertPublicationReason($note, $reasonRequirement);

            $currentPublishedRun = $termRuns->first(
                fn (ScheduleGenerationRun $termRun): bool => $termRun->status === ScheduleGenerationRun::StatusPublished
                    && ! $termRun->is($lockedRun),
            );
            $impact = $this->impactService->lockForPublication(
                $currentPublishedRun instanceof ScheduleGenerationRun ? $currentPublishedRun : null,
                $candidateRows,
            );

            if ($impact->blocksFullReplacement()) {
                throw ValidationException::withMessages([
                    'publication_impact' => sprintf(
                        'Full replacement is blocked because the current published schedule has %d active student %s. Use the controlled live-revision workflow instead.',
                        $impact->activeOfficialRegistrations(),
                        $impact->activeOfficialRegistrations() === 1 ? 'official registration' : 'official registrations',
                    ),
                ]);
            }

            $timestamp = CarbonImmutable::now(config('app.timezone'));
            $publicationVersion = ((int) ($termRuns->max('publication_version') ?? 0)) + 1;

            $supersededRunIds = ScheduleGenerationRun::query()
                ->where('term_id', $lockedRun->term_id)
                ->where('status', ScheduleGenerationRun::StatusPublished)
                ->whereKeyNot($lockedRun->getKey())
                ->pluck('id');

            if ($supersededRunIds->isNotEmpty()) {
                ScheduleGenerationRun::query()
                    ->whereKey($supersededRunIds)
                    ->update([
                        'status' => ScheduleGenerationRun::StatusSuperseded,
                        'updated_at' => $timestamp,
                    ]);

                SectionMeeting::query()
                    ->whereIn('schedule_run_id', $supersededRunIds)
                    ->where('state', SectionMeeting::StateActive)
                    ->update([
                        'state' => SectionMeeting::StateSuperseded,
                        'updated_at' => $timestamp,
                    ]);
            }

            $timetableVersion = $this->publishTimetableVersion->createLocked(
                run: $lockedRun,
                publisher: $publisher,
                candidateRows: $candidateRows,
                authorityReference: $authorityReference,
                reason: $note,
                sourceVersions: [
                    'contract_version' => $lockedRun->contract_version,
                    'solver_version' => $lockedRun->solver_version,
                    'model_version' => $lockedRun->model_version,
                    'input_hash' => $lockedRun->input_hash,
                ],
                impactSummary: $impact->toArray(),
            );

            foreach ($candidateRows as $candidateRow) {
                SectionMeeting::query()->create([
                    'schedule_run_id' => $lockedRun->id,
                    'published_timetable_version_id' => $timetableVersion->id,
                    'scheduling_demand_id' => $candidateRow->scheduling_demand_id,
                    'meeting_sequence' => $candidateRow->meeting_sequence,
                    'faculty_user_id' => $candidateRow->faculty_user_id,
                    'room_id' => $candidateRow->room_id,
                    'day_of_week' => $candidateRow->day_of_week,
                    'starts_at' => $candidateRow->starts_at,
                    'ends_at' => $candidateRow->ends_at,
                    'modality' => $this->impactService->modalityFor($candidateRow),
                    'state' => SectionMeeting::StateActive,
                    'published_at' => $timestamp,
                ]);
            }

            $this->activatePublishedSources($candidateRows);
            $this->designateMissingTeachingAssignments($candidateRows, $timetableVersion, $publisher, $timestamp);

            $lockedRun->forceFill([
                'status' => ScheduleGenerationRun::StatusPublished,
                'published_by' => $publisher->id,
                'published_at' => $timestamp,
                'publication_version' => $publicationVersion,
                'publication_note' => $note,
            ])->save();

            $this->recordActivity(
                $lockedRun,
                $publisher,
                $timestamp,
                $publicationVersion,
                $candidateRows->count(),
                $note,
                $this->isQualityLoweringSuccessor($lockedRun),
                $reasonRequirement,
                $impact,
            );

            return [
                'run' => $lockedRun->fresh(['candidateRows', 'sectionMeetings']),
                'validation' => $validation,
            ];
        }, attempts: 5);

        if (! $outcome['validation']->passes()) {
            $first = $outcome['validation']->blockingFindings()[0] ?? null;

            throw ValidationException::withMessages([
                'candidate_schedule_rows' => is_array($first)
                    ? (string) $first['message']
                    : 'The candidate schedule failed current hard-constraint validation.',
            ]);
        }

        $publishedRun = $outcome['run'];
        $this->releaseNotifications->recordPublishedRun($publishedRun);

        return $publishedRun;
    }

    /**
     * Designates the primary published Faculty member as the Section's teaching authority
     * when the Section has no active designated assignment yet.
     *
     * @param  Collection<int, CandidateScheduleRow>  $candidateRows
     */
    private function designateMissingTeachingAssignments(
        Collection $candidateRows,
        PublishedTimetableVersion $timetableVersion,
        User $publisher,
        CarbonImmutable $timestamp,
    ): void {
        $facultyBySection = [];

        foreach ($candidateRows->sortBy(['scheduling_demand_id', 'meeting_sequence']) as $row) {
            $sectionId = (int) ($row->schedulingDemand?->sectionDeliveryGroup?->section_id ?? 0);
            $facultyId = (int) $row->faculty_user_id;

            if ($sectionId === 0 || $facultyId === 0) {
                continue;
            }

            $facultyBySection[$sectionId][$facultyId] = ($facultyBySection[$sectionId][$facultyId] ?? 0) + 1;
        }

        if ($facultyBySection === []) {
            return;
        }

        $designatedSectionIds = ClassOfferingTeachingAssignment::query()
            ->whereIn('section_id', array_keys($facultyBySection))
            ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
            ->where('state', ClassOfferingTeachingAssignment::StateActive)
            ->pluck('section_id')
            ->map(fn (mixed $sectionId): int => (int) $sectionId)
            ->all();
        $authorityReference = filled($timetableVersion->authority_reference)
            ? (string) $timetableVersion->authority_reference
            : 'TIMETABLE-V'.$timetableVersion->version;

        foreach (Section::query()->whereIn('id', array_keys($facultyBySection))->orderBy('id')->get() as $section) {
            if (in_array((int) $section->id, $designatedSectionIds, true)) {
                continue;
            }

            $facultyCounts = $facultyBySection[(int) $section->id];
            arsort($facultyCounts);

            ClassOfferingTeachingAssignment::query()->create([
                'term_offering_id' => $section->term_offering_id,
                'section_id' => $section->id,
                'faculty_user_id' => array_key_first($facultyCounts),
                'role' => ClassOfferingTeachingAssignment::RoleDesignated,
                'state' => ClassOfferingTeachingAssignment::StateActive,
                'authority_reference' => $authorityReference,
                'assigned_by' => $publisher->id,
                'effective_at' => $timestamp,
            ]);
        }
    }

    /**
     * @param  Collection<int, CandidateScheduleRow>|null  $candidateRows
     */
    public function publicationReasonRequirement(
        ScheduleGenerationRun $run,
        ?Collection $candidateRows = null,
    ): ?string {
        $reasons = [];
        if ($run->contract_version === ScheduleGenerationRun::ContractVersion) {
            $solverStatus = mb_strtolower((string) data_get($this->diagnostics($run), 'solver_result.solver_status', ''));

            if ($solverStatus === 'feasible') {
                $reasons[] = 'The solver found a complete Feasible candidate but did not prove optimality.';
            }

            if ($this->isQualityLoweringSuccessor($run)) {
                $reasons[] = 'This candidate lowers the first differing measure in the fixed quality hierarchy.';
            }

            if (is_array(data_get($run->input_snapshot, 'candidate_adjustment'))) {
                $reasons[] = 'This locally corrected successor passed hard validation but was not re-optimized for equal-or-better timetable quality.';
            }
        }

        $candidateRows ??= $run->candidateRows()->get();

        if ($candidateRows->contains(fn (CandidateScheduleRow $row): bool => $row->hasWarnings())) {
            $reasons[] = 'The candidate contains advisory warnings that require an attributable decision.';
        }

        return $reasons === [] ? null : implode(' ', $reasons);
    }

    /**
     * @param  Collection<int, CandidateScheduleRow>  $candidateRows
     */
    private function activatePublishedSources(Collection $candidateRows): void
    {
        $termOfferingIds = $candidateRows
            ->pluck('schedulingDemand.term_offering_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $sectionIds = $candidateRows
            ->pluck('schedulingDemand.sectionDeliveryGroup.section_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        TermOffering::query()
            ->whereKey($termOfferingIds)
            ->where('state', TermOffering::StatePendingScheduling)
            ->update(['state' => TermOffering::StateScheduled]);

        Section::query()
            ->whereKey($sectionIds)
            ->where('state', Section::StatePlanned)
            ->update(['state' => Section::StateOpen]);
    }

    /**
     * @param  Collection<int, CandidateScheduleRow>  $candidateRows
     */
    private function assertPublishable(ScheduleGenerationRun $run, Collection $candidateRows): void
    {
        if (! in_array($run->status, ScheduleGenerationRun::publishableStatuses(), true)) {
            throw ValidationException::withMessages([
                'status' => 'Only an under-review schedule run can be published.',
            ]);
        }

        if ($run->contract_version === ScheduleGenerationRun::ContractVersion
            && $run->candidate_state !== 'Accepted') {
            throw ValidationException::withMessages([
                'candidate_state' => 'The Registrar must explicitly accept this immutable candidate before publication.',
            ]);
        }

        if ($candidateRows->isEmpty()) {
            throw ValidationException::withMessages([
                'candidate_schedule_rows' => 'A schedule run must contain reviewed candidate rows before publication.',
            ]);
        }

        $blockingCandidate = $candidateRows->first(
            fn (CandidateScheduleRow $candidateRow): bool => ! $candidateRow->isCommittable(),
        );

        if ($blockingCandidate instanceof CandidateScheduleRow) {
            throw ValidationException::withMessages([
                'candidate_schedule_rows' => 'Resolve all candidate conflicts, blocking violations, and invalid assignment fields before publication.',
            ]);
        }
    }

    private function assertPublicationReason(
        ?string $note,
        ?string $reasonRequirement,
    ): void {
        if ($reasonRequirement !== null && $note === null) {
            throw ValidationException::withMessages([
                'publication_note' => 'A publication reason is required. '.$reasonRequirement,
            ]);
        }
    }

    private function isQualityLoweringSuccessor(ScheduleGenerationRun $run): bool
    {
        $current = $this->qualityValues($run);
        $source = $this->qualitySource($run);

        if ($current === [] || ! $source instanceof ScheduleGenerationRun) {
            return false;
        }

        $prior = $this->qualityValues($source);

        foreach (self::QualityHierarchy as $measure) {
            if (! is_numeric($current[$measure] ?? null) || ! is_numeric($prior[$measure] ?? null)) {
                return false;
            }

            $comparison = (float) $current[$measure] <=> (float) $prior[$measure];

            if ($comparison !== 0) {
                return $comparison > 0;
            }
        }

        return false;
    }

    private function qualitySource(ScheduleGenerationRun $run): ?ScheduleGenerationRun
    {
        $sourceRunId = data_get($run->input_snapshot, 'operation.source_candidate.run_id')
            ?? data_get($run->input_snapshot, 'candidate_adjustment.source_run_id');

        if (is_numeric($sourceRunId)) {
            return ScheduleGenerationRun::query()
                ->whereKey((int) $sourceRunId)
                ->where('term_id', $run->term_id)
                ->first();
        }

        return ScheduleGenerationRun::query()
            ->where('term_id', $run->term_id)
            ->where('status', ScheduleGenerationRun::StatusPublished)
            ->whereKeyNot($run->id)
            ->first();
    }

    /** @return array<string, mixed> */
    private function qualityValues(ScheduleGenerationRun $run): array
    {
        $stored = $run->getAttribute('quality_measures');
        $values = is_array($stored) ? $stored : data_get($this->diagnostics($run), 'solver_result.objective_details.values', []);

        return is_array($values) ? $values : [];
    }

    /** @return array<string, mixed> */
    private function diagnostics(ScheduleGenerationRun $run): array
    {
        $diagnostics = $run->getAttribute('diagnostics');

        return is_array($diagnostics) ? $diagnostics : [];
    }

    private function normalizedNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $note = Str::of($note)->trim()->toString();

        if (Str::length($note) > 2000) {
            throw ValidationException::withMessages([
                'publication_note' => 'The publication note may not be greater than 2,000 characters.',
            ]);
        }

        return $note === '' ? null : $note;
    }

    /**
     * @return array<string, mixed>
     */
    private function candidatePayload(CandidateScheduleRow $row): array
    {
        $scores = $row->getAttribute('scores');
        $warnings = $row->getAttribute('warnings');
        $violations = $row->getAttribute('violations');

        return [
            'scheduling_demand_id' => (int) $row->scheduling_demand_id,
            'meeting_sequence' => (int) $row->meeting_sequence,
            'faculty_user_id' => (int) $row->faculty_user_id,
            'room_id' => $row->room_id !== null ? (int) $row->room_id : null,
            'day_of_week' => (int) $row->day_of_week,
            'starts_at' => (string) $row->starts_at,
            'ends_at' => (string) $row->ends_at,
            'time_block_key' => $row->time_block_key,
            'status' => $row->status,
            'scores' => is_array($scores) ? $scores : [],
            'warnings' => is_array($warnings) ? $warnings : [],
            'violations' => is_array($violations) ? $violations : [],
        ];
    }

    private function storeCurrentRevalidation(
        ScheduleGenerationRun $run,
        ScheduleValidationResult $validation,
        User $publisher,
    ): void {
        $currentDiagnostics = $run->getAttribute('diagnostics');
        $diagnostics = is_array($currentDiagnostics) ? $currentDiagnostics : [];
        $diagnostics['current_revalidation'] = [
            'context' => 'publication',
            'status' => $validation->passes() ? 'accepted' : 'blocked',
            'validated_at' => now()->toIso8601String(),
            'actor_id' => (int) $publisher->id,
            'summary' => $validation->summary(),
            'findings' => $validation->findings(),
        ];
        $run->forceFill(['diagnostics' => $diagnostics])->save();
    }

    private function recordActivity(
        ScheduleGenerationRun $run,
        User $publisher,
        CarbonImmutable $timestamp,
        int $publicationVersion,
        int $publishedMeetings,
        ?string $publicationNote,
        bool $isQualityLoweringSuccessor,
        ?string $reasonRequirement,
        SchedulePublicationImpact $impact,
    ): void {
        DB::table('activity_log')->insert([
            'log_name' => 'scheduling',
            'description' => 'Schedule generation run published.',
            'subject_type' => ScheduleGenerationRun::class,
            'subject_id' => $run->id,
            'event' => 'schedule_generation_run_published',
            'causer_type' => User::class,
            'causer_id' => $publisher->id,
            'properties' => json_encode([
                'term_id' => $run->term_id,
                'status_after' => ScheduleGenerationRun::StatusPublished,
                'publication_version' => $publicationVersion,
                'published_meetings' => $publishedMeetings,
                'publication_note' => $publicationNote,
                'accepted_lower_quality' => $isQualityLoweringSuccessor,
                'publication_reason_requirement' => $reasonRequirement,
                'impact' => $impact->toArray(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'created_at' => $timestamp->toDateTimeString(),
            'updated_at' => $timestamp->toDateTimeString(),
        ]);
    }
}
