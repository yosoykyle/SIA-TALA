<?php

namespace App\Actions\Scheduling;

use App\Actions\Grades\ManageTeachingAssignment;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseSpecification;
use App\Models\Enrollment;
use App\Models\FacultyAvailabilityDeclaration;
use App\Models\FacultyQualification;
use App\Models\FacultySubstitution;
use App\Models\FacultyTermLoadOverride;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\ScheduleRevisionEvent;
use App\Models\Section;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ManageFacultySubstitution
{
    public function __construct(
        private ManageTeachingAssignment $teachingAssignment,
    ) {}

    /**
     * Record one or more temporary date-ranged substitutions for an absent professor's published classes.
     *
     * @param  list<array{section_id: int, substitute_faculty_user_id: int}>  $sectionSubstitutes
     * @return EloquentCollection<int, FacultySubstitution>
     */
    public function createBatch(
        PublishedTimetableVersion $version,
        User $actor,
        int $originalFacultyId,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        string $reason,
        array $sectionSubstitutes,
        bool $confirmOverload = false,
        bool $addCoFaculty = false,
    ): EloquentCollection {
        Gate::forUser($actor)->authorize('revise', SectionMeeting::class);

        $term = Term::query()->findOrFail($version->term_id);
        if ($term->state === Term::StateClosed) {
            throw ValidationException::withMessages([
                'term_id' => 'This term is closed and substitutions can no longer be recorded.',
            ]);
        }

        if ($version->state !== PublishedTimetableVersion::StatePublished) {
            throw ValidationException::withMessages([
                'published_timetable_version_id' => 'Substitutions can only be recorded on the current published timetable.',
            ]);
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Enter the operational reason for this temporary substitution.',
            ]);
        }

        if ($endsOn->lt($startsOn)) {
            throw ValidationException::withMessages([
                'ends_on' => 'End date must be on or after the start date.',
            ]);
        }

        if ($startsOn->lt($term->starts_on)) {
            throw ValidationException::withMessages([
                'starts_on' => 'Start date cannot be earlier than the term start date ('.$term->starts_on->format('M j, Y').').',
            ]);
        }

        if ($endsOn->gt($term->ends_on)) {
            throw ValidationException::withMessages([
                'ends_on' => 'End date cannot be later than the term end date ('.$term->ends_on->format('M j, Y').').',
            ]);
        }

        $normalized = collect($sectionSubstitutes)
            ->map(fn (array $item): array => [
                'section_id' => (int) $item['section_id'],
                'substitute_faculty_user_id' => (int) $item['substitute_faculty_user_id'],
            ])
            ->filter(fn (array $item): bool => $item['section_id'] > 0 && $item['substitute_faculty_user_id'] > 0)
            ->unique('section_id')
            ->values();

        if ($normalized->isEmpty()) {
            throw ValidationException::withMessages([
                'assignments' => 'Select at least one class and substitute teacher to save.',
            ]);
        }

        $originalFaculty = User::query()->find($originalFacultyId);
        if (! $originalFaculty instanceof User) {
            throw ValidationException::withMessages([
                'original_faculty_user_id' => 'Select a valid original professor.',
            ]);
        }

        $versionMeetings = $this->versionMeetings($version);
        $meetingsBySection = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->section_id);
        $meetingsByFaculty = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->faculty_user_id);

        $overlappingSubstitutions = FacultySubstitution::query()
            ->where('term_id', $term->id)
            ->overlappingRange($startsOn, $endsOn)
            ->with(['section', 'substituteFaculty', 'originalFaculty'])
            ->get();

        $substituteIds = $normalized->pluck('substitute_faculty_user_id')->unique()->values()->all();
        $substituteUsers = User::query()
            ->whereIn('id', $substituteIds)
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn (Builder $query): Builder => $query->where('name', User::StaffRoleFaculty))
            ->get()
            ->keyBy('id');

        $qualificationsByFaculty = FacultyQualification::query()
            ->active()
            ->whereIn('faculty_user_id', $substituteIds)
            ->get()
            ->groupBy('faculty_user_id')
            ->map(fn (Collection $items): array => $items->pluck('course_id')->map(fn (mixed $id): int => (int) $id)->unique()->all());

        $activeWeekdays = $this->activeIsoWeekdays($startsOn, $endsOn);
        $batchMeetingsBySubstitute = [];
        $batchSectionsBySubstitute = [];

        foreach ($normalized as $entry) {
            $sectionId = $entry['section_id'];
            $substituteId = $entry['substitute_faculty_user_id'];

            if ($substituteId === $originalFacultyId) {
                throw ValidationException::withMessages([
                    'assignments' => 'A professor cannot be assigned as their own substitute.',
                ]);
            }

            $substitute = $substituteUsers->get($substituteId);
            if (! $substitute instanceof User) {
                throw ValidationException::withMessages([
                    'assignments' => 'Every selected substitute must be an active faculty member.',
                ]);
            }

            /** @var Collection<int, PublishedTimetableMeeting> $sectionMeetings */
            $sectionMeetings = $meetingsBySection->get($sectionId, collect())
                ->filter(fn (PublishedTimetableMeeting $meeting): bool => (int) $meeting->faculty_user_id === $originalFacultyId)
                ->values();

            if ($sectionMeetings->isEmpty()) {
                throw ValidationException::withMessages([
                    'assignments' => 'One of the selected classes is not assigned to '.$originalFaculty->name.' in the current published timetable.',
                ]);
            }

            $firstMeeting = $sectionMeetings->first();
            $sectionLabel = $this->meetingClassLabel($firstMeeting);
            $courseId = $this->meetingCourseId($firstMeeting);

            if ($courseId === null || ! in_array($courseId, $qualificationsByFaculty->get($substituteId, []), true)) {
                throw ValidationException::withMessages([
                    'assignments' => "{$substitute->name} is not qualified to teach {$sectionLabel}.",
                ]);
            }

            $existingSectionSub = $overlappingSubstitutions->first(
                fn (FacultySubstitution $sub): bool => (int) $sub->section_id === $sectionId,
            );
            if ($existingSectionSub instanceof FacultySubstitution) {
                throw ValidationException::withMessages([
                    'assignments' => "{$sectionLabel} already has an active substitution ({$existingSectionSub->dateRangeLabel()}) overlapping the chosen dates.",
                ]);
            }

            $activeSectionMeetings = $this->filterMeetingsToActiveWeekdays($sectionMeetings, $activeWeekdays);
            $substituteBaseMeetings = $meetingsByFaculty->get($substituteId, collect());
            $conflict = $this->firstCandidateConflict(
                candidateFacultyId: $substituteId,
                activeSectionMeetings: $activeSectionMeetings,
                candidateBaseMeetings: $substituteBaseMeetings,
                overlappingSubstitutions: $overlappingSubstitutions,
                meetingsBySection: $meetingsBySection,
                startsOn: $startsOn,
                endsOn: $endsOn,
            );

            if ($conflict !== null) {
                $targetMeeting = $conflict['target_meeting'];
                $conflictMeeting = $conflict['conflict_meeting'];

                if ($conflict['type'] === 'base') {
                    throw ValidationException::withMessages([
                        'assignments' => "{$substitute->name} has a timetable conflict on ".$this->meetingSlotLabel($targetMeeting)." with {$this->meetingClassLabel($conflictMeeting)}.",
                    ]);
                }

                throw ValidationException::withMessages([
                    'assignments' => "{$substitute->name} is already substituting for {$this->meetingClassLabel($conflictMeeting)} at ".$this->meetingSlotLabel($targetMeeting).' during these dates.',
                ]);
            }

            foreach ($activeSectionMeetings as $targetMeeting) {
                $batchConflict = $this->firstOverlappingMeeting($targetMeeting, collect($batchMeetingsBySubstitute[$substituteId] ?? []));
                if ($batchConflict instanceof PublishedTimetableMeeting) {
                    throw ValidationException::withMessages([
                        'assignments' => "{$substitute->name} cannot cover both {$sectionLabel} and {$this->meetingClassLabel($batchConflict)} at ".$this->meetingSlotLabel($targetMeeting).'.',
                    ]);
                }
            }

            foreach ($activeSectionMeetings as $targetMeeting) {
                $batchMeetingsBySubstitute[$substituteId][] = $targetMeeting;
            }
            $batchSectionsBySubstitute[$substituteId][] = $sectionId;
        }

        $overloadWarnings = $this->projectedOverloadWarnings(
            version: $version,
            term: $term,
            batchSectionsBySubstitute: $batchSectionsBySubstitute,
            overlappingSubstitutions: $overlappingSubstitutions,
            versionMeetings: $versionMeetings,
        );

        if ($overloadWarnings !== [] && ! $confirmOverload) {
            throw ValidationException::withMessages([
                'confirm_overload' => implode(' ', $overloadWarnings).' Tick "Confirm temporary overload" to proceed with short-term coverage, or choose another teacher.',
            ]);
        }

        $created = DB::transaction(function () use (
            $term,
            $version,
            $actor,
            $originalFacultyId,
            $startsOn,
            $endsOn,
            $trimmedReason,
            $normalized,
            $substituteUsers,
            $overloadWarnings,
            $confirmOverload,
            $addCoFaculty,
        ): EloquentCollection {
            $records = [];

            foreach ($normalized as $entry) {
                $record = FacultySubstitution::query()->create([
                    'term_id' => $term->id,
                    'published_timetable_version_id' => $version->id,
                    'section_id' => $entry['section_id'],
                    'original_faculty_user_id' => $originalFacultyId,
                    'substitute_faculty_user_id' => $entry['substitute_faculty_user_id'],
                    'starts_on' => $startsOn->toDateString(),
                    'ends_on' => $endsOn->toDateString(),
                    'reason' => $trimmedReason,
                    'status' => FacultySubstitution::StatusActive,
                    'add_co_faculty' => $addCoFaculty,
                    'overload_confirmed' => $confirmOverload && $overloadWarnings !== [],
                    'created_by' => $actor->id,
                ]);

                if ($addCoFaculty) {
                    $section = Section::query()->find($entry['section_id']);
                    $substitute = $substituteUsers->get($entry['substitute_faculty_user_id']);
                    if ($section instanceof Section && $substitute instanceof User) {
                        $this->teachingAssignment->addCoFaculty(
                            $section,
                            $substitute,
                            $actor,
                            'Temporary substitution ('.$record->dateRangeLabel().'): '.$trimmedReason,
                        );
                    }
                }

                activity()
                    ->performedOn($record)
                    ->causedBy($actor)
                    ->event('faculty_substitution_recorded')
                    ->withProperties([
                        'term_id' => $term->id,
                        'published_timetable_version_id' => $version->id,
                        'section_id' => $entry['section_id'],
                        'original_faculty_user_id' => $originalFacultyId,
                        'substitute_faculty_user_id' => $entry['substitute_faculty_user_id'],
                        'starts_on' => $startsOn->toDateString(),
                        'ends_on' => $endsOn->toDateString(),
                        'overload_confirmed' => $confirmOverload && $overloadWarnings !== [],
                    ])
                    ->log('Recorded temporary faculty substitution');

                $records[] = $record;
            }

            return new EloquentCollection($records);
        }, attempts: 3);

        DB::afterCommit(function () use ($created, $term): void {
            $this->notifySubstitutionRecorded($created, $term);
        });

        return $created;
    }

    public function endEarly(FacultySubstitution $substitution, User $actor): FacultySubstitution
    {
        Gate::forUser($actor)->authorize('revise', SectionMeeting::class);

        $updated = DB::transaction(function () use ($substitution, $actor): FacultySubstitution {
            $locked = FacultySubstitution::query()
                ->whereKey($substitution->id)
                ->lockForUpdate()
                ->firstOrFail();

            $term = Term::query()->findOrFail($locked->term_id);
            if ($term->state === Term::StateClosed) {
                throw ValidationException::withMessages([
                    'term_id' => 'This term is closed and substitutions can no longer be changed.',
                ]);
            }

            if ($locked->status !== FacultySubstitution::StatusActive) {
                throw ValidationException::withMessages([
                    'status' => 'This substitution is already ended.',
                ]);
            }

            $locked->forceFill([
                'status' => FacultySubstitution::StatusEnded,
                'ended_early_at' => CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila')),
                'ended_by' => $actor->id,
            ])->save();

            activity()
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('faculty_substitution_ended_early')
                ->withProperties([
                    'term_id' => $locked->term_id,
                    'section_id' => $locked->section_id,
                    'original_faculty_user_id' => $locked->original_faculty_user_id,
                    'substitute_faculty_user_id' => $locked->substitute_faculty_user_id,
                ])
                ->log('Ended temporary faculty substitution early');

            return $locked->fresh(['term', 'section.courseRevision.course', 'section.termOffering.curriculumEntry.courseSpecification.course', 'originalFaculty', 'substituteFaculty']);
        }, attempts: 3);

        DB::afterCommit(function () use ($updated): void {
            $this->notifySubstitutionEnded($updated);
        });

        return $updated;
    }

    /**
     * Replace the assigned substitute on an active or upcoming substitution while preserving append-only history.
     */
    public function replace(
        FacultySubstitution $substitution,
        PublishedTimetableVersion $version,
        User $actor,
        int $newSubstituteFacultyId,
        string $reason,
        bool $confirmOverload = false,
        bool $addCoFaculty = false,
    ): FacultySubstitution {
        Gate::forUser($actor)->authorize('revise', SectionMeeting::class);

        $term = Term::query()->findOrFail($substitution->term_id);
        if ($term->state === Term::StateClosed) {
            throw ValidationException::withMessages([
                'term_id' => 'This term is closed and substitutions can no longer be changed.',
            ]);
        }

        if ($version->state !== PublishedTimetableVersion::StatePublished || (int) $version->term_id !== (int) $term->id) {
            throw ValidationException::withMessages([
                'published_timetable_version_id' => 'Substitutions can only be replaced on the current published timetable.',
            ]);
        }

        if ($substitution->status !== FacultySubstitution::StatusActive) {
            throw ValidationException::withMessages([
                'status' => 'Only active or upcoming substitutions can be replaced.',
            ]);
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Enter the operational reason for replacing this substitute.',
            ]);
        }

        $originalFacultyId = (int) $substitution->original_faculty_user_id;
        $previousSubstituteId = (int) $substitution->substitute_faculty_user_id;
        $sectionId = (int) $substitution->section_id;

        if ($newSubstituteFacultyId <= 0 || $newSubstituteFacultyId === $originalFacultyId) {
            throw ValidationException::withMessages([
                'substitute_faculty_user_id' => 'Select a replacement teacher other than the original professor.',
            ]);
        }

        if ($newSubstituteFacultyId === $previousSubstituteId) {
            throw ValidationException::withMessages([
                'substitute_faculty_user_id' => 'Select a different substitute teacher than the one currently assigned.',
            ]);
        }

        $newSubstitute = User::query()
            ->whereKey($newSubstituteFacultyId)
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn (Builder $query): Builder => $query->where('name', User::StaffRoleFaculty))
            ->first();

        if (! $newSubstitute instanceof User) {
            throw ValidationException::withMessages([
                'substitute_faculty_user_id' => 'The selected replacement substitute must be an active faculty member.',
            ]);
        }

        $versionMeetings = $this->versionMeetings($version);
        $meetingsBySection = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->section_id);
        $meetingsByFaculty = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->faculty_user_id);

        /** @var Collection<int, PublishedTimetableMeeting> $sectionMeetings */
        $sectionMeetings = $meetingsBySection->get($sectionId, collect())
            ->filter(fn (PublishedTimetableMeeting $meeting): bool => (int) $meeting->faculty_user_id === $originalFacultyId)
            ->values();

        if ($sectionMeetings->isEmpty()) {
            throw ValidationException::withMessages([
                'section_id' => 'This class is no longer assigned to the original professor on the current published timetable.',
            ]);
        }

        $firstMeeting = $sectionMeetings->first();
        $sectionLabel = $this->meetingClassLabel($firstMeeting);
        $courseId = $this->meetingCourseId($firstMeeting);

        $isQualified = $courseId !== null && FacultyQualification::query()
            ->active()
            ->where('faculty_user_id', $newSubstituteFacultyId)
            ->where('course_id', $courseId)
            ->exists();

        if (! $isQualified) {
            throw ValidationException::withMessages([
                'substitute_faculty_user_id' => "{$newSubstitute->name} is not qualified to teach {$sectionLabel}.",
            ]);
        }

        $overlappingSubstitutions = FacultySubstitution::query()
            ->where('term_id', $term->id)
            ->whereKeyNot($substitution->id)
            ->overlappingRange($substitution->starts_on, $substitution->ends_on)
            ->with(['section', 'substituteFaculty', 'originalFaculty'])
            ->get();

        $activeWeekdays = $this->activeIsoWeekdays($substitution->starts_on, $substitution->ends_on);
        $activeSectionMeetings = $this->filterMeetingsToActiveWeekdays($sectionMeetings, $activeWeekdays);
        $substituteBaseMeetings = $meetingsByFaculty->get($newSubstituteFacultyId, collect());
        $conflict = $this->firstCandidateConflict(
            candidateFacultyId: $newSubstituteFacultyId,
            activeSectionMeetings: $activeSectionMeetings,
            candidateBaseMeetings: $substituteBaseMeetings,
            overlappingSubstitutions: $overlappingSubstitutions,
            meetingsBySection: $meetingsBySection,
            startsOn: $substitution->starts_on,
            endsOn: $substitution->ends_on,
        );

        if ($conflict !== null) {
            $targetMeeting = $conflict['target_meeting'];
            $conflictMeeting = $conflict['conflict_meeting'];

            if ($conflict['type'] === 'base') {
                throw ValidationException::withMessages([
                    'substitute_faculty_user_id' => "{$newSubstitute->name} has a timetable conflict on ".$this->meetingSlotLabel($targetMeeting)." with {$this->meetingClassLabel($conflictMeeting)}.",
                ]);
            }

            throw ValidationException::withMessages([
                'substitute_faculty_user_id' => "{$newSubstitute->name} is already substituting for {$this->meetingClassLabel($conflictMeeting)} at ".$this->meetingSlotLabel($targetMeeting).' during these dates.',
            ]);
        }

        $overloadWarnings = $this->projectedOverloadWarnings(
            version: $version,
            term: $term,
            batchSectionsBySubstitute: [$newSubstituteFacultyId => [$sectionId]],
            overlappingSubstitutions: $overlappingSubstitutions,
            versionMeetings: $versionMeetings,
        );

        if ($overloadWarnings !== [] && ! $confirmOverload) {
            throw ValidationException::withMessages([
                'confirm_overload' => implode(' ', $overloadWarnings).' Tick "Confirm temporary overload" to proceed with short-term coverage, or choose another teacher.',
            ]);
        }

        [$previousRecord, $successor] = DB::transaction(function () use (
            $substitution,
            $term,
            $version,
            $actor,
            $originalFacultyId,
            $newSubstituteFacultyId,
            $sectionId,
            $trimmedReason,
            $confirmOverload,
            $addCoFaculty,
            $newSubstitute,
        ): array {
            $locked = FacultySubstitution::query()
                ->whereKey($substitution->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== FacultySubstitution::StatusActive) {
                throw ValidationException::withMessages([
                    'status' => 'Only active or upcoming substitutions can be replaced.',
                ]);
            }

            $now = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
            $locked->forceFill([
                'status' => FacultySubstitution::StatusEnded,
                'ended_early_at' => $now,
                'ended_by' => $actor->id,
            ])->save();

            $created = FacultySubstitution::query()->create([
                'term_id' => $term->id,
                'published_timetable_version_id' => $version->id,
                'section_id' => $sectionId,
                'original_faculty_user_id' => $originalFacultyId,
                'substitute_faculty_user_id' => $newSubstituteFacultyId,
                'starts_on' => $locked->starts_on->toDateString(),
                'ends_on' => $locked->ends_on->toDateString(),
                'reason' => $trimmedReason,
                'status' => FacultySubstitution::StatusActive,
                'add_co_faculty' => $addCoFaculty,
                'overload_confirmed' => $confirmOverload,
                'created_by' => $actor->id,
            ]);

            if ($addCoFaculty) {
                $section = Section::query()->find($sectionId);
                if ($section instanceof Section) {
                    $isAlreadyDesignated = ClassOfferingTeachingAssignment::query()
                        ->where('section_id', $section->id)
                        ->where('role', ClassOfferingTeachingAssignment::RoleDesignated)
                        ->where('state', ClassOfferingTeachingAssignment::StateActive)
                        ->where('faculty_user_id', $newSubstitute->id)
                        ->exists();

                    if (! $isAlreadyDesignated) {
                        $this->teachingAssignment->addCoFaculty(
                            section: $section,
                            faculty: $newSubstitute,
                            actor: $actor,
                            authorityReference: 'Temporary substitution replacement ('.$created->dateRangeLabel().'): '.$trimmedReason,
                        );
                    }
                }
            }

            activity()
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('faculty_substitution_replaced')
                ->withProperties([
                    'term_id' => $term->id,
                    'section_id' => $sectionId,
                    'previous_substitute_faculty_user_id' => $locked->substitute_faculty_user_id,
                    'successor_substitution_id' => $created->id,
                    'new_substitute_faculty_user_id' => $newSubstituteFacultyId,
                    'reason' => $trimmedReason,
                ])
                ->log('Replaced temporary faculty substitution');

            activity()
                ->performedOn($created)
                ->causedBy($actor)
                ->event('faculty_substitution_recorded')
                ->withProperties([
                    'term_id' => $term->id,
                    'published_timetable_version_id' => $version->id,
                    'section_id' => $sectionId,
                    'original_faculty_user_id' => $originalFacultyId,
                    'substitute_faculty_user_id' => $newSubstituteFacultyId,
                    'replaced_substitution_id' => $locked->id,
                    'starts_on' => $created->starts_on->toDateString(),
                    'ends_on' => $created->ends_on->toDateString(),
                    'overload_confirmed' => $confirmOverload,
                    'add_co_faculty' => $addCoFaculty,
                ])
                ->log('Recorded replacement temporary faculty substitution');

            return [
                $locked->fresh(['term', 'section.courseRevision.course', 'section.termOffering.curriculumEntry.courseSpecification.course', 'originalFaculty', 'substituteFaculty']),
                $created->fresh(['term', 'section.courseRevision.course', 'section.termOffering.curriculumEntry.courseSpecification.course', 'originalFaculty', 'substituteFaculty']),
            ];
        }, attempts: 3);

        DB::afterCommit(function () use ($previousRecord, $successor, $term): void {
            $this->notifySubstitutionReplaced($previousRecord, $successor, $term);
        });

        return $successor;
    }

    /**
     * Reconcile active and upcoming temporary substitutions after a published timetable revision.
     *
     * @param  list<int>  $affectedSectionIds
     */
    public function reconcileAfterRevision(
        PublishedTimetableVersion $successorVersion,
        User $actor,
        string $changeType,
        array $affectedSectionIds,
        string $reason,
    ): int {
        $today = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));
        $activeSubs = FacultySubstitution::query()
            ->where('term_id', $successorVersion->term_id)
            ->currentOrUpcoming($today)
            ->with([
                'term',
                'section.courseRevision.course',
                'section.termOffering.curriculumEntry.courseSpecification.course',
                'originalFaculty',
                'substituteFaculty',
            ])
            ->lockForUpdate()
            ->get();

        if ($activeSubs->isEmpty()) {
            return 0;
        }

        $affectedLookup = array_fill_keys(
            array_values(array_unique(array_filter(array_map('intval', $affectedSectionIds)))),
            true,
        );

        $shouldEndAffected = in_array($changeType, [
            ScheduleRevisionEvent::ChangeSectionCancellation,
            ScheduleRevisionEvent::ChangeFacultyReassignment,
        ], true);

        if ($changeType === ScheduleRevisionEvent::ChangeTime && $affectedLookup !== []) {
            $versionMeetings = $this->versionMeetings($successorVersion);
            $meetingsBySection = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->section_id);
            $meetingsByFaculty = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->faculty_user_id);

            foreach ($activeSubs as $sub) {
                $subSectionId = (int) $sub->section_id;
                $substituteId = (int) $sub->substitute_faculty_user_id;
                $subName = $sub->substituteFaculty instanceof User ? (string) $sub->substituteFaculty->name : 'Substitute teacher';
                $targetMeetings = $meetingsBySection->get($subSectionId, collect());
                $substituteBaseMeetings = $meetingsByFaculty->get($substituteId, collect());

                foreach ($targetMeetings as $targetMeeting) {
                    $baseConflict = $this->firstOverlappingMeeting($targetMeeting, $substituteBaseMeetings);
                    if ($baseConflict instanceof PublishedTimetableMeeting) {
                        throw ValidationException::withMessages([
                            'time_change' => "This time change conflicts with active temporary substitute {$subName} ({$sub->dateRangeLabel()}), who teaches {$this->meetingClassLabel($baseConflict)} at ".$this->meetingSlotLabel($targetMeeting).'. End or replace the substitution first.',
                        ]);
                    }

                    foreach ($activeSubs as $otherSub) {
                        if ((int) $otherSub->id === (int) $sub->id
                            || (int) $otherSub->substitute_faculty_user_id !== $substituteId
                            || $otherSub->ends_on->lt($sub->starts_on)
                            || $otherSub->starts_on->gt($sub->ends_on)) {
                            continue;
                        }

                        $otherMeetings = $meetingsBySection->get((int) $otherSub->section_id, collect());
                        $subConflict = $this->firstOverlappingMeeting($targetMeeting, $otherMeetings);
                        if ($subConflict instanceof PublishedTimetableMeeting) {
                            throw ValidationException::withMessages([
                                'time_change' => "This time change double-books active temporary substitute {$subName} ({$sub->dateRangeLabel()}) with {$this->meetingClassLabel($subConflict)} at ".$this->meetingSlotLabel($targetMeeting).'. End or replace the substitution first.',
                            ]);
                        }
                    }
                }
            }
        }

        $endedSubs = [];
        $now = CarbonImmutable::now((string) config('app.timezone', 'Asia/Manila'));

        foreach ($activeSubs as $sub) {
            $isAffected = isset($affectedLookup[(int) $sub->section_id]);

            if ($shouldEndAffected && $isAffected) {
                $sub->forceFill([
                    'status' => FacultySubstitution::StatusEnded,
                    'ended_early_at' => $now,
                    'ended_by' => $actor->id,
                ])->save();

                activity()
                    ->performedOn($sub)
                    ->causedBy($actor)
                    ->event('faculty_substitution_ended_by_revision')
                    ->withProperties([
                        'term_id' => $sub->term_id,
                        'section_id' => $sub->section_id,
                        'successor_version_id' => $successorVersion->id,
                        'change_type' => $changeType,
                        'reason' => $reason,
                    ])
                    ->log('Ended temporary faculty substitution after published timetable revision');

                $endedSubs[] = $sub;

                continue;
            }

            if ((int) $sub->published_timetable_version_id !== (int) $successorVersion->id) {
                $sub->forceFill([
                    'published_timetable_version_id' => $successorVersion->id,
                ])->save();
            }
        }

        if ($endedSubs !== []) {
            DB::afterCommit(function () use ($endedSubs, $changeType): void {
                foreach ($endedSubs as $ended) {
                    $this->notifySubstitutionEndedByRevision($ended, $changeType);
                }
            });
        }

        return count($endedSubs);
    }

    /**
     * Allow an assigned faculty member to notify Registrars in-app that they are unable to teach specific dates.
     * Preserves PRD 03's "Decision then record" boundary: never mutates the published timetable.
     *
     * @param  list<int>  $sectionIds
     */
    public function notifyUnavailabilityNotice(
        Term $term,
        PublishedTimetableVersion $version,
        User $faculty,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        string $reason,
        array $sectionIds = [],
    ): int {
        if (! $faculty->hasRole(User::StaffRoleFaculty)) {
            abort(403);
        }

        if ($term->state === Term::StateClosed) {
            throw ValidationException::withMessages([
                'term_id' => 'This term is closed and unavailability notices can no longer be submitted.',
            ]);
        }

        if ($version->state !== PublishedTimetableVersion::StatePublished || (int) $version->term_id !== (int) $term->id) {
            throw ValidationException::withMessages([
                'published_timetable_version_id' => 'No active published timetable was found for this term.',
            ]);
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Enter a brief reason so the Registrar can arrange substitute coverage.',
            ]);
        }

        if ($endsOn->lt($startsOn)) {
            throw ValidationException::withMessages([
                'ends_on' => 'End date must be on or after the start date.',
            ]);
        }

        if ($startsOn->lt($term->starts_on)) {
            throw ValidationException::withMessages([
                'starts_on' => 'Start date cannot be earlier than the term start date ('.$term->starts_on->format('M j, Y').').',
            ]);
        }

        if ($endsOn->gt($term->ends_on)) {
            throw ValidationException::withMessages([
                'ends_on' => 'End date cannot be later than the term end date ('.$term->ends_on->format('M j, Y').').',
            ]);
        }

        $facultyMeetings = $this->versionMeetings($version)
            ->filter(fn (PublishedTimetableMeeting $meeting): bool => (int) $meeting->faculty_user_id === (int) $faculty->id)
            ->values();

        if ($facultyMeetings->isEmpty()) {
            throw ValidationException::withMessages([
                'section_ids' => 'You have no scheduled classes on the current published timetable for this term.',
            ]);
        }

        $ownedSectionIds = $facultyMeetings->pluck('section_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
        $selectedIds = array_values(array_unique(array_filter(array_map('intval', $sectionIds))));

        if ($selectedIds !== []) {
            $unauthorized = array_diff($selectedIds, $ownedSectionIds);
            if ($unauthorized !== []) {
                throw ValidationException::withMessages([
                    'section_ids' => 'You can only report unavailability for your own published classes.',
                ]);
            }
            $targetSectionIds = $selectedIds;
        } else {
            $targetSectionIds = $ownedSectionIds;
        }

        $classSummary = $facultyMeetings
            ->whereIn('section_id', $targetSectionIds)
            ->unique('section_id')
            ->map(fn (PublishedTimetableMeeting $meeting): string => $this->meetingClassLabel($meeting))
            ->implode(', ');

        $dateLabel = $startsOn->isSameDay($endsOn)
            ? $startsOn->format('M j, Y')
            : ($startsOn->year === $endsOn->year && $startsOn->month === $endsOn->month
                ? $startsOn->format('M j').'–'.$endsOn->format('j, Y')
                : $startsOn->format('M j, Y').' – '.$endsOn->format('M j, Y'));

        activity()
            ->performedOn($version)
            ->causedBy($faculty)
            ->event('faculty_unavailability_reported')
            ->withProperties([
                'term_id' => $term->id,
                'faculty_user_id' => $faculty->id,
                'section_ids' => $targetSectionIds,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'reason' => $trimmedReason,
            ])
            ->log('Faculty reported inability to teach scheduled classes');

        $registrars = User::query()
            ->where('status', User::StatusActive)
            ->whereHas('roles', fn (Builder $query): Builder => $query->where('name', User::StaffRoleRegistrar))
            ->get();

        $timetableUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.term-planning.pages.timetable', [
            'termId' => $term->id,
            'timetableState' => 'official',
            'subFacultyId' => $faculty->id,
            'subStartsOn' => $startsOn->toDateString(),
            'subEndsOn' => $endsOn->toDateString(),
        ]);

        foreach ($registrars as $registrar) {
            $this->sendBellNotification(
                recipient: $registrar,
                title: 'Faculty unable to teach — substitute needed',
                body: "{$faculty->name} reported unavailability ({$dateLabel}) for {$classSummary}. Reason: {$trimmedReason}",
                url: $timetableUrl,
                actionLabel: 'Assign substitute',
                workspaceContext: User::StaffRoleRegistrar,
            );
        }

        return $registrars->count();
    }

    /**
     * List qualified, conflict-free substitute options for a given section and date range.
     *
     * @return array<int, string>
     */
    public function availableSubstitutesForSection(
        PublishedTimetableVersion $version,
        int $sectionId,
        int $originalFacultyId,
        ?CarbonImmutable $startsOn = null,
        ?CarbonImmutable $endsOn = null,
        ?int $excludeSubstitutionId = null,
        ?int $excludeFacultyId = null,
    ): array {
        return $this->substituteEligibilityForSection(
            version: $version,
            sectionId: $sectionId,
            originalFacultyId: $originalFacultyId,
            startsOn: $startsOn,
            endsOn: $endsOn,
            excludeSubstitutionId: $excludeSubstitutionId,
            excludeFacultyId: $excludeFacultyId,
        )['available'];
    }

    /**
     * List qualified faculty excluded due to active timetable conflicts for a given section and date range.
     *
     * @return list<array{faculty_id: int, teacher_name: string, reason: string, conflict_type: string, conflicting_class: string, slot: string}>
     */
    public function unavailableSubstitutesForSection(
        PublishedTimetableVersion $version,
        int $sectionId,
        int $originalFacultyId,
        ?CarbonImmutable $startsOn = null,
        ?CarbonImmutable $endsOn = null,
        ?int $excludeSubstitutionId = null,
        ?int $excludeFacultyId = null,
    ): array {
        return $this->substituteEligibilityForSection(
            version: $version,
            sectionId: $sectionId,
            originalFacultyId: $originalFacultyId,
            startsOn: $startsOn,
            endsOn: $endsOn,
            excludeSubstitutionId: $excludeSubstitutionId,
            excludeFacultyId: $excludeFacultyId,
        )['unavailable'];
    }

    /**
     * Evaluate both available substitute options and structured conflict explanations for qualified faculty.
     *
     * @return array{
     *     available: array<int, string>,
     *     unavailable: list<array{faculty_id: int, teacher_name: string, reason: string, conflict_type: string, conflicting_class: string, slot: string}>
     * }
     */
    public function substituteEligibilityForSection(
        PublishedTimetableVersion $version,
        int $sectionId,
        int $originalFacultyId,
        ?CarbonImmutable $startsOn = null,
        ?CarbonImmutable $endsOn = null,
        ?int $excludeSubstitutionId = null,
        ?int $excludeFacultyId = null,
    ): array {
        $versionMeetings = $this->versionMeetings($version);
        $meetingsBySection = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->section_id);
        $meetingsByFaculty = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->faculty_user_id);

        /** @var Collection<int, PublishedTimetableMeeting> $sectionMeetings */
        $sectionMeetings = $meetingsBySection->get($sectionId, collect())
            ->filter(fn (PublishedTimetableMeeting $meeting): bool => (int) $meeting->faculty_user_id === $originalFacultyId)
            ->values();

        if ($sectionMeetings->isEmpty()) {
            return ['available' => [], 'unavailable' => []];
        }

        $courseId = $this->meetingCourseId($sectionMeetings->first());
        if ($courseId === null) {
            return ['available' => [], 'unavailable' => []];
        }

        $qualifiedFaculty = FacultyQualification::query()
            ->active()
            ->where('course_id', $courseId)
            ->where('faculty_user_id', '!=', $originalFacultyId)
            ->when(
                $excludeFacultyId !== null && $excludeFacultyId > 0,
                fn (Builder $query): Builder => $query->where('faculty_user_id', '!=', $excludeFacultyId),
            )
            ->whereHas('faculty', fn (Builder $query): Builder => $query
                ->where('status', User::StatusActive)
                ->whereHas('roles', fn (Builder $roles): Builder => $roles->where('name', User::StaffRoleFaculty)))
            ->with('faculty:id,name')
            ->get()
            ->mapWithKeys(fn (FacultyQualification $qualification): array => $qualification->faculty instanceof User
                ? [(int) $qualification->faculty->id => (string) $qualification->faculty->name]
                : [])
            ->sort();

        if ($qualifiedFaculty->isEmpty()) {
            return ['available' => [], 'unavailable' => []];
        }

        $term = Term::query()->find($version->term_id);
        $defaultLimit = $term instanceof Term ? round((float) ($term->default_max_units ?? 24.0), 2) : 24.0;
        $overrides = $term instanceof Term
            ? FacultyTermLoadOverride::query()
                ->where('term_id', $term->id)
                ->where('is_active', true)
                ->whereIn('faculty_user_id', $qualifiedFaculty->keys()->all())
                ->latest('id')
                ->get()
                ->unique('faculty_user_id')
                ->keyBy('faculty_user_id')
            : collect();

        $overlappingSubs = ($startsOn !== null && $endsOn !== null)
            ? FacultySubstitution::query()
                ->where('term_id', $version->term_id)
                ->when(
                    $excludeSubstitutionId !== null && $excludeSubstitutionId > 0,
                    fn (Builder $query): Builder => $query->whereKeyNot($excludeSubstitutionId),
                )
                ->overlappingRange($startsOn, $endsOn)
                ->get()
            : collect();

        $activeWeekdays = $this->activeIsoWeekdays($startsOn, $endsOn);
        $activeSectionMeetings = $this->filterMeetingsToActiveWeekdays($sectionMeetings, $activeWeekdays);

        $available = [];
        $unavailable = [];

        foreach ($qualifiedFaculty as $facultyId => $name) {
            $baseMeetings = $meetingsByFaculty->get($facultyId, collect());
            $conflict = $this->firstCandidateConflict(
                candidateFacultyId: $facultyId,
                activeSectionMeetings: $activeSectionMeetings,
                candidateBaseMeetings: $baseMeetings,
                overlappingSubstitutions: $overlappingSubs,
                meetingsBySection: $meetingsBySection,
                startsOn: $startsOn,
                endsOn: $endsOn,
            );

            if ($conflict !== null) {
                $conflictMeeting = $conflict['conflict_meeting'];
                $slot = $this->compactSlotLabel($conflictMeeting);
                $conflictingClass = $this->meetingClassLabel($conflictMeeting);

                $unavailable[] = [
                    'faculty_id' => $facultyId,
                    'teacher_name' => $name,
                    'reason' => $this->formatConflictReason($conflict),
                    'conflict_type' => $conflict['type'],
                    'conflicting_class' => $conflictingClass,
                    'slot' => $slot,
                ];

                continue;
            }

            $baseUnits = $this->currentPublishedUnitsForFaculty($facultyId, $versionMeetings);
            $existingSubSectionIds = $overlappingSubs
                ->filter(fn (FacultySubstitution $sub): bool => (int) $sub->substitute_faculty_user_id === $facultyId)
                ->pluck('section_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $activeSubUnits = $this->creditUnitsForSectionIds($existingSubSectionIds, $meetingsBySection);
            $currentUnits = round($baseUnits + $activeSubUnits, 2);
            $projectedExtraSectionIds = array_values(array_unique(array_merge($existingSubSectionIds, [$sectionId])));
            $projected = round($baseUnits + $this->creditUnitsForSectionIds($projectedExtraSectionIds, $meetingsBySection), 2);

            /** @var FacultyTermLoadOverride|null $override */
            $override = $overrides->get($facultyId);
            $limit = $override instanceof FacultyTermLoadOverride ? round($override->allowedLoadUnits(), 2) : $defaultLimit;

            if ($limit > 0 && $projected > $limit + 0.0001) {
                $available[$facultyId] = sprintf(
                    '%s (%s / %s units · Overload warning +%s)',
                    $name,
                    $this->formatUnits($currentUnits),
                    $this->formatUnits($limit),
                    $this->formatUnits(round($projected - $limit, 2)),
                );
            } else {
                $remaining = max(0.0, round($limit - $currentUnits, 2));
                $available[$facultyId] = sprintf(
                    '%s (%s / %s units · %s left)',
                    $name,
                    $this->formatUnits($currentUnits),
                    $this->formatUnits($limit),
                    $this->formatUnits($remaining),
                );
            }
        }

        return [
            'available' => $available,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * @param  array<int, list<int>>  $batchSectionsBySubstitute
     * @param  Collection<int, FacultySubstitution>  $overlappingSubstitutions
     * @param  Collection<int, PublishedTimetableMeeting>  $versionMeetings
     * @return list<string>
     */
    public function projectedOverloadWarnings(
        PublishedTimetableVersion $version,
        Term $term,
        array $batchSectionsBySubstitute,
        Collection $overlappingSubstitutions,
        ?Collection $versionMeetings = null,
    ): array {
        $versionMeetings ??= $this->versionMeetings($version);
        $meetingsBySection = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->section_id);
        $substituteIds = array_keys($batchSectionsBySubstitute);

        if ($substituteIds === []) {
            return [];
        }

        $defaultLimit = round((float) ($term->default_max_units ?? 24.0), 2);
        $overrides = FacultyTermLoadOverride::query()
            ->where('term_id', $term->id)
            ->where('is_active', true)
            ->whereIn('faculty_user_id', $substituteIds)
            ->latest('id')
            ->get()
            ->unique('faculty_user_id')
            ->keyBy('faculty_user_id');
        $names = User::query()->whereIn('id', $substituteIds)->pluck('name', 'id');

        $warnings = [];
        foreach ($batchSectionsBySubstitute as $substituteId => $addedSectionIds) {
            $baseUnits = $this->currentPublishedUnitsForFaculty($substituteId, $versionMeetings);
            $existingSubSectionIds = $overlappingSubstitutions
                ->filter(fn (FacultySubstitution $sub): bool => (int) $sub->substitute_faculty_user_id === $substituteId)
                ->pluck('section_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $extraSectionIds = array_values(array_unique(array_merge($existingSubSectionIds, $addedSectionIds)));
            $extraUnits = $this->creditUnitsForSectionIds($extraSectionIds, $meetingsBySection);

            $projected = round($baseUnits + $extraUnits, 2);
            /** @var FacultyTermLoadOverride|null $override */
            $override = $overrides->get($substituteId);
            $limit = $override instanceof FacultyTermLoadOverride ? round($override->allowedLoadUnits(), 2) : $defaultLimit;

            if ($limit > 0 && $projected > $limit + 0.0001) {
                $facultyName = (string) ($names->get($substituteId) ?? 'Teacher #'.$substituteId);
                $warnings[] = sprintf(
                    '%s would reach %s / %s units (+%s over cap) during this substitution.',
                    $facultyName,
                    $this->formatUnits($projected),
                    $this->formatUnits($limit),
                    $this->formatUnits(round($projected - $limit, 2)),
                );
            }
        }

        return $warnings;
    }

    /**
     * @param  EloquentCollection<int, FacultySubstitution>  $substitutions
     */
    private function notifySubstitutionRecorded(EloquentCollection $substitutions, Term $term): void
    {
        if ($substitutions->isEmpty()) {
            return;
        }

        $substitutions->load([
            'section.courseRevision.course',
            'section.termOffering.curriculumEntry.courseSpecification.course',
            'originalFaculty',
            'substituteFaculty',
        ]);

        $facultyScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => $term->id]);
        $studentScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.student.pages.schedule-view');

        $originalFaculty = $substitutions->first()?->originalFaculty;
        $firstRange = $substitutions->first()?->dateRangeLabel() ?? '';

        if ($originalFaculty instanceof User) {
            $classList = $substitutions
                ->map(function (FacultySubstitution $sub): string {
                    $subFac = $sub->substituteFaculty;
                    $subName = $subFac instanceof User ? (string) $subFac->name : 'Substitute';

                    return $this->substitutionClassSummary($sub).' → '.$subName;
                })
                ->implode('; ');
            $this->sendBellNotification(
                recipient: $originalFaculty,
                title: 'Temporary substitute assigned',
                body: "Your classes ({$firstRange}) are covered: {$classList}.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        foreach ($substitutions->groupBy('substitute_faculty_user_id') as $group) {
            $substitute = $group->first()?->substituteFaculty;
            if (! $substitute instanceof User) {
                continue;
            }
            $classList = $group->map(fn (FacultySubstitution $sub): string => $this->substitutionClassSummary($sub))->implode(', ');
            $firstSub = $group->first();
            $origFac = $firstSub->originalFaculty;
            $origName = $origFac instanceof User ? (string) $origFac->name : 'assigned instructor';
            $this->sendBellNotification(
                recipient: $substitute,
                title: 'Substitute teaching assignment',
                body: "You are assigned to substitute for {$origName} ({$firstRange}): {$classList}.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        $sectionIds = $substitutions->pluck('section_id')->unique()->values();
        $subsBySection = $substitutions->keyBy('section_id');
        $enrolledStudents = CourseEnrollment::query()
            ->with('enrollment.credentialUser')
            ->whereIn('section_id', $sectionIds)
            ->where('status', CourseEnrollment::StatusActive)
            ->where('is_current', true)
            ->get()
            ->groupBy(fn (CourseEnrollment $enrollment): int => (int) ($enrollment->enrollment instanceof Enrollment ? $enrollment->enrollment->credential_user_id : 0))
            ->filter(fn (Collection $rows, int $userId): bool => $userId > 0);

        foreach ($enrolledStudents as $rows) {
            $studentUser = $rows->first()?->enrollment?->credentialUser;
            if (! $studentUser instanceof User) {
                continue;
            }
            $summaries = $rows
                ->map(function (CourseEnrollment $row) use ($subsBySection): ?string {
                    $sub = $subsBySection->get((int) $row->section_id);
                    if (! $sub instanceof FacultySubstitution) {
                        return null;
                    }
                    $subFac = $sub->substituteFaculty;
                    $subName = $subFac instanceof User ? (string) $subFac->name : 'Substitute';

                    return $this->substitutionClassSummary($sub)." (Sub: {$subName}, {$sub->dateRangeLabel()})";
                })
                ->filter()
                ->unique()
                ->implode('; ');
            if ($summaries !== '') {
                $this->sendBellNotification(
                    recipient: $studentUser,
                    title: 'Temporary substitute instructor notice',
                    body: "Substitute coverage scheduled: {$summaries}.",
                    url: $studentScheduleUrl,
                    actionLabel: 'Open Class Schedule',
                    workspaceContext: 'student',
                );
            }
        }
    }

    private function notifySubstitutionEnded(FacultySubstitution $substitution): void
    {
        $termId = (int) $substitution->term_id;
        $facultyScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => $termId]);
        $studentScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.student.pages.schedule-view');
        $classSummary = $this->substitutionClassSummary($substitution);
        $origFac = $substitution->originalFaculty;
        $origName = $origFac instanceof User ? (string) $origFac->name : 'the original instructor';

        if ($substitution->originalFaculty instanceof User) {
            $this->sendBellNotification(
                recipient: $substitution->originalFaculty,
                title: 'Temporary substitution ended',
                body: "Temporary coverage for {$classSummary} has ended early. You have resumed the class.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        if ($substitution->substituteFaculty instanceof User) {
            $this->sendBellNotification(
                recipient: $substitution->substituteFaculty,
                title: 'Substitute assignment ended',
                body: "Your temporary substitute assignment for {$classSummary} has ended early ({$origName} resumed).",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        $studentUsers = CourseEnrollment::query()
            ->with('enrollment.credentialUser')
            ->where('section_id', $substitution->section_id)
            ->where('status', CourseEnrollment::StatusActive)
            ->where('is_current', true)
            ->get()
            ->map(fn (CourseEnrollment $row): ?User => $row->enrollment?->credentialUser)
            ->filter(fn (?User $user): bool => $user instanceof User)
            ->unique('id');

        foreach ($studentUsers as $studentUser) {
            $this->sendBellNotification(
                recipient: $studentUser,
                title: 'Instructor schedule update',
                body: "Temporary substitution for {$classSummary} has ended. {$origName} has resumed teaching.",
                url: $studentScheduleUrl,
                actionLabel: 'Open Class Schedule',
                workspaceContext: 'student',
            );
        }
    }

    private function notifySubstitutionReplaced(
        FacultySubstitution $previous,
        FacultySubstitution $successor,
        Term $term,
    ): void {
        $facultyScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => $term->id]);
        $studentScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.student.pages.schedule-view');
        $classSummary = $this->substitutionClassSummary($successor);
        $range = $successor->dateRangeLabel();
        $origName = $successor->originalFaculty instanceof User ? (string) $successor->originalFaculty->name : 'assigned instructor';
        $newSubName = $successor->substituteFaculty instanceof User ? (string) $successor->substituteFaculty->name : 'Substitute';

        if ($previous->substituteFaculty instanceof User) {
            $this->sendBellNotification(
                recipient: $previous->substituteFaculty,
                title: 'Substitute assignment ended',
                body: "Your temporary substitute assignment for {$classSummary} ({$range}) has been reassigned to {$newSubName}.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        if ($successor->substituteFaculty instanceof User) {
            $this->sendBellNotification(
                recipient: $successor->substituteFaculty,
                title: 'Substitute teaching assignment',
                body: "You are assigned to substitute for {$origName} ({$range}): {$classSummary}.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        if ($successor->originalFaculty instanceof User) {
            $this->sendBellNotification(
                recipient: $successor->originalFaculty,
                title: 'Temporary substitute updated',
                body: "Substitute coverage for {$classSummary} ({$range}) was updated to {$newSubName}.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        $studentUsers = CourseEnrollment::query()
            ->with('enrollment.credentialUser')
            ->where('section_id', $successor->section_id)
            ->where('status', CourseEnrollment::StatusActive)
            ->where('is_current', true)
            ->get()
            ->map(fn (CourseEnrollment $row): ?User => $row->enrollment?->credentialUser)
            ->filter(fn (?User $user): bool => $user instanceof User)
            ->unique('id');

        foreach ($studentUsers as $studentUser) {
            $this->sendBellNotification(
                recipient: $studentUser,
                title: 'Temporary substitute instructor notice',
                body: "Updated substitute for {$classSummary} ({$range}): {$newSubName}.",
                url: $studentScheduleUrl,
                actionLabel: 'Open Class Schedule',
                workspaceContext: 'student',
            );
        }
    }

    private function notifySubstitutionEndedByRevision(FacultySubstitution $substitution, string $changeType): void
    {
        $termId = (int) $substitution->term_id;
        $facultyScheduleUrl = WorkspaceNotificationMeta::relativeUrl('filament.admin.pages.faculty-schedule', ['termId' => $termId]);
        $classSummary = $this->substitutionClassSummary($substitution);
        $cause = $changeType === ScheduleRevisionEvent::ChangeSectionCancellation
            ? 'the class was cancelled'
            : 'the class was officially reassigned';

        if ($substitution->substituteFaculty instanceof User) {
            $this->sendBellNotification(
                recipient: $substitution->substituteFaculty,
                title: 'Substitute assignment ended',
                body: "Your temporary substitute coverage for {$classSummary} ({$substitution->dateRangeLabel()}) has ended because {$cause}.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }

        if ($substitution->originalFaculty instanceof User) {
            $this->sendBellNotification(
                recipient: $substitution->originalFaculty,
                title: 'Temporary substitution ended',
                body: "Temporary coverage for {$classSummary} ({$substitution->dateRangeLabel()}) has ended because {$cause}.",
                url: $facultyScheduleUrl,
                actionLabel: 'Open My Schedule',
                workspaceContext: User::StaffRoleFaculty,
                category: WorkspaceNotificationMeta::CategoryFacultySchedule,
            );
        }
    }

    private function sendBellNotification(
        User $recipient,
        string $title,
        string $body,
        ?string $url,
        string $actionLabel,
        string $workspaceContext,
        ?string $category = null,
    ): void {
        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->warning();

        if ($url !== null) {
            $notification->actions([
                Action::make('openSchedule')
                    ->label($actionLabel)
                    ->url($url),
            ]);
        }

        WorkspaceNotificationMeta::tag($notification, $workspaceContext, $category)
            ->sendToDatabase($recipient);
    }

    private function substitutionClassSummary(FacultySubstitution $substitution): string
    {
        $section = $substitution->section;
        $spec = null;
        if ($section instanceof Section) {
            $spec = $section->courseRevision;
            if (! $spec instanceof CourseSpecification && $section->termOffering instanceof TermOffering) {
                $spec = $section->termOffering->courseSpecification();
            }
        }
        $course = $spec?->course;
        $courseCode = $course instanceof Course ? (string) $course->code : 'Class';
        $sectionCode = $section instanceof Section ? (string) $section->code : '#'.$substitution->section_id;

        return "{$courseCode} ({$sectionCode})";
    }

    /**
     * @return Collection<int, PublishedTimetableMeeting>
     */
    private function versionMeetings(PublishedTimetableVersion $version): Collection
    {
        return PublishedTimetableMeeting::query()
            ->where('published_timetable_version_id', $version->id)
            ->with([
                'classOffering.courseRevision.course',
                'schedulingDemand.courseComponent.courseSpecification.course',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
            ])
            ->get();
    }

    /**
     * Return the distinct ISO weekdays (1 = Monday .. 7 = Sunday) occurring within [$startsOn, $endsOn].
     * Returns null when no date range is provided (all weekdays apply).
     *
     * @return list<int>|null
     */
    private function activeIsoWeekdays(?CarbonImmutable $startsOn, ?CarbonImmutable $endsOn): ?array
    {
        if ($startsOn === null || $endsOn === null) {
            return null;
        }

        $start = $startsOn->startOfDay();
        $end = $endsOn->startOfDay();

        if ($end->lt($start)) {
            return [];
        }

        if ($start->addDays(6)->lte($end)) {
            return [1, 2, 3, 4, 5, 6, 7];
        }

        $weekdays = [];
        for ($cursor = $start; $cursor->lte($end); $cursor = $cursor->addDay()) {
            $weekdays[] = $cursor->dayOfWeekIso;
        }

        return array_values(array_unique($weekdays));
    }

    /**
     * Return the ISO weekdays occurring in the intersection of [$startsOn, $endsOn] and [$otherStartsOn, $otherEndsOn].
     *
     * @return list<int>|null
     */
    private function overlappingIsoWeekdays(
        ?CarbonImmutable $startsOn,
        ?CarbonImmutable $endsOn,
        CarbonImmutable $otherStartsOn,
        CarbonImmutable $otherEndsOn,
    ): ?array {
        if ($startsOn === null || $endsOn === null) {
            return $this->activeIsoWeekdays($otherStartsOn, $otherEndsOn);
        }

        $startA = $startsOn->startOfDay();
        $endA = $endsOn->startOfDay();
        $startB = $otherStartsOn->startOfDay();
        $endB = $otherEndsOn->startOfDay();

        $overlapStart = $startA->gt($startB) ? $startA : $startB;
        $overlapEnd = $endA->lt($endB) ? $endA : $endB;

        return $this->activeIsoWeekdays($overlapStart, $overlapEnd);
    }

    /**
     * Filter published meetings to those whose day_of_week occurs within $activeWeekdays (or all when null),
     * ordered deterministically by day_of_week and starts_at.
     *
     * @param  Collection<int, PublishedTimetableMeeting>  $meetings
     * @param  list<int>|null  $activeWeekdays
     * @return Collection<int, PublishedTimetableMeeting>
     */
    private function filterMeetingsToActiveWeekdays(Collection $meetings, ?array $activeWeekdays): Collection
    {
        return $meetings
            ->when(
                $activeWeekdays !== null,
                fn (Collection $items): Collection => $items->filter(
                    fn (PublishedTimetableMeeting $meeting): bool => in_array((int) $meeting->day_of_week, $activeWeekdays, true),
                ),
            )
            ->sortBy([
                fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->day_of_week,
                fn (PublishedTimetableMeeting $meeting): string => (string) $meeting->starts_at,
            ])
            ->values();
    }

    /**
     * Inspect whether a candidate substitute conflicts with any active target meeting on base classes or overlapping temporary substitutions.
     *
     * @param  Collection<int, PublishedTimetableMeeting>  $activeSectionMeetings
     * @param  Collection<int, PublishedTimetableMeeting>  $candidateBaseMeetings
     * @param  Collection<int, FacultySubstitution>  $overlappingSubstitutions
     * @param  Collection<int, Collection<int, PublishedTimetableMeeting>>  $meetingsBySection
     * @return array{type: 'base'|'substitution', target_meeting: PublishedTimetableMeeting, conflict_meeting: PublishedTimetableMeeting, substitution: FacultySubstitution|null}|null
     */
    private function firstCandidateConflict(
        int $candidateFacultyId,
        Collection $activeSectionMeetings,
        Collection $candidateBaseMeetings,
        Collection $overlappingSubstitutions,
        Collection $meetingsBySection,
        ?CarbonImmutable $startsOn,
        ?CarbonImmutable $endsOn,
    ): ?array {
        if ($activeSectionMeetings->isEmpty()) {
            return null;
        }

        $candidateSubs = $overlappingSubstitutions
            ->filter(fn (FacultySubstitution $sub): bool => (int) $sub->substitute_faculty_user_id === $candidateFacultyId)
            ->values();

        foreach ($activeSectionMeetings as $targetMeeting) {
            $baseConflict = $this->firstOverlappingMeeting($targetMeeting, $candidateBaseMeetings);
            if ($baseConflict instanceof PublishedTimetableMeeting) {
                return [
                    'type' => 'base',
                    'target_meeting' => $targetMeeting,
                    'conflict_meeting' => $baseConflict,
                    'substitution' => null,
                ];
            }

            foreach ($candidateSubs as $otherSub) {
                $subOverlapWeekdays = $this->overlappingIsoWeekdays(
                    $startsOn,
                    $endsOn,
                    $otherSub->starts_on,
                    $otherSub->ends_on,
                );

                if ($subOverlapWeekdays !== null && ! in_array((int) $targetMeeting->day_of_week, $subOverlapWeekdays, true)) {
                    continue;
                }

                $otherSubMeetings = $meetingsBySection->get((int) $otherSub->section_id, collect());
                $subConflict = $this->firstOverlappingMeeting($targetMeeting, $otherSubMeetings);
                if ($subConflict instanceof PublishedTimetableMeeting) {
                    return [
                        'type' => 'substitution',
                        'target_meeting' => $targetMeeting,
                        'conflict_meeting' => $subConflict,
                        'substitution' => $otherSub,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param  array{type: 'base'|'substitution', target_meeting: PublishedTimetableMeeting, conflict_meeting: PublishedTimetableMeeting, substitution: FacultySubstitution|null}  $conflict
     */
    private function formatConflictReason(array $conflict): string
    {
        $conflictMeeting = $conflict['conflict_meeting'];
        $slot = $this->compactSlotLabel($conflictMeeting);
        $conflictClass = $this->meetingClassLabel($conflictMeeting);

        if ($conflict['type'] === 'substitution' && $conflict['substitution'] instanceof FacultySubstitution) {
            return "conflicts {$slot} with {$conflictClass} (temp sub {$conflict['substitution']->dateRangeLabel()})";
        }

        return "conflicts {$slot} with {$conflictClass}";
    }

    /**
     * @param  list<int>  $sectionIds
     * @param  Collection<int, Collection<int, PublishedTimetableMeeting>>  $meetingsBySection
     */
    private function creditUnitsForSectionIds(array $sectionIds, Collection $meetingsBySection): float
    {
        $units = 0.0;
        foreach (array_values(array_unique($sectionIds)) as $sectionId) {
            $first = $meetingsBySection->get($sectionId, collect())->first();
            if ($first instanceof PublishedTimetableMeeting) {
                $units += $this->sectionCreditUnits($first);
            }
        }

        return round($units, 2);
    }

    /**
     * @param  Collection<int, PublishedTimetableMeeting>  $candidates
     */
    private function firstOverlappingMeeting(PublishedTimetableMeeting $target, Collection $candidates): ?PublishedTimetableMeeting
    {
        $targetStart = FacultyAvailabilityDeclaration::clockToMinutes((string) $target->starts_at);
        $targetEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) $target->ends_at);
        if ($targetStart === null || $targetEnd === null) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if ((int) $candidate->day_of_week !== (int) $target->day_of_week) {
                continue;
            }
            $candStart = FacultyAvailabilityDeclaration::clockToMinutes((string) $candidate->starts_at);
            $candEnd = FacultyAvailabilityDeclaration::clockToMinutes((string) $candidate->ends_at);
            if ($candStart === null || $candEnd === null) {
                continue;
            }

            if ($targetStart < $candEnd && $candStart < $targetEnd) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, PublishedTimetableMeeting>  $versionMeetings
     */
    private function currentPublishedUnitsForFaculty(int $facultyId, Collection $versionMeetings): float
    {
        $unitsBySection = [];
        foreach ($versionMeetings as $meeting) {
            if ((int) $meeting->faculty_user_id !== $facultyId) {
                continue;
            }
            $secId = (int) $meeting->section_id;
            $units = $this->sectionCreditUnits($meeting);
            $unitsBySection[$secId] = max((float) ($unitsBySection[$secId] ?? 0.0), $units);
        }

        return round(array_sum($unitsBySection), 2);
    }

    private function sectionCreditUnits(?PublishedTimetableMeeting $meeting): float
    {
        if (! $meeting instanceof PublishedTimetableMeeting) {
            return 0.0;
        }

        $spec = $this->meetingCourseSpecification($meeting);

        return $spec instanceof CourseSpecification
            ? round(max(0.0, (float) $spec->credit_units), 2)
            : 0.0;
    }

    private function meetingCourseId(?PublishedTimetableMeeting $meeting): ?int
    {
        if (! $meeting instanceof PublishedTimetableMeeting) {
            return null;
        }

        $spec = $this->meetingCourseSpecification($meeting);

        return $spec instanceof CourseSpecification ? (int) $spec->course_id : null;
    }

    private function meetingClassLabel(?PublishedTimetableMeeting $meeting): string
    {
        if (! $meeting instanceof PublishedTimetableMeeting) {
            return 'Class';
        }

        $spec = $this->meetingCourseSpecification($meeting);
        $course = $spec?->course;
        $code = $course instanceof Course ? (string) $course->code : 'Subject';
        $section = $meeting->classOffering;
        $sectionCode = $section instanceof Section ? (string) $section->code : '#'.$meeting->section_id;

        return "{$code} ({$sectionCode})";
    }

    private function meetingCourseSpecification(PublishedTimetableMeeting $meeting): ?CourseSpecification
    {
        $fromComponent = $meeting->schedulingDemand?->courseComponent?->courseSpecification;
        if ($fromComponent instanceof CourseSpecification) {
            return $fromComponent;
        }

        $fromSection = $meeting->classOffering?->courseRevision;
        if ($fromSection instanceof CourseSpecification) {
            return $fromSection;
        }

        return $meeting->schedulingDemand?->termOffering?->courseSpecification();
    }

    private function compactSlotLabel(PublishedTimetableMeeting $meeting): string
    {
        $dayName = SectionMeeting::dayOptions()[(int) $meeting->day_of_week] ?? 'Day '.$meeting->day_of_week;
        $day = substr($dayName, 0, 3);

        try {
            $start = CarbonImmutable::parse((string) $meeting->starts_at);
            $end = CarbonImmutable::parse((string) $meeting->ends_at);

            $timeRange = $start->format('A') === $end->format('A')
                ? $start->format('g:i').'–'.$end->format('g:i A')
                : $start->format('g:i A').'–'.$end->format('g:i A');
        } catch (\Throwable) {
            $timeRange = substr((string) $meeting->starts_at, 0, 5).'–'.substr((string) $meeting->ends_at, 0, 5);
        }

        return "{$day} {$timeRange}";
    }

    private function meetingSlotLabel(PublishedTimetableMeeting $meeting): string
    {
        $day = SectionMeeting::dayOptions()[(int) $meeting->day_of_week] ?? 'Day '.$meeting->day_of_week;

        return "{$day} ".substr((string) $meeting->starts_at, 0, 5).'–'.substr((string) $meeting->ends_at, 0, 5);
    }

    private function formatUnits(float $units): string
    {
        $formatted = number_format($units, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }
}
