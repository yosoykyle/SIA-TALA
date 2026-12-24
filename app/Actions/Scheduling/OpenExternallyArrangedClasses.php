<?php

namespace App\Actions\Scheduling;

use App\Actions\Enrollment\RetryStandardRegistrationPreparation;
use App\Models\PublishedTimetableVersion;
use App\Models\Section;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class OpenExternallyArrangedClasses
{
    public const SourceModeExternallyArrangedOnly = 'externally_arranged_only';

    public function __construct(
        private readonly ScheduleReleaseNotificationService $releaseNotifications,
        private readonly RetryStandardRegistrationPreparation $retryWaitingRegularCases,
    ) {}

    /**
     * Atomically open confirmed externally arranged classes for enrollment and publish an
     * immutable zero-meeting timetable version so downstream registration flows unblock.
     *
     * @return array{
     *     opened_count: int,
     *     section_ids: list<int>,
     *     offering_ids: list<int>,
     *     version: ?PublishedTimetableVersion,
     * }
     */
    public function execute(Term $term, User $actor): array
    {
        Gate::forUser($actor)->authorize('manage-schedules');

        return DB::transaction(function () use ($term, $actor): array {
            $lockedTerm = Term::query()
                ->whereKey($term->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedTerm->state === Term::StateClosed) {
                throw ValidationException::withMessages([
                    'term' => 'Closed terms cannot open classes for enrollment.',
                ]);
            }

            $hasRecurringConfirmed = Section::query()
                ->whereHas('termOffering', fn ($query) => $query
                    ->where('term_id', $lockedTerm->id)
                    ->where('state', '!=', TermOffering::StateCancelled))
                ->whereNotNull('confirmed_at')
                ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
                ->requiresWeeklyMeetings()
                ->exists();

            if ($hasRecurringConfirmed) {
                throw ValidationException::withMessages([
                    'term' => 'This term has confirmed classes that require a weekly classroom timetable. Generate and publish the timetable instead.',
                ]);
            }

            $externalSections = Section::query()
                ->whereHas('termOffering', fn ($query) => $query
                    ->where('term_id', $lockedTerm->id)
                    ->where('state', '!=', TermOffering::StateCancelled))
                ->whereNotNull('confirmed_at')
                ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
                ->externallyArranged()
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'term_offering_id', 'state']);

            if ($externalSections->isEmpty()) {
                return [
                    'opened_count' => 0,
                    'section_ids' => [],
                    'offering_ids' => [],
                    'version' => null,
                ];
            }

            $offeringIds = $externalSections
                ->pluck('term_offering_id')
                ->filter()
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $sectionIds = $externalSections
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            TermOffering::query()
                ->whereKey($offeringIds)
                ->where('state', TermOffering::StatePendingScheduling)
                ->update(['state' => TermOffering::StateScheduled]);

            Section::query()
                ->whereKey($sectionIds)
                ->where('state', Section::StatePlanned)
                ->update(['state' => Section::StateOpen]);

            $current = PublishedTimetableVersion::query()
                ->where('term_id', $lockedTerm->id)
                ->where('state', PublishedTimetableVersion::StatePublished)
                ->lockForUpdate()
                ->first();

            $sourceVersions = [
                'mode' => self::SourceModeExternallyArrangedOnly,
                'term_offering_ids' => $offeringIds,
                'section_ids' => $sectionIds,
            ];

            $alreadyMatchesCurrent = $current instanceof PublishedTimetableVersion
                && $current->schedule_run_id === null
                && ($current->source_versions['mode'] ?? null) === self::SourceModeExternallyArrangedOnly
                && ($current->source_versions['term_offering_ids'] ?? null) === $offeringIds
                && ($current->source_versions['section_ids'] ?? null) === $sectionIds;

            if ($alreadyMatchesCurrent) {
                $version = $current;
            } else {
                $nextVersion = ((int) PublishedTimetableVersion::query()
                    ->where('term_id', $lockedTerm->id)
                    ->lockForUpdate()
                    ->max('version')) + 1;

                $version = PublishedTimetableVersion::query()->create([
                    'term_id' => $lockedTerm->id,
                    'schedule_run_id' => null,
                    'supersedes_version_id' => $current?->id,
                    'version' => $nextVersion,
                    'state' => PublishedTimetableVersion::StatePublished,
                    'authority_reference' => null,
                    'publication_reason' => 'Externally arranged classes opened for enrollment without a weekly classroom timetable.',
                    'source_versions' => $sourceVersions,
                    'impact_summary' => [
                        'mode' => self::SourceModeExternallyArrangedOnly,
                        'externally_arranged_section_count' => count($sectionIds),
                        'published_meetings' => 0,
                    ],
                    'content_hash' => hash('sha256', json_encode([
                        'term_id' => (int) $lockedTerm->id,
                        'version' => $nextVersion,
                        'mode' => self::SourceModeExternallyArrangedOnly,
                        'term_offering_ids' => $offeringIds,
                        'section_ids' => $sectionIds,
                        'meetings' => [],
                    ], JSON_THROW_ON_ERROR)),
                    'published_by' => $actor->id,
                    'published_at' => now(),
                ]);

                if ($current instanceof PublishedTimetableVersion) {
                    $current->forceFill(['state' => PublishedTimetableVersion::StateSuperseded])->save();
                }
            }

            activity()
                ->causedBy($actor)
                ->performedOn($lockedTerm)
                ->withProperties([
                    'term_id' => $lockedTerm->id,
                    'published_timetable_version_id' => $version->id,
                    'section_count' => count($sectionIds),
                    'section_ids' => $sectionIds,
                    'term_offering_ids' => $offeringIds,
                ])
                ->log('externally_arranged_classes_opened');

            DB::afterCommit(fn () => $this->releaseNotifications->recordExternallyArrangedOpened($lockedTerm, $externalSections));
            $this->retryWaitingRegularCases->afterCommit((int) $lockedTerm->id, $actor);

            return [
                'opened_count' => count($sectionIds),
                'section_ids' => $sectionIds,
                'offering_ids' => $offeringIds,
                'version' => $version->fresh(),
            ];
        }, attempts: 5);
    }
}
