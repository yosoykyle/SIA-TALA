<?php

namespace App\Actions\Scheduling;

use App\Models\CandidateScheduleRow;
use App\Models\ScheduleGenerationRun;
use App\Models\Term;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

final class ScheduleCloudResultIngestor
{
    public function __construct(
        private readonly ScheduleAssignmentValidationService $validator,
        private readonly ScheduleAssignmentRevalidationService $revalidator,
    ) {}

    /**
     * @param  array<string, mixed>  $solverResult
     * @return array<string, mixed>
     */
    public function ingest(ScheduleGenerationRun $run, array $solverResult): array
    {
        $result = DB::transaction(function () use ($run, $solverResult): array {
            Term::query()->lockForUpdate()->findOrFail($run->term_id);

            /** @var ScheduleGenerationRun $lockedRun */
            $lockedRun = ScheduleGenerationRun::query()
                ->lockForUpdate()
                ->findOrFail($run->id);

            if (filled($lockedRun->candidate_key)
                || $lockedRun->candidateRows()->exists()
                || in_array(data_get($lockedRun->diagnostics, 'solver_result.summary.status'), ['accepted', 'blocked'], true)
                || in_array($lockedRun->candidate_state, ['Accepted', 'Rejected'], true)
                || data_get($lockedRun->diagnostics, 'solver_dispatch.status') === 'cancelled'
                || in_array($lockedRun->status, [
                    ScheduleGenerationRun::StatusPublished,
                    ScheduleGenerationRun::StatusSuperseded,
                    ScheduleGenerationRun::StatusFailed,
                ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'A retained solver outcome, candidate, cancelled, failed, or published schedule cannot ingest another result.',
                ]);
            }

            $operation = data_get($lockedRun->input_snapshot, 'operation', []);

            if (is_array($operation) && ($operation['kind'] ?? null) === 'repair') {
                $source = ScheduleGenerationRun::query()->where('term_id', $lockedRun->term_id)
                    ->lockForUpdate()->find(data_get($operation, 'source_candidate.run_id'));

                if (! $source instanceof ScheduleGenerationRun
                    || $source->status !== ScheduleGenerationRun::StatusUnderReview
                    || $source->candidate_state === 'Stale'
                    || (int) $source->candidate_version !== (int) data_get($operation, 'source_candidate.candidate_version')) {
                    throw ValidationException::withMessages(['source_candidate' => 'The repair source is stale or has been superseded. Generate or review the current candidate.']);
                }
            }

            $validationStartedAt = hrtime(true);
            $validation = $this->validator->validate($lockedRun, $solverResult);
            if ($validation->passes() && data_get($lockedRun->input_snapshot, 'contract_version') === ScheduleGenerationRun::ContractVersion) {
                try {
                    $current = $this->revalidator->validateCandidateSet($lockedRun, $validation->candidateRows());
                    $findings = $current->blockingFindings();
                } catch (ValidationException $exception) {
                    $findings = collect($exception->errors())->flatten()->map(fn (string $message): array => [
                        'code' => 'current_scope_unavailable',
                        'severity' => 'blocking',
                        'message' => $message,
                    ])->all();
                }

                if ($findings !== []) {
                    $summary = $validation->summary();
                    $summary['status'] = 'blocked';
                    $summary['candidate_row_count'] = 0;
                    $summary['rejected_count'] = count($findings);
                    $summary['independently_validated'] = false;
                    $summary['complete'] = false;
                    $summary['validated_meeting_count'] = null;
                    $summary['current_sources_valid'] = false;
                    $summary['rejected_rows'] = collect($findings)->map(fn (array $finding): array => [
                        'reason' => $finding['code'], 'message' => $finding['message'],
                    ])->all();
                    $validation = new ScheduleValidationResult([], [...$validation->findings(), ...$findings], $validation->metadata(), $summary);
                }
            }
            $validationMs = max(0, (int) round((hrtime(true) - $validationStartedAt) / 1_000_000));
            $preservedCount = CandidateScheduleRow::query()
                ->where('schedule_run_id', $lockedRun->id)
                ->count();
            $summary = [
                ...$validation->summary(),
                'validation_ms' => $validationMs,
                'ingested_at' => CarbonImmutable::now(config('app.timezone'))->toIso8601String(),
                'preserved_candidate_row_count' => $validation->passes() ? 0 : $preservedCount,
            ];

            if (! $validation->passes()) {
                $this->updateRun(
                    run: $lockedRun,
                    solverResult: $solverResult,
                    validation: $validation,
                    summary: $summary,
                    status: ScheduleGenerationRun::StatusBlocked,
                    replaceCandidateKey: false,
                );
                $run->refresh();

                return $summary;
            }

            $snapshot = $lockedRun->input_snapshot;
            $operation = is_array($snapshot['operation'] ?? null) ? $snapshot['operation'] : [];
            $source = is_array($operation['source_candidate'] ?? null) ? $operation['source_candidate'] : [];
            $baseline = collect(is_array($source['assignments'] ?? null) ? $source['assignments'] : [])
                ->filter(fn (mixed $assignment): bool => is_array($assignment))
                ->keyBy(fn (array $assignment): string => $assignment['scheduling_demand_id'].':'.($assignment['meeting_sequence'] ?? 1));

            $rowsToInsert = [];
            $timestamp = now()->toDateTimeString();

            foreach ($validation->candidateRows() as $candidateRow) {
                $identity = $candidateRow['scheduling_demand_id'].':'.$candidateRow['meeting_sequence'];
                $previous = $baseline->get($identity);

                if (($operation['kind'] ?? null) === 'repair' && is_array($previous)) {
                    $candidateRow['supersedes_candidate_row_id'] = $previous['candidate_row_id'] ?? null;
                    $candidateRow['change_type'] = $this->assignmentChanged($candidateRow, $previous)
                        ? (((int) $candidateRow['scheduling_demand_id'] === (int) ($operation['requested_assignment']['scheduling_demand_id'] ?? 0)
                            && (int) $candidateRow['meeting_sequence'] === (int) ($operation['requested_assignment']['meeting_sequence'] ?? 0)) ? 'RequestedRepair' : 'RepairImpact')
                        : 'Unchanged';
                    $candidateRow['override_authority'] = $operation['authority_reference'] ?? null;
                    $candidateRow['override_reason'] = $operation['reason'] ?? null;
                }

                $rowsToInsert[] = [
                    'schedule_run_id' => $candidateRow['schedule_run_id'] ?? $lockedRun->id,
                    'supersedes_candidate_row_id' => $candidateRow['supersedes_candidate_row_id'] ?? null,
                    'scheduling_demand_id' => $candidateRow['scheduling_demand_id'],
                    'meeting_sequence' => $candidateRow['meeting_sequence'],
                    'faculty_user_id' => $candidateRow['faculty_user_id'],
                    'room_id' => $candidateRow['room_id'] ?? null,
                    'day_of_week' => $candidateRow['day_of_week'],
                    'starts_at' => $candidateRow['starts_at'],
                    'ends_at' => $candidateRow['ends_at'],
                    'time_block_key' => $candidateRow['time_block_key'] ?? null,
                    'status' => $candidateRow['status'],
                    'change_type' => $candidateRow['change_type'] ?? null,
                    'scores' => is_array($candidateRow['scores'] ?? null)
                        ? json_encode($candidateRow['scores'], JSON_THROW_ON_ERROR)
                        : ($candidateRow['scores'] ?? null),
                    'warnings' => is_array($candidateRow['warnings'] ?? null)
                        ? json_encode($candidateRow['warnings'], JSON_THROW_ON_ERROR)
                        : ($candidateRow['warnings'] ?? null),
                    'violations' => is_array($candidateRow['violations'] ?? null)
                        ? json_encode($candidateRow['violations'], JSON_THROW_ON_ERROR)
                        : ($candidateRow['violations'] ?? null),
                    'override_authority' => $candidateRow['override_authority'] ?? null,
                    'override_reason' => $candidateRow['override_reason'] ?? null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }

            if ($rowsToInsert !== []) {
                foreach (array_chunk($rowsToInsert, 1000) as $chunk) {
                    CandidateScheduleRow::query()->insert($chunk);
                }
            }

            $this->updateRun(
                run: $lockedRun,
                solverResult: $solverResult,
                validation: $validation,
                summary: $summary,
                status: ScheduleGenerationRun::StatusUnderReview,
                replaceCandidateKey: true,
            );
            $run->refresh();

            return $summary;
        }, 3);

        $this->notifyRequester($run, $result);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function notifyRequester(ScheduleGenerationRun $run, array $summary): void
    {
        $run->loadMissing(['requester', 'term']);
        $requester = $run->requester;

        if (! $requester instanceof User) {
            return;
        }

        $termLabel = trim((string) $run->term?->label) !== ''
            ? (string) $run->term->label
            : 'selected term';
        $timetableUrl = Route::has('filament.admin.term-planning.pages.timetable')
            ? route('filament.admin.term-planning.pages.timetable', [
                'termId' => (int) $run->term_id,
                'timetableState' => 'draft',
                'selectedRunId' => (int) $run->id,
            ], absolute: false)
            : null;

        if ($run->status === ScheduleGenerationRun::StatusUnderReview) {
            $placedCount = (int) ($summary['assigned_count'] ?? $summary['candidate_row_count'] ?? $run->candidateRows()->count());
            $meetingWord = $placedCount === 1 ? 'meeting' : 'meetings';
            $notification = Notification::make()
                ->title("Draft timetable ready for {$termLabel}")
                ->body("Attempt #{$run->id} placed {$placedCount} {$meetingWord} with zero conflicts. Review and publish when ready.")
                ->success();

            if ($timetableUrl !== null) {
                $notification->actions([
                    Action::make('reviewDraftTimetable')
                        ->label('Review draft timetable')
                        ->url($timetableUrl),
                ]);
            }

            WorkspaceNotificationMeta::tag($notification, User::StaffRoleRegistrar);
            $notification->sendToDatabase($requester);

            return;
        }

        $outcome = (string) ($run->reviewEvidence()['outcome'] ?? '');
        $plainLanguage = TimetableFailureLanguage::forOutcome($outcome);
        $notification = Notification::make()
            ->title("Timetable generation needs attention ({$termLabel})")
            ->body($plainLanguage['explanation'])
            ->warning();

        if ($timetableUrl !== null) {
            $notification->actions([
                Action::make('viewFindings')
                    ->label('View findings')
                    ->url($timetableUrl),
            ]);
        }

        WorkspaceNotificationMeta::tag($notification, User::StaffRoleRegistrar);
        $notification->sendToDatabase($requester);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $previous
     */
    private function assignmentChanged(array $candidate, array $previous): bool
    {
        return (int) $candidate['day_of_week'] !== (int) ($previous['day_of_week'] ?? $previous['day'] ?? 0)
            || (string) $candidate['starts_at'] !== (string) ($previous['starts_at'] ?? $previous['start_time'] ?? '')
            || (string) $candidate['ends_at'] !== (string) ($previous['ends_at'] ?? $previous['end_time'] ?? '')
            || (int) $candidate['faculty_user_id'] !== (int) ($previous['faculty_user_id'] ?? $previous['faculty_id'] ?? 0)
            || ($candidate['room_id'] !== null ? (int) $candidate['room_id'] : null) !== (($previous['room_id'] ?? null) !== null ? (int) $previous['room_id'] : null);
    }

    /**
     * @param  array<string, mixed>  $solverResult
     * @param  array<string, mixed>  $summary
     */
    private function updateRun(
        ScheduleGenerationRun $run,
        array $solverResult,
        ScheduleValidationResult $validation,
        array $summary,
        string $status,
        bool $replaceCandidateKey,
    ): void {
        $metadata = $validation->metadata();
        $diagnostics = $this->arrayValue($run->getAttribute('diagnostics'));
        $diagnostics['solver_result'] = [
            'solver_status' => $metadata['solver_status'],
            'candidate_schedule_id' => $metadata['candidate_schedule_id'],
            'generated_at' => $metadata['generated_at'],
            'solver_statistics' => $metadata['solver_statistics'],
            'summary' => $summary,
            'findings' => $validation->findings(),
            'soft_constraint_scores' => $solverResult['soft_constraint_scores'] ?? [],
            'objective_details' => $solverResult['objective_details'] ?? [],
            'warnings' => $solverResult['warnings'] ?? [],
            'infeasible_reasons' => $solverResult['infeasible_reasons'] ?? [],
        ];
        $attributes = [
            'status' => $status,
            'solver_version' => is_string($metadata['solver_version']) && $metadata['solver_version'] !== ''
                ? $metadata['solver_version']
                : $run->solver_version,
            'model_version' => is_string($metadata['model_version']) ? $metadata['model_version'] : null,
            'runtime_ms' => $metadata['runtime_ms'],
            'objective_value' => $validation->passes() && is_numeric($metadata['objective_score']) ? $metadata['objective_score'] : null,
            'quality_measures' => $validation->passes() && is_array(data_get($solverResult, 'objective_details.values'))
                ? data_get($solverResult, 'objective_details.values')
                : null,
            'diagnostics' => $diagnostics,
            'candidate_state' => $run->candidate_state === 'Stale'
                ? 'Stale'
                : ($status === ScheduleGenerationRun::StatusUnderReview
                    ? 'UnderReview'
                    : (($summary['current_sources_valid'] ?? null) === false ? 'Stale' : null)),
        ];

        if ($replaceCandidateKey) {
            $attributes['candidate_key'] = $metadata['candidate_schedule_id'];
        }

        $run->forceFill($attributes)->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayValue(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
