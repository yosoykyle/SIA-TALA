<?php

namespace App\Support;

use App\Actions\Scheduling\FacultyAvailabilityStatusProjection;
use App\Actions\Scheduling\ReadyTermPlanningProjection;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermResources;
use App\Models\CourseSpecification;
use App\Models\FacultyQualification;
use App\Models\PublishedTimetableVersion;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SchedulingDemand;
use App\Models\Section;
use App\Models\SectionDeliveryGroup;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Models\TermCohort;
use App\Models\TermOffering;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

final class TermPlanningStepState
{
    public const RESOURCE_BLOCKER_CODES = [
        'faculty_qualifications_missing',
        'fixed_faculty_availability_missing',
        'fixed_faculty_cannot_teach',
        'fixed_faculty_no_usable_time',
        'faculty_demand_uncovered',
        'faculty_unit_capacity_exceeded',
        'faculty_hours_exceeded',
        'rooms_unavailable',
        'rooms_unsuitable',
        'room_hours_exceeded',
    ];

    /**
     * Evaluate unified completion and sequential hard-gating state for a Term's 4 planning steps.
     *
     * @param  array<string, mixed>|null  $preloaded
     * @return array{
     *   lifecycle_mode: string,
     *   is_live_or_closed: bool,
     *   calendar_done: bool,
     *   classes_done: bool,
     *   resources_done: bool,
     *   timetable_done: bool,
     *   has_confirmed_class: bool,
     *   has_only_externally_arranged_classes: bool,
     *   all_externally_arranged_opened: bool,
     *   steps: array<string, array{
     *     number: int,
     *     key: string,
     *     nav_key: string,
     *     label: string,
     *     done: bool,
     *     unlocked: bool,
     *     locked: bool,
     *     locked_reason: ?string,
     *     required_step_key: ?string,
     *     required_step_number: ?int,
     *     required_step_label: ?string,
     *     required_step_url: ?string,
     *   }>
     * }
     */
    public static function evaluate(Term $term, bool $readOnly = false, ?array $preloaded = null): array
    {
        $isClosedMode = $term->state === Term::StateClosed;
        $hasPublishedVersion = self::resolveHasPublishedVersion($term, $preloaded);
        $isLiveMode = ! $isClosedMode && $hasPublishedVersion;
        $lifecycleMode = $isClosedMode ? 'closed' : ($isLiveMode ? 'live' : 'draft');
        $isLiveOrClosed = $lifecycleMode !== 'draft';

        $activePackage = self::resolveActivePackage($term, $preloaded);
        $hasActiveCalendar = $activePackage instanceof TermCalendarPackage;
        $hasDraftCalendar = self::resolveHasDraftCalendar($term, $activePackage, $preloaded);
        $calendarDone = $isLiveOrClosed || ($hasActiveCalendar && ! $hasDraftCalendar);

        $cohortCount = self::resolveCohortCount($term, $preloaded);
        $classBreakdown = self::resolveClassBreakdown($term, $activePackage, $preloaded);
        $recordedClassesCount = $classBreakdown['recorded'];
        $confirmedClassesCount = $classBreakdown['confirmed'];
        $contextConfirmedCount = $classBreakdown['context_confirmed'];
        $recurringConfirmedCount = $classBreakdown['recurring_confirmed'];
        $externallyArrangedConfirmedCount = $classBreakdown['externally_arranged_confirmed'];
        $externallyArrangedOpenCount = $classBreakdown['externally_arranged_open'];
        $recurringMissingDemandsCount = $classBreakdown['recurring_missing_demands'];
        $demandsCount = self::resolveDemandsCount($term, $preloaded);
        $unreadyClasses = $isLiveOrClosed ? 0 : max(0, $recordedClassesCount - $contextConfirmedCount);

        $hasConfirmedClass = $confirmedClassesCount >= 1;
        $hasOnlyExternallyArrangedClasses = $recordedClassesCount > 0
            && $unreadyClasses === 0
            && $recurringConfirmedCount === 0
            && $externallyArrangedConfirmedCount > 0;
        $allExternallyArrangedOpened = $hasOnlyExternallyArrangedClasses
            && $externallyArrangedOpenCount === $externallyArrangedConfirmedCount
            && ($hasPublishedVersion || $isClosedMode);

        $classesDone = $isLiveOrClosed || (
            $cohortCount > 0
            && $recordedClassesCount > 0
            && $unreadyClasses === 0
            && ($hasOnlyExternallyArrangedClasses || ($demandsCount > 0 && $recurringMissingDemandsCount === 0))
        );

        $hasRooms = self::resolveHasRooms($preloaded);
        $hasOfferings = self::resolveHasOfferings($term, $preloaded);
        $missingQualificationsCount = self::resolveMissingQualificationsCount($term, $isLiveMode, $preloaded);
        $effectiveMissingQualifications = $isLiveOrClosed ? 0 : $missingQualificationsCount;

        $resourceBlockerCodes = [];
        $totalFaculty = 0;

        if (! $isLiveOrClosed) {
            if ($preloaded !== null && array_key_exists('readiness', $preloaded)) {
                $resourceBlockerCodes = self::extractResourceBlockerCodes($preloaded['readiness']);
            } elseif ($calendarDone && $classesDone && ($hasOnlyExternallyArrangedClasses || $hasRooms) && $effectiveMissingQualifications === 0) {
                $readiness = app(ReadyTermPlanningProjection::class)->forTerm($term);
                $resourceBlockerCodes = self::extractResourceBlockerCodes($readiness);
            }

            if ($preloaded !== null && array_key_exists('availabilityProjection', $preloaded)) {
                $totalFaculty = (int) ($preloaded['availabilityProjection']['total_faculty'] ?? 0);
            } elseif ($calendarDone && $classesDone && ($hasOnlyExternallyArrangedClasses || $hasRooms) && $effectiveMissingQualifications === 0 && $resourceBlockerCodes === [] && ! $hasOfferings) {
                $availabilityProjection = app(FacultyAvailabilityStatusProjection::class)->forTerm($term, includeOfficialAssignments: false);
                $totalFaculty = (int) ($availabilityProjection['total_faculty'] ?? 0);
            }
        }

        $resourcesDone = $isLiveOrClosed || (
            $calendarDone
            && $classesDone
            && ($hasOnlyExternallyArrangedClasses || $hasRooms)
            && $effectiveMissingQualifications === 0
            && $resourceBlockerCodes === []
            && ($hasOnlyExternallyArrangedClasses || $totalFaculty > 0 || $hasOfferings)
        );

        $timetableDone = $hasPublishedVersion || $isClosedMode || $allExternallyArrangedOpened;
        $hasRunsOrPublished = $hasPublishedVersion || self::resolveHasRuns($term, $preloaded);

        $bypassLocks = $readOnly || $isLiveOrClosed;

        $calendarUrl = TermCalendar::getUrl(['termId' => $term->id]);
        $classesUrl = TermClasses::getUrl(['termId' => $term->id]);
        $resourcesUrl = TermResources::getUrl(['termId' => $term->id]);

        $classesUnlocked = $bypassLocks || $calendarDone;
        $resourcesUnlocked = $bypassLocks || ($calendarDone && $classesDone);
        $timetableUnlocked = $bypassLocks || $hasRunsOrPublished || (
            $calendarDone
            && $classesDone
            && $resourcesDone
        );

        $classesStep = [
            'number' => 2,
            'key' => 'classes',
            'nav_key' => 'classes',
            'label' => 'Sections & classes',
            'done' => $classesDone,
            'unlocked' => $classesUnlocked,
            'locked' => ! $classesUnlocked,
            'locked_reason' => $classesUnlocked
                ? null
                : ($hasDraftCalendar
                    ? 'Activate the pending term calendar draft first before setting up student sections and classes.'
                    : 'Activate the term calendar first before setting up student sections and classes.'),
            'required_step_key' => $classesUnlocked ? null : 'calendar',
            'required_step_number' => $classesUnlocked ? null : 1,
            'required_step_label' => $classesUnlocked ? null : '1. Calendar',
            'required_step_url' => $classesUnlocked ? null : $calendarUrl,
        ];

        $resourcesRequiredIsCalendar = ! $calendarDone;
        $resourcesStep = [
            'number' => 3,
            'key' => 'resources',
            'nav_key' => 'resources',
            'label' => 'Faculty & rooms',
            'done' => $resourcesDone,
            'unlocked' => $resourcesUnlocked,
            'locked' => ! $resourcesUnlocked,
            'locked_reason' => $resourcesUnlocked
                ? null
                : ($resourcesRequiredIsCalendar
                    ? ($hasDraftCalendar
                        ? 'Activate the pending term calendar draft first before assigning faculty and rooms.'
                        : 'Activate the term calendar first before assigning faculty and rooms.')
                    : 'Finish confirming all student sections, classes, and weekly meeting requirements before assigning faculty and rooms.'),
            'required_step_key' => $resourcesUnlocked ? null : ($resourcesRequiredIsCalendar ? 'calendar' : 'classes'),
            'required_step_number' => $resourcesUnlocked ? null : ($resourcesRequiredIsCalendar ? 1 : 2),
            'required_step_label' => $resourcesUnlocked ? null : ($resourcesRequiredIsCalendar ? '1. Calendar' : '2. Sections & classes'),
            'required_step_url' => $resourcesUnlocked ? null : ($resourcesRequiredIsCalendar ? $calendarUrl : $classesUrl),
        ];

        if ($timetableUnlocked) {
            $timetableLockedReason = null;
            $timetableRequiredKey = null;
            $timetableRequiredNumber = null;
            $timetableRequiredLabel = null;
            $timetableRequiredUrl = null;
        } elseif (! $calendarDone) {
            $timetableLockedReason = $hasDraftCalendar
                ? 'Activate the pending term calendar draft first before opening Timetable.'
                : 'Activate the term calendar first before opening Timetable.';
            $timetableRequiredKey = 'calendar';
            $timetableRequiredNumber = 1;
            $timetableRequiredLabel = '1. Calendar';
            $timetableRequiredUrl = $calendarUrl;
        } elseif (! $classesDone) {
            $timetableLockedReason = 'Finish confirming all student sections, classes, and weekly meeting requirements before opening Timetable.';
            $timetableRequiredKey = 'classes';
            $timetableRequiredNumber = 2;
            $timetableRequiredLabel = '2. Sections & classes';
            $timetableRequiredUrl = $classesUrl;
        } else {
            $roomsBlockedOnly = $effectiveMissingQualifications === 0
                && (! $hasRooms || in_array('rooms_unavailable', $resourceBlockerCodes, true) || in_array('rooms_unsuitable', $resourceBlockerCodes, true));

            $timetableLockedReason = match (true) {
                $effectiveMissingQualifications > 0 => 'Make sure every offered subject has an active qualified teacher before opening Timetable.',
                $roomsBlockedOnly => 'Make sure active rooms match the required room types and capacities before opening Timetable.',
                $resourceBlockerCodes !== [] => 'Resolve the remaining faculty availability and room readiness requirements before opening Timetable.',
                default => 'Complete Faculty & rooms readiness checks before opening Timetable.',
            };
            $timetableRequiredKey = 'resources';
            $timetableRequiredNumber = 3;
            $timetableRequiredLabel = '3. Faculty & rooms';
            $timetableRequiredUrl = $roomsBlockedOnly
                ? TermResources::getUrl(['termId' => $term->id, 'resourceView' => 'rooms'])
                : $resourcesUrl;
        }

        $timetableStep = [
            'number' => 4,
            'key' => 'timetable',
            'nav_key' => 'generate',
            'label' => 'Timetable',
            'done' => $timetableDone,
            'unlocked' => $timetableUnlocked,
            'locked' => ! $timetableUnlocked,
            'locked_reason' => $timetableLockedReason,
            'required_step_key' => $timetableRequiredKey,
            'required_step_number' => $timetableRequiredNumber,
            'required_step_label' => $timetableRequiredLabel,
            'required_step_url' => $timetableRequiredUrl,
        ];

        return [
            'lifecycle_mode' => $lifecycleMode,
            'is_live_or_closed' => $isLiveOrClosed,
            'calendar_done' => $calendarDone,
            'classes_done' => $classesDone,
            'resources_done' => $resourcesDone,
            'timetable_done' => $timetableDone,
            'has_confirmed_class' => $hasConfirmedClass,
            'has_only_externally_arranged_classes' => $hasOnlyExternallyArrangedClasses,
            'all_externally_arranged_opened' => $allExternallyArrangedOpened,
            'steps' => [
                'calendar' => [
                    'number' => 1,
                    'key' => 'calendar',
                    'nav_key' => 'overview',
                    'label' => 'Calendar',
                    'done' => $calendarDone,
                    'unlocked' => true,
                    'locked' => false,
                    'locked_reason' => null,
                    'required_step_key' => null,
                    'required_step_number' => null,
                    'required_step_label' => null,
                    'required_step_url' => null,
                ],
                'classes' => $classesStep,
                'resources' => $resourcesStep,
                'timetable' => $timetableStep,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveHasPublishedVersion(Term $term, ?array $preloaded): bool
    {
        if ($preloaded !== null && array_key_exists('currentVersion', $preloaded)) {
            return $preloaded['currentVersion'] instanceof PublishedTimetableVersion;
        }

        if ($preloaded !== null && array_key_exists('hasPublishedVersion', $preloaded)) {
            return (bool) $preloaded['hasPublishedVersion'];
        }

        if ($term->relationLoaded('timetableVersions')) {
            return $term->timetableVersions->contains('state', PublishedTimetableVersion::StatePublished);
        }

        return PublishedTimetableVersion::query()
            ->where('term_id', $term->id)
            ->where('state', PublishedTimetableVersion::StatePublished)
            ->exists();
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveActivePackage(Term $term, ?array $preloaded): ?TermCalendarPackage
    {
        if ($preloaded !== null && array_key_exists('activePackage', $preloaded)) {
            return $preloaded['activePackage'] instanceof TermCalendarPackage
                ? $preloaded['activePackage']
                : null;
        }

        return TermCalendarPackage::query()
            ->where('term_id', $term->id)
            ->where('state', TermCalendarPackage::StateActive)
            ->first();
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveHasDraftCalendar(Term $term, ?TermCalendarPackage $activePackage, ?array $preloaded): bool
    {
        if ($preloaded !== null && array_key_exists('draftPackages', $preloaded)) {
            $draftPackages = $preloaded['draftPackages'];
            if ($draftPackages instanceof Collection) {
                return $draftPackages->isNotEmpty();
            }

            return is_array($draftPackages) && $draftPackages !== [];
        }

        return TermCalendarPackage::query()
            ->where('term_id', $term->id)
            ->where('state', TermCalendarPackage::StateDraft)
            ->when(
                $activePackage instanceof TermCalendarPackage,
                fn ($query) => $query->where('version', '>', $activePackage->version),
            )
            ->exists();
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveCohortCount(Term $term, ?array $preloaded): int
    {
        if ($preloaded !== null && array_key_exists('cohorts', $preloaded)) {
            $cohorts = $preloaded['cohorts'];

            return $cohorts instanceof Collection ? $cohorts->count() : (is_array($cohorts) ? count($cohorts) : (int) $cohorts);
        }

        return TermCohort::query()->where('term_id', $term->id)->count();
    }

    public static function missingQualificationsCount(Term $term, bool $isLiveMode = false): int
    {
        return self::resolveMissingQualificationsCount($term, $isLiveMode, null);
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     * @return array{
     *   recorded: int,
     *   confirmed: int,
     *   context_confirmed: int,
     *   recurring_confirmed: int,
     *   externally_arranged_confirmed: int,
     *   externally_arranged_open: int,
     *   recurring_missing_demands: int
     * }
     */
    private static function resolveClassBreakdown(Term $term, ?TermCalendarPackage $activePackage, ?array $preloaded): array
    {
        $sourceClasses = null;
        $contextIds = null;

        if ($preloaded !== null && array_key_exists('sourceClasses', $preloaded) && $preloaded['sourceClasses'] instanceof Collection) {
            /** @var Collection<int, Section> $sourceClasses */
            $sourceClasses = $preloaded['sourceClasses'];
            if ($sourceClasses instanceof EloquentCollection) {
                $sourceClasses->loadMissing([
                    'termOffering.curriculumEntry.courseSpecification:id,course_id,scheduling_treatment',
                    'courseRevision:id,course_id,scheduling_treatment',
                    'deliveryGroups.schedulingDemands:id,section_delivery_group_id,validation_state',
                ]);
            }

            if (array_key_exists('contextClasses', $preloaded) && $preloaded['contextClasses'] instanceof Collection) {
                $contextIds = $preloaded['contextClasses']->whereNotNull('confirmed_at')->pluck('id')->flip()->all();
            }
        } else {
            $sourceClasses = Section::query()
                ->whereHas('termOffering', fn ($query) => $query
                    ->where('term_id', $term->id)
                    ->where('state', '!=', TermOffering::StateCancelled))
                ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
                ->with([
                    'termOffering.curriculumEntry.courseSpecification:id,course_id,scheduling_treatment',
                    'courseRevision:id,course_id,scheduling_treatment',
                    'deliveryGroups.schedulingDemands:id,section_delivery_group_id,validation_state',
                ])
                ->get(['id', 'term_offering_id', 'term_calendar_package_id', 'course_specification_id', 'confirmed_at', 'state']);
        }

        $recordedCount = $sourceClasses->count();
        if ($recordedCount === 0) {
            return [
                'recorded' => 0,
                'confirmed' => 0,
                'context_confirmed' => 0,
                'recurring_confirmed' => 0,
                'externally_arranged_confirmed' => 0,
                'externally_arranged_open' => 0,
                'recurring_missing_demands' => 0,
            ];
        }

        $compatiblePackageIds = $activePackage instanceof TermCalendarPackage
            ? $activePackage->compatibleCoreSourceIds()
            : [];

        $confirmedCount = 0;
        $contextConfirmedCount = 0;
        $recurringConfirmedCount = 0;
        $externallyArrangedConfirmedCount = 0;
        $externallyArrangedOpenCount = 0;
        $recurringMissingDemandsCount = 0;

        foreach ($sourceClasses as $section) {
            if ($section->confirmed_at === null || $section->termOffering?->state === TermOffering::StateCancelled) {
                continue;
            }

            $confirmedCount++;

            if ($contextIds !== null) {
                if (isset($contextIds[$section->id])) {
                    $contextConfirmedCount++;
                }
            } elseif ($compatiblePackageIds !== [] && in_array((int) $section->term_calendar_package_id, $compatiblePackageIds, true)) {
                $contextConfirmedCount++;
            }

            if ($section->isExternallyArranged()) {
                $externallyArrangedConfirmedCount++;
                if ($section->state === Section::StateOpen && $section->termOffering?->state === TermOffering::StateScheduled) {
                    $externallyArrangedOpenCount++;
                }

                continue;
            }

            $recurringConfirmedCount++;
            $sectionDemands = $section->deliveryGroups
                ->whereNotIn('state', [SectionDeliveryGroup::StateClosed, SectionDeliveryGroup::StateCancelled])
                ->flatMap(fn (SectionDeliveryGroup $group) => $group->schedulingDemands);

            if ($sectionDemands->isEmpty()) {
                $recurringMissingDemandsCount++;
            }
        }

        return [
            'recorded' => $recordedCount,
            'confirmed' => $confirmedCount,
            'context_confirmed' => $contextConfirmedCount,
            'recurring_confirmed' => $recurringConfirmedCount,
            'externally_arranged_confirmed' => $externallyArrangedConfirmedCount,
            'externally_arranged_open' => $externallyArrangedOpenCount,
            'recurring_missing_demands' => $recurringMissingDemandsCount,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveDemandsCount(Term $term, ?array $preloaded): int
    {
        if ($preloaded !== null && array_key_exists('demands', $preloaded)) {
            $demands = $preloaded['demands'];

            return $demands instanceof Collection ? $demands->count() : (is_array($demands) ? count($demands) : (int) $demands);
        }

        return SchedulingDemand::query()
            ->whereHas('termOffering', fn ($query) => $query
                ->where('term_id', $term->id)
                ->where('state', '!=', TermOffering::StateCancelled))
            ->count();
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveHasRooms(?array $preloaded): bool
    {
        if ($preloaded !== null && array_key_exists('rooms', $preloaded)) {
            $rooms = $preloaded['rooms'];
            if ($rooms instanceof Collection) {
                return $rooms->isNotEmpty();
            }

            return is_array($rooms) ? $rooms !== [] : (bool) $rooms;
        }

        return Room::query()->where('is_active', true)->exists();
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveHasOfferings(Term $term, ?array $preloaded): bool
    {
        if ($preloaded !== null && array_key_exists('offerings', $preloaded)) {
            $offerings = $preloaded['offerings'];
            if ($offerings instanceof Collection) {
                return $offerings->isNotEmpty();
            }

            return is_array($offerings) ? $offerings !== [] : (bool) $offerings;
        }

        return TermOffering::query()
            ->where('term_id', $term->id)
            ->where('state', '!=', TermOffering::StateCancelled)
            ->exists();
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveMissingQualificationsCount(Term $term, bool $isLiveMode, ?array $preloaded): int
    {
        if ($preloaded !== null && array_key_exists('missingQualifications', $preloaded)) {
            return max(0, (int) $preloaded['missingQualifications']);
        }

        $offerings = TermOffering::query()
            ->where('term_id', $term->id)
            ->where('state', '!=', TermOffering::StateCancelled)
            ->with([
                'curriculumEntry.courseSpecification:id,course_id,scheduling_treatment',
                'sections:id,term_offering_id,course_specification_id,state,confirmed_at',
                'sections.courseRevision:id,course_id,scheduling_treatment',
            ])
            ->get()
            ->filter(function (TermOffering $offering): bool {
                if ($offering->sections->isEmpty()) {
                    return true;
                }

                return $offering->sections
                    ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
                    ->isNotEmpty();
            })
            ->values();

        if ($offerings->isEmpty()) {
            return 0;
        }

        $hasConfirmedOfferings = false;
        if ($isLiveMode) {
            $confirmedOfferings = $offerings->filter(fn (TermOffering $offering): bool => $offering->sections
                ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed])
                ->whereNotNull('confirmed_at')
                ->isNotEmpty());
            if ($confirmedOfferings->isNotEmpty()) {
                $offerings = $confirmedOfferings;
                $hasConfirmedOfferings = true;
            }
        }

        $courseIds = $offerings
            ->flatMap(function (TermOffering $offering) use ($hasConfirmedOfferings): array {
                $offeringSpecification = $offering->curriculumEntry?->courseSpecification;

                if ($offering->sections->isEmpty()) {
                    return $offeringSpecification !== null ? [$offeringSpecification] : [];
                }

                $activeSections = $offering->sections
                    ->whereNotIn('state', [Section::StateCancelled, Section::StateClosed]);

                if ($hasConfirmedOfferings) {
                    $confirmedSections = $activeSections->whereNotNull('confirmed_at');
                    if ($confirmedSections->isNotEmpty()) {
                        $activeSections = $confirmedSections;
                    }
                }

                return $activeSections
                    ->map(fn (Section $section): ?CourseSpecification => $section->courseRevision ?? $offeringSpecification)
                    ->filter()
                    ->all();
            })
            ->filter(fn (CourseSpecification $specification): bool => $specification->scheduling_treatment !== CourseSpecification::SchedulingExternallyArranged)
            ->map(fn (CourseSpecification $specification): ?int => $specification->course_id)
            ->filter()
            ->unique()
            ->values();

        if ($courseIds->isEmpty()) {
            return 0;
        }

        $qualifiedCourseIds = FacultyQualification::query()
            ->active()
            ->whereIn('course_id', $courseIds)
            ->whereHas('faculty', fn ($query) => $query->where('status', User::StatusActive))
            ->pluck('course_id')
            ->unique();

        return $courseIds->diff($qualifiedCourseIds)->count();
    }

    /**
     * @param  array<string, mixed>|null  $preloaded
     */
    private static function resolveHasRuns(Term $term, ?array $preloaded): bool
    {
        if ($preloaded !== null && array_key_exists('allRuns', $preloaded)) {
            $allRuns = $preloaded['allRuns'];
            if ($allRuns instanceof Collection) {
                return $allRuns->isNotEmpty();
            }

            return is_array($allRuns) ? $allRuns !== [] : (bool) $allRuns;
        }

        return ScheduleGenerationRun::query()
            ->where('term_id', $term->id)
            ->exists();
    }

    /**
     * @param  array<string, mixed>|null  $readiness
     * @return list<string>
     */
    private static function extractResourceBlockerCodes(?array $readiness): array
    {
        if ($readiness === null || empty($readiness['blockers'])) {
            return [];
        }

        return collect($readiness['blockers'])
            ->pluck('code')
            ->filter(fn (mixed $code): bool => is_string($code) && in_array($code, self::RESOURCE_BLOCKER_CODES, true))
            ->values()
            ->all();
    }
}
