<?php

namespace App\Actions\Scheduling;

use App\Actions\Grades\ManageTeachingAssignment;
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

            $substituteBaseMeetings = $meetingsByFaculty->get($substituteId, collect());
            foreach ($sectionMeetings as $targetMeeting) {
                $baseConflict = $this->firstOverlappingMeeting($targetMeeting, $substituteBaseMeetings);
                if ($baseConflict instanceof PublishedTimetableMeeting) {
                    throw ValidationException::withMessages([
                        'assignments' => "{$substitute->name} has a timetable conflict on ".$this->meetingSlotLabel($targetMeeting)." with {$this->meetingClassLabel($baseConflict)}.",
                    ]);
                }

                $otherSubSectionIds = $overlappingSubstitutions
                    ->filter(fn (FacultySubstitution $sub): bool => (int) $sub->substitute_faculty_user_id === $substituteId)
                    ->pluck('section_id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values();

                foreach ($otherSubSectionIds as $otherSectionId) {
                    $otherSubMeetings = $meetingsBySection->get($otherSectionId, collect());
                    $subConflict = $this->firstOverlappingMeeting($targetMeeting, $otherSubMeetings);
                    if ($subConflict instanceof PublishedTimetableMeeting) {
                        throw ValidationException::withMessages([
                            'assignments' => "{$substitute->name} is already substituting for {$this->meetingClassLabel($subConflict)} at ".$this->meetingSlotLabel($targetMeeting).' during these dates.',
                        ]);
                    }
                }

                $batchConflict = $this->firstOverlappingMeeting($targetMeeting, collect($batchMeetingsBySubstitute[$substituteId] ?? []));
                if ($batchConflict instanceof PublishedTimetableMeeting) {
                    throw ValidationException::withMessages([
                        'assignments' => "{$substitute->name} cannot cover both {$sectionLabel} and {$this->meetingClassLabel($batchConflict)} at ".$this->meetingSlotLabel($targetMeeting).'.',
                    ]);
                }
            }

            foreach ($sectionMeetings as $targetMeeting) {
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
    ): array {
        $versionMeetings = $this->versionMeetings($version);
        $meetingsBySection = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->section_id);
        $meetingsByFaculty = $versionMeetings->groupBy(fn (PublishedTimetableMeeting $meeting): int => (int) $meeting->faculty_user_id);

        /** @var Collection<int, PublishedTimetableMeeting> $sectionMeetings */
        $sectionMeetings = $meetingsBySection->get($sectionId, collect())
            ->filter(fn (PublishedTimetableMeeting $meeting): bool => (int) $meeting->faculty_user_id === $originalFacultyId)
            ->values();

        if ($sectionMeetings->isEmpty()) {
            return [];
        }

        $courseId = $this->meetingCourseId($sectionMeetings->first());
        if ($courseId === null) {
            return [];
        }

        $qualifiedFaculty = FacultyQualification::query()
            ->active()
            ->where('course_id', $courseId)
            ->where('faculty_user_id', '!=', $originalFacultyId)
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
            return [];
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
                ->overlappingRange($startsOn, $endsOn)
                ->get()
            : collect();

        $sectionUnits = $this->sectionCreditUnits($sectionMeetings->first());
        $options = [];

        foreach ($qualifiedFaculty as $facultyId => $name) {
            $baseMeetings = $meetingsByFaculty->get($facultyId, collect());
            $hasConflict = false;

            foreach ($sectionMeetings as $targetMeeting) {
                if ($this->firstOverlappingMeeting($targetMeeting, $baseMeetings) instanceof PublishedTimetableMeeting) {
                    $hasConflict = true;
                    break;
                }

                $otherSubSectionIds = $overlappingSubs
                    ->filter(fn (FacultySubstitution $sub): bool => (int) $sub->substitute_faculty_user_id === $facultyId)
                    ->pluck('section_id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->unique();

                foreach ($otherSubSectionIds as $otherSectionId) {
                    if ($this->firstOverlappingMeeting($targetMeeting, $meetingsBySection->get($otherSectionId, collect())) instanceof PublishedTimetableMeeting) {
                        $hasConflict = true;
                        break 2;
                    }
                }
            }

            if ($hasConflict) {
                continue;
            }

            $currentUnits = $this->currentPublishedUnitsForFaculty($facultyId, $versionMeetings);
            /** @var FacultyTermLoadOverride|null $override */
            $override = $overrides->get($facultyId);
            $limit = $override instanceof FacultyTermLoadOverride ? round($override->allowedLoadUnits(), 2) : $defaultLimit;
            $projected = round($currentUnits + $sectionUnits, 2);

            if ($limit > 0 && $projected > $limit + 0.0001) {
                $options[$facultyId] = sprintf(
                    '%s (%s / %s units · Overload warning +%s)',
                    $name,
                    $this->formatUnits($currentUnits),
                    $this->formatUnits($limit),
                    $this->formatUnits(round($projected - $limit, 2)),
                );
            } else {
                $remaining = max(0.0, round($limit - $currentUnits, 2));
                $options[$facultyId] = sprintf(
                    '%s (%s / %s units · %s left)',
                    $name,
                    $this->formatUnits($currentUnits),
                    $this->formatUnits($limit),
                    $this->formatUnits($remaining),
                );
            }
        }

        return $options;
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
            $extraUnits = 0.0;
            foreach ($extraSectionIds as $secId) {
                $first = $meetingsBySection->get($secId, collect())->first();
                if ($first instanceof PublishedTimetableMeeting) {
                    $extraUnits += $this->sectionCreditUnits($first);
                }
            }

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
