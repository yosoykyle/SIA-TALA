<?php

namespace App\Actions\Scheduling;

use App\Models\Course;
use App\Models\CourseSpecification;
use App\Models\FacultyTermLoadOverride;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Support\RoomEquipment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class OfficialTimetableImpactGuard
{
    /**
     * Canonical published timetable meetings for active/non-closed terms, or one specific term.
     *
     * @return Builder<PublishedTimetableMeeting>
     */
    public static function officialMeetingsQuery(?int $termId = null): Builder
    {
        return PublishedTimetableMeeting::query()
            ->whereHas('timetableVersion', function (Builder $query) use ($termId): void {
                $query->where('state', PublishedTimetableVersion::StatePublished);

                if ($termId !== null) {
                    $query->where('term_id', $termId);
                } else {
                    $query->whereHas('term', fn (Builder $termQuery): Builder => $termQuery->where('state', '!=', Term::StateClosed));
                }
            });
    }

    /**
     * Fallback query strictly for legacy published runs that lack a PublishedTimetableVersion row.
     *
     * @return Builder<SectionMeeting>
     */
    public static function legacyOfficialSectionMeetingsQuery(?int $termId = null): Builder
    {
        return SectionMeeting::query()
            ->activeOfficial()
            ->whereNull('published_timetable_version_id')
            ->whereHas('scheduleRun', function (Builder $query) use ($termId): void {
                $query->where('status', ScheduleGenerationRun::StatusPublished)
                    ->whereDoesntHave('timetableVersions');

                if ($termId !== null) {
                    $query->where('term_id', $termId);
                } else {
                    $query->whereHas('term', fn (Builder $termQuery): Builder => $termQuery->where('state', '!=', Term::StateClosed));
                }
            })
            ->whereHas('scheduleRun.term', function (Builder $termQuery): void {
                $termQuery->whereDoesntHave('timetableVersions', function (Builder $versionQuery): void {
                    $versionQuery->where('state', PublishedTimetableVersion::StatePublished);
                });
            });
    }

    public function roomHasActiveOfficialMeetings(int $roomId, ?int $termId = null): bool
    {
        if (self::officialMeetingsQuery($termId)->where('room_id', $roomId)->exists()) {
            return true;
        }

        return self::legacyOfficialSectionMeetingsQuery($termId)->where('room_id', $roomId)->exists();
    }

    /**
     * Validate proposed changes to a room against all active official published meetings.
     *
     * @param  array<int, mixed>  $newFeatureNames
     * @return list<string>
     */
    public function validateRoomChange(
        Room $room,
        string $newType,
        int $newCapacity,
        array $newFeatureNames,
        bool $newIsActive,
    ): array {
        return array_values($this->validateRoomChangeByField(
            $room,
            $newType,
            $newCapacity,
            $newFeatureNames,
            $newIsActive,
        ));
    }

    /**
     * Validate proposed changes to a room, keyed by logical form field.
     *
     * @param  array<int, mixed>  $newFeatureNames
     * @return array<string, string>
     */
    public function validateRoomChangeByField(
        Room $room,
        string $newType,
        int $newCapacity,
        array $newFeatureNames,
        bool $newIsActive,
    ): array {
        $impacts = $this->roomImpacts($room);
        if ($impacts->isEmpty()) {
            return [];
        }

        $summary = $this->formatRoomImpactSummary($impacts);
        $guidance = 'Update the published schedule via Timetable → Revise official schedule first.';
        $errors = [];

        if (! $newIsActive) {
            $errors['is_active'] = "Cannot deactivate {$room->code} while assigned to active official classes ({$summary}). {$guidance}";
        }

        $typeConflict = $impacts->contains(fn (array $impact): bool => $newType !== $impact['requiredType']);
        if ($typeConflict) {
            $errors['room_type'] = "Cannot change room type for {$room->code} while assigned to active official classes ({$summary}). {$guidance}";
        }

        $maxRequiredSeats = (int) ($impacts->max('expectedCount') ?? 0);
        if ($maxRequiredSeats > 0 && $newCapacity < $maxRequiredSeats) {
            $errors['capacity'] = "Cannot reduce {$room->code} capacity below {$maxRequiredSeats} seats while assigned to active official classes ({$summary}). {$guidance}";
        }

        $submittedKeys = RoomEquipment::mergeFeatureKeys($newFeatureNames);
        $submittedLookup = array_flip($submittedKeys);
        $missingFeatureKeys = [];
        $featureConflictImpacts = collect();

        foreach ($impacts as $impact) {
            $requiredKeys = $impact['requiredFeatureKeys'];
            if ($requiredKeys === []) {
                continue;
            }

            $meetingMissing = false;
            foreach ($requiredKeys as $normalizedKey) {
                if (isset($submittedLookup[$normalizedKey])) {
                    continue;
                }

                $missingFeatureKeys[$normalizedKey] = $normalizedKey;
                $meetingMissing = true;
            }

            if ($meetingMissing) {
                $featureConflictImpacts->push($impact);
            }
        }

        if ($missingFeatureKeys !== []) {
            $removedLabels = collect($missingFeatureKeys)
                ->map(fn (string $key): string => RoomEquipment::label($key))
                ->implode(', ');
            $affectedSummary = $this->formatRoomImpactSummary($featureConflictImpacts);
            $errors['features'] = "Cannot remove required equipment ({$removedLabels}) from {$room->code} while assigned to active official classes ({$affectedSummary}). {$guidance}";
        }

        return $errors;
    }

    public function facultyQualificationRemovalError(int $facultyUserId, int $courseId): ?string
    {
        $publishedMeetings = self::officialMeetingsQuery()
            ->where('faculty_user_id', $facultyUserId)
            ->with([
                'timetableVersion.term',
                'classOffering.courseRevision.course',
                'classOffering.termOffering.curriculumEntry.courseSpecification.course',
                'schedulingDemand.courseComponent.courseSpecification.course',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
                'schedulingDemand.sectionDeliveryGroup.section.courseRevision.course',
            ])
            ->get();

        $legacyMeetings = self::legacyOfficialSectionMeetingsQuery()
            ->where('faculty_user_id', $facultyUserId)
            ->with([
                'scheduleRun.term',
                'schedulingDemand.sectionDeliveryGroup.section.courseRevision.course',
                'schedulingDemand.courseComponent.courseSpecification.course',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
            ])
            ->get();

        $blockedCourseCode = null;
        $refs = [];

        foreach ($publishedMeetings as $meeting) {
            $demand = $meeting->schedulingDemand;
            $section = $meeting->classOffering ?? $demand?->sectionDeliveryGroup?->section;
            $course = $section?->courseRevision?->course
                ?? $demand?->courseComponent?->courseSpecification?->course
                ?? $demand?->termOffering?->curriculumEntry?->courseSpecification?->course
                ?? $section?->termOffering?->curriculumEntry?->courseSpecification?->course;

            if (! $course instanceof Course || (int) $course->id !== $courseId) {
                continue;
            }

            $blockedCourseCode ??= (string) $course->code;
            $termLabel = (string) ($meeting->timetableVersion?->term?->label
                ?: ($meeting->timetableVersion?->term?->typeLabel() ?? 'Active term'));
            $sectionCode = (string) ($section?->class_reference ?: $section?->code ?: $course->code);
            $refs[] = "{$termLabel} ({$sectionCode})";
        }

        foreach ($legacyMeetings as $meeting) {
            $demand = $meeting->schedulingDemand;
            $section = $demand?->sectionDeliveryGroup?->section;
            $course = $section?->courseRevision?->course
                ?? $demand?->courseComponent?->courseSpecification?->course
                ?? $demand?->termOffering?->curriculumEntry?->courseSpecification?->course;

            if (! $course instanceof Course || (int) $course->id !== $courseId) {
                continue;
            }

            $blockedCourseCode ??= (string) $course->code;
            $termLabel = (string) ($meeting->scheduleRun?->term?->label
                ?: ($meeting->scheduleRun?->term?->typeLabel() ?? 'Active term'));
            $sectionCode = (string) ($section?->class_reference ?: $section?->code ?: $course->code);
            $refs[] = "{$termLabel} ({$sectionCode})";
        }

        if ($refs === []) {
            return null;
        }

        $details = implode(', ', array_values(array_unique($refs)));

        return "Cannot remove qualified subject {$blockedCourseCode} while assigned to active official classes ({$details}). Update the published schedule via Timetable → Revise official schedule first.";
    }

    public function termDefaultMaxUnitsReductionError(Term $term, float $newMaxUnits): ?string
    {
        $oldDefaultMaxUnits = (float) ($term->default_max_units ?? 24);
        if ($newMaxUnits + 0.0001 >= $oldDefaultMaxUnits) {
            return null;
        }

        $publishedMeetings = self::officialMeetingsQuery((int) $term->id)
            ->whereNotNull('faculty_user_id')
            ->with([
                'classOffering.courseRevision',
                'classOffering.termOffering.curriculumEntry.courseSpecification',
                'schedulingDemand.courseComponent.courseSpecification',
                'schedulingDemand.sectionDeliveryGroup.section.courseRevision',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification',
            ])
            ->get();

        $legacyMeetings = $publishedMeetings->isEmpty()
            ? self::legacyOfficialSectionMeetingsQuery((int) $term->id)
                ->whereNotNull('faculty_user_id')
                ->with([
                    'schedulingDemand.courseComponent.courseSpecification',
                    'schedulingDemand.sectionDeliveryGroup.section.courseRevision',
                    'schedulingDemand.termOffering.curriculumEntry.courseSpecification',
                ])
                ->get()
            : collect();

        if ($publishedMeetings->isEmpty() && $legacyMeetings->isEmpty()) {
            return null;
        }

        $facultyIdsWithActiveOverride = FacultyTermLoadOverride::query()
            ->where('term_id', $term->id)
            ->where('is_active', true)
            ->pluck('faculty_user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $maxAssignedUnitsWithoutOverride = 0.0;

        $accumulateMeetings = function (Collection $meetings) use ($facultyIdsWithActiveOverride, &$maxAssignedUnitsWithoutOverride): void {
            foreach ($meetings->groupBy('faculty_user_id') as $facultyId => $facultyMeetings) {
                if (in_array((int) $facultyId, $facultyIdsWithActiveOverride, true)) {
                    continue;
                }

                $countedKeys = [];
                $facultyUnits = 0.0;

                foreach ($facultyMeetings as $meeting) {
                    $demand = $meeting->schedulingDemand;
                    $section = $meeting instanceof PublishedTimetableMeeting
                        ? ($meeting->classOffering ?? $demand?->sectionDeliveryGroup?->section)
                        : $demand?->sectionDeliveryGroup?->section;

                    $sectionId = $meeting instanceof PublishedTimetableMeeting
                        ? (int) $meeting->section_id
                        : ($section?->id !== null ? (int) $section->id : null);

                    $unitKey = $sectionId !== null && $sectionId > 0
                        ? 'section:'.$sectionId
                        : ($demand instanceof SchedulingDemand ? 'demand:'.$demand->id : 'meeting:'.$meeting->id);

                    if (isset($countedKeys[$unitKey])) {
                        continue;
                    }
                    $countedKeys[$unitKey] = true;

                    $creditUnits = $section?->courseRevision?->credit_units
                        ?? $demand?->courseComponent?->courseSpecification?->credit_units
                        ?? $demand?->termOffering?->curriculumEntry?->courseSpecification?->credit_units
                        ?? $section?->termOffering?->curriculumEntry?->courseSpecification?->credit_units
                        ?? 0;

                    $facultyUnits += (float) $creditUnits;
                }

                if ($facultyUnits > $maxAssignedUnitsWithoutOverride) {
                    $maxAssignedUnitsWithoutOverride = $facultyUnits;
                }
            }
        };

        $accumulateMeetings($publishedMeetings->isNotEmpty() ? $publishedMeetings : $legacyMeetings);

        if ($maxAssignedUnitsWithoutOverride <= $newMaxUnits + 0.0001) {
            return null;
        }

        $minRequired = rtrim(rtrim(number_format($maxAssignedUnitsWithoutOverride, 2, '.', ''), '0'), '.');

        return "Cannot lower default maximum teaching units below {$minRequired} units because at least one faculty member without an individual load override is already assigned {$minRequired} units on the published timetable.";
    }

    /**
     * @return Collection<int, array{
     *     termLabel: string,
     *     classLabel: string,
     *     requiredType: string,
     *     expectedCount: int,
     *     requiredFeatureKeys: list<string>,
     * }>
     */
    private function roomImpacts(Room $room): Collection
    {
        $publishedImpacts = self::officialMeetingsQuery()
            ->where('room_id', $room->id)
            ->with([
                'timetableVersion.term',
                'classOffering.cohorts',
                'classOffering.deliveryGroups',
                'classOffering.termOffering.curriculumEntry.courseSpecification.course',
                'classOffering.termOffering.curriculumEntry.courseSpecification.components',
                'classOffering.courseRevision.course',
                'classOffering.courseRevision.components',
                'schedulingDemand.sectionDeliveryGroup.section.cohorts',
                'schedulingDemand.sectionDeliveryGroup.section.deliveryGroups',
                'schedulingDemand.sectionDeliveryGroup.section.termOffering',
                'schedulingDemand.courseComponent',
                'schedulingDemand.termOffering.term',
            ])
            ->get()
            ->map(function (PublishedTimetableMeeting $meeting) use ($room): array {
                $demand = $meeting->schedulingDemand;
                $section = $meeting->classOffering ?? $demand?->sectionDeliveryGroup?->section;
                $spec = $section?->courseRevision
                    ?? $section?->termOffering?->curriculumEntry?->courseSpecification
                    ?? $demand?->termOffering?->curriculumEntry?->courseSpecification;
                $courseCode = $spec?->course?->code;
                $sectionCode = $section?->class_reference ?: $section?->code;
                $classLabel = collect([$courseCode, $sectionCode])->filter()->implode(' · ') ?: 'Section #'.$meeting->section_id;

                return [
                    'termLabel' => (string) ($meeting->timetableVersion?->term?->label ?? $demand?->termOffering?->term?->label ?? 'Active term'),
                    'classLabel' => $classLabel,
                    'requiredType' => $this->resolveDemandRequiredRoomType($demand)
                        ?? $this->resolveSpecFallbackRoomType($spec, (string) $room->room_type),
                    'expectedCount' => $this->meetingExpectedCount($demand, $section),
                    'requiredFeatureKeys' => $this->meetingRequiredFeatureKeys($demand, $spec, (string) $room->room_type),
                ];
            });

        $legacyImpacts = self::legacyOfficialSectionMeetingsQuery()
            ->where('room_id', $room->id)
            ->with([
                'scheduleRun.term',
                'schedulingDemand.sectionDeliveryGroup.section.cohorts',
                'schedulingDemand.sectionDeliveryGroup.section.deliveryGroups',
                'schedulingDemand.sectionDeliveryGroup.section.termOffering',
                'schedulingDemand.sectionDeliveryGroup.section.courseRevision.course',
                'schedulingDemand.sectionDeliveryGroup.section.courseRevision.components',
                'schedulingDemand.termOffering.term',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.components',
                'schedulingDemand.courseComponent',
            ])
            ->get()
            ->map(function (SectionMeeting $meeting) use ($room): array {
                $demand = $meeting->schedulingDemand;
                $section = $demand?->sectionDeliveryGroup?->section;
                $spec = $section?->courseRevision
                    ?? $section?->termOffering?->curriculumEntry?->courseSpecification
                    ?? $demand?->termOffering?->curriculumEntry?->courseSpecification;

                return [
                    'termLabel' => (string) ($meeting->scheduleRun?->term?->label ?? $demand?->termOffering?->term?->label ?? 'Active term'),
                    'classLabel' => (string) ($section?->class_reference ?: $section?->code ?: 'Class'),
                    'requiredType' => $this->resolveDemandRequiredRoomType($demand)
                        ?? $this->resolveSpecFallbackRoomType($spec, (string) $room->room_type),
                    'expectedCount' => $this->meetingExpectedCount($demand, $section),
                    'requiredFeatureKeys' => $this->meetingRequiredFeatureKeys($demand, $spec, (string) $room->room_type),
                ];
            });

        return $publishedImpacts->concat($legacyImpacts)->values();
    }

    private function resolveDemandRequiredRoomType(?SchedulingDemand $demand): ?string
    {
        $component = $demand?->courseComponent;
        $offering = $demand?->termOffering;

        if ($component !== null && $offering !== null) {
            return GenerateSchedulingDemand::resolveRoomType($offering->room_type_override, $component);
        }

        if ($component !== null && filled($component->room_type_default)) {
            return (string) $component->room_type_default;
        }

        $snapshotType = $demand?->source_snapshot['room_type_requirement'] ?? null;

        return filled($snapshotType) ? (string) $snapshotType : null;
    }

    private function resolveSpecFallbackRoomType(?CourseSpecification $spec, string $defaultRoomType): string
    {
        if ($spec instanceof CourseSpecification && $spec->components->count() === 1) {
            $componentRoomType = $spec->components->first()?->room_type_default;
            if (filled($componentRoomType)) {
                return (string) $componentRoomType;
            }
        }

        return $defaultRoomType;
    }

    private function meetingExpectedCount(?SchedulingDemand $demand, ?Section $section): int
    {
        $demandGroup = $demand?->sectionDeliveryGroup;
        if ($demandGroup instanceof SectionDeliveryGroup) {
            return max(0, (int) $demandGroup->expected_count);
        }

        if (! $section instanceof Section) {
            return 0;
        }

        $activeGroups = $section->deliveryGroups
            ->whereNotIn('state', [SectionDeliveryGroup::StateClosed, SectionDeliveryGroup::StateCancelled]);

        if ($activeGroups->isNotEmpty()) {
            return max(0, (int) $activeGroups->max('expected_count'));
        }

        if ($section->cohorts->isNotEmpty()) {
            return max(0, (int) $section->cohorts->sum('pivot.expected_count'));
        }

        return max(0, (int) ($section->termOffering?->expected_count ?? $section->capacity ?? 0));
    }

    /**
     * @return list<string>
     */
    private function meetingRequiredFeatureKeys(?SchedulingDemand $demand, ?CourseSpecification $spec, string $roomType): array
    {
        $snapshotKeys = data_get($demand?->source_snapshot, 'required_room_feature_keys');

        if (is_array($snapshotKeys)) {
            return RoomEquipment::mergeFeatureKeys($snapshotKeys);
        }

        if ($demand?->courseComponent !== null) {
            return RoomEquipment::mergeFeatureKeys($demand->courseComponent->required_room_feature_keys ?? []);
        }

        if ($spec instanceof CourseSpecification) {
            if ($spec->components->count() === 1) {
                return RoomEquipment::mergeFeatureKeys($spec->components->first()?->required_room_feature_keys ?? []);
            }

            $matching = $spec->components->where('room_type_default', $roomType);
            if ($matching->count() === 1) {
                return RoomEquipment::mergeFeatureKeys($matching->first()?->required_room_feature_keys ?? []);
            }
        }

        return [];
    }

    /**
     * @param  Collection<int, array{termLabel: string, classLabel: string}>  $impacts
     */
    private function formatRoomImpactSummary(Collection $impacts): string
    {
        return $impacts
            ->groupBy('termLabel')
            ->map(function (Collection $termImpacts, string $termLabel): string {
                $sections = $termImpacts
                    ->pluck('classLabel')
                    ->unique()
                    ->implode(', ');

                return "{$termLabel}: {$sections}";
            })
            ->implode('; ');
    }
}
