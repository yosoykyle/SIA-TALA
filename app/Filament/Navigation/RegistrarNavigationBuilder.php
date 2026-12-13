<?php

namespace App\Filament\Navigation;

use App\Filament\Clusters\TermPlanning\TermPlanningCluster;
use App\Filament\Pages\AssistedAdmissionApplication;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Pages\CompletionAndTor;
use App\Filament\Pages\GradesAndCompletion;
use App\Filament\Pages\RegistrarOverview;
use App\Filament\Pages\SchoolResources;
use App\Filament\Resources\AdmissionApplications\AdmissionApplicationResource;
use App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications;
use App\Filament\Resources\AdmissionApplications\Pages\ViewAdmissionApplication;
use App\Filament\Resources\AdmissionCycles\AdmissionCycleResource;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Queries\Admissions\AdmissionQueueCounts;
use App\Support\NavigationBadgeCounts;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;

class RegistrarNavigationBuilder
{
    public function __construct(private readonly AdminNavigationHelpers $helpers) {}

    /** @param array{termId: ?int, active: string, invalidTerm: bool}|null $termPlanningContext */
    public function build(NavigationBuilder $builder, NavigationBadgeCounts $badgeCounts, ?array $termPlanningContext): NavigationBuilder
    {
        return $builder
            ->items($this->helpers->labeledItems(['Overview' => RegistrarOverview::class]))
            ->group('Learner work', [
                ...$this->admissionsWithQueues($this->helpers->labeledItems(['Admissions' => AdmissionApplicationResource::class]), $badgeCounts),
                ...$this->enrollmentsWithChildren($this->helpers->labeledItems(['Enrollment' => EnrollmentResource::class]), $badgeCounts),
                ...$this->gradesWithChildren($this->helpers->labeledItems(['Grades & Records' => GradesAndCompletion::class]), $badgeCounts),
            ])->group('Academic setup', $this->catalogWithChildren($this->helpers->planningWithChildren($this->helpers->labeledItems([
                'Programs & Curricula' => CatalogCurriculaWorkbench::class,
                'School Resources' => SchoolResources::class,
                'Term Planning' => TermPlanningCluster::class,
                'Admission Cycles' => AdmissionCycleResource::class,
            ]), $termPlanningContext), $badgeCounts));
    }

    /**
     * Attach the 3 Programs & Curricula pillar child items for the Registrar sidebar
     * in exact execution order: Programs -> Subject catalog -> Curricula.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function catalogWithChildren(array $items, NavigationBadgeCounts $badgeCounts): array
    {
        $children = $this->helpers->catalogChildItems(includeBadges: true, badgeCounts: $badgeCounts);

        return array_map(function (NavigationItem $item) use ($children): NavigationItem {
            if ($item->getLabel() !== 'Programs & Curricula') {
                return $item;
            }

            return $this->helpers->expandableItem(
                $item,
                $children,
                fn (): bool => $this->helpers->isInsideCatalogCurricula(),
            );
        }, $items);
    }

    /**
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function gradesWithChildren(array $items, NavigationBadgeCounts $badgeCounts): array
    {
        if (! GradesAndCompletion::canAccess()) {
            return $items;
        }

        $request = \Filament\Support\original_request();
        $isEnrollmentDirectory = $request->routeIs('filament.admin.resources.student-profiles.index')
            && $request->query('viewTab') === 'directory';
        $inside = $request->routeIs(GradesAndCompletion::getRouteName(), CompletionAndTor::getRouteName())
            || ($request->routeIs('filament.admin.resources.grade-rosters.*', 'filament.admin.resources.student-lifecycle-changes.*', 'filament.admin.resources.transcript-requests.*', 'filament.admin.resources.student-profiles.*')
                && ! $isEnrollmentDirectory);

        $isOverview = $request->routeIs(GradesAndCompletion::getRouteName())
            && ! array_key_exists((string) $request->query('viewTab', 'overview'), GradesAndCompletion::tabs());

        $selected = match (true) {
            ! $inside || $isOverview => null,
            $request->routeIs('filament.admin.resources.student-profiles.*') => 'academic-progress',
            $request->routeIs('filament.admin.resources.student-lifecycle-changes.*') => 'lifecycle',
            $request->routeIs(CompletionAndTor::getRouteName(), 'filament.admin.resources.transcript-requests.*') => 'completion-tor',
            default => (string) $request->query('viewTab', 'grade-review'),
        };

        if ($selected !== null && ! array_key_exists($selected, GradesAndCompletion::tabs())) {
            $selected = 'grade-review';
        }

        $areas = GradesAndCompletion::workAreas();
        $badgeKeys = [
            'grade-review' => 'grade_review',
            'inc-corrections' => 'inc_corrections',
            'completion-tor' => 'completion_tor',
        ];
        $children = collect(GradesAndCompletion::tabs())->map(function (string $label, string $key) use ($areas, $selected, $badgeCounts, $badgeKeys): NavigationItem {
            $child = NavigationItem::make($label)
                ->icon($areas[$key]['icon'])
                ->url(GradesAndCompletion::getUrl(['viewTab' => $key]))
                ->isActiveWhen(fn (): bool => $selected === $key);

            if (isset($badgeKeys[$key])) {
                $metric = $badgeKeys[$key];
                $child->badge(
                    fn (): ?string => ($count = $badgeCounts->registrarGrades()[$metric]) > 0 ? (string) $count : null,
                    'warning',
                );
            } elseif ($key === 'academic-progress') {
                $child->badge(
                    fn (): ?string => StudentProfileResource::getNavigationBadge(),
                    'warning',
                );
            }

            return $child;
        })->values()->all();

        return array_map(
            fn (NavigationItem $item): NavigationItem => $this->helpers->expandableItem(
                $item
                    ->badge(fn (): ?string => ($count = $badgeCounts->registrarGrades()['total']) > 0 ? (string) $count : null, 'warning')
                    ->badgeTooltip(fn (): ?string => $badgeCounts->registrarGradesTooltip()),
                $children,
                fn (): bool => $inside,
            ),
            $items,
        );
    }

    /**
     * Attach the Registrar Students & Enrollment queue and record sub-options using the shared
     * expand-on-active sidebar pattern so clicking Students & Enrollment or visiting any
     * enrollment sub-view immediately reveals its sub-options and highlights the active queue.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function enrollmentsWithChildren(array $items, NavigationBadgeCounts $badgeCounts): array
    {
        if ($items === [] || ! EnrollmentResource::canAccess()) {
            return $items;
        }

        $request = \Filament\Support\original_request();
        $isDirectoryProfiles = $request->routeIs('filament.admin.resources.student-profiles.index')
            && $request->query('viewTab') === 'directory';
        $inside = $request->routeIs('filament.admin.resources.enrollments.*') || $isDirectoryProfiles;

        $queues = [
            'ready_applicants' => ['Ready applicants', Heroicon::OutlinedUserPlus, null],
            'ready_to_prepare' => ['Prepare subjects', Heroicon::OutlinedClipboardDocumentList, 'prepare'],
            'placement_shortages' => ['Issues & exceptions', Heroicon::OutlinedExclamationTriangle, 'issues'],
            'all_cases' => ['All enrollments', Heroicon::OutlinedFolderOpen, null],
        ];

        $selected = match (true) {
            ! $inside || $isDirectoryProfiles => null,
            $request->routeIs('filament.admin.resources.enrollments.index') => (string) $request->query('tab', 'overview'),
            $request->routeIs('filament.admin.resources.enrollments.view') => (string) $request->query('queue', ''),
            default => null,
        };

        if ($selected === 'ready_to_finalize') {
            $selected = 'placement_shortages';
        } elseif (in_array($selected, ['waiting_for_learner', 'finance_pending', 'adjustments_drops', 'official_history'], true)) {
            $selected = 'all_cases';
        }

        if ($selected !== null && ! array_key_exists($selected, $queues)) {
            $selected = null;
        }

        $children = collect($queues)->map(function (array $area, string $key) use ($selected, $badgeCounts): NavigationItem {
            $child = NavigationItem::make($area[0])
                ->icon($area[1])
                ->url(EnrollmentResource::getUrl('index', ['tab' => $key]))
                ->isActiveWhen(fn (): bool => $selected === $key);

            if ($area[2] !== null) {
                $metric = $area[2];
                $child->badge(
                    function () use ($badgeCounts, $metric): ?string {
                        $counts = $badgeCounts->registrarEnrollment();
                        $count = $metric === 'issues'
                            ? ($counts['issues'] + $counts['ready'])
                            : (int) ($counts[$metric] ?? 0);

                        return $count > 0 ? (string) $count : null;
                    },
                    'warning',
                );
            }

            return $child;
        })->values()->all();

        return array_map(
            fn (NavigationItem $item): NavigationItem => $this->helpers->expandableItem(
                $item
                    ->badge(fn (): ?string => ($count = $badgeCounts->registrarEnrollment()['total']) > 0 ? (string) $count : null, 'warning')
                    ->badgeTooltip(fn (): ?string => $badgeCounts->registrarEnrollmentTooltip()),
                $children,
                fn (): bool => $inside,
            ),
            $items,
        );
    }

    /**
     * Admissions shows the Registrar-action count and, while inside Admissions, one sub-item per working queue (#61 F101).
     * Expired and Closed applications stay reachable from the Admissions page and the queue tabs, not the sidebar.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function admissionsWithQueues(array $items, NavigationBadgeCounts $badgeCounts): array
    {
        if ($items === [] || ! AdmissionApplicationResource::canAccess()) {
            return $items;
        }

        $request = \Filament\Support\original_request();
        $inside = $request->routeIs(
            ListAdmissionApplications::getRouteName(),
            ViewAdmissionApplication::getRouteName(),
            'filament.admin.admissions',
            'filament.admin.admissions.*',
            AssistedAdmissionApplication::getRouteName(),
        );
        $onList = $request->routeIs(ListAdmissionApplications::getRouteName());
        $onView = $request->routeIs(ViewAdmissionApplication::getRouteName());
        $requestedQueue = $request->query('queue');
        $selectedQueue = match (true) {
            $onList => (string) ($request->query('tab') ?? AdmissionQueueCounts::NeedsReview),
            $onView => is_string($requestedQueue) && array_key_exists($requestedQueue, AdmissionQueueCounts::labels()) ? $requestedQueue : null,
            default => null,
        };

        $children = [
            NavigationItem::make('Needs review')
                ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                ->url(ListAdmissionApplications::getUrl(['tab' => AdmissionQueueCounts::NeedsReview]))
                ->isActiveWhen(fn (): bool => $selectedQueue === AdmissionQueueCounts::NeedsReview)
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->admissions()[AdmissionQueueCounts::NeedsReview]) > 0 ? (string) $count : null,
                    'warning',
                ),
            NavigationItem::make('Waiting for applicant')
                ->icon(Heroicon::OutlinedClock)
                ->url(ListAdmissionApplications::getUrl(['tab' => AdmissionQueueCounts::WaitingForApplicant]))
                ->isActiveWhen(fn (): bool => $selectedQueue === AdmissionQueueCounts::WaitingForApplicant)
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->admissions()[AdmissionQueueCounts::WaitingForApplicant]) > 0 ? (string) $count : null,
                    'gray',
                ),
            NavigationItem::make('Registrar clearance')
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->url(ListAdmissionApplications::getUrl(['tab' => AdmissionQueueCounts::RegistrarClearance]))
                ->isActiveWhen(fn (): bool => $selectedQueue === AdmissionQueueCounts::RegistrarClearance)
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->admissions()[AdmissionQueueCounts::RegistrarClearance]) > 0 ? (string) $count : null,
                    'warning',
                ),
            NavigationItem::make('Ready for enrollment')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->url(ListAdmissionApplications::getUrl(['tab' => AdmissionQueueCounts::ReadyForEnrollment]))
                ->isActiveWhen(fn (): bool => $selectedQueue === AdmissionQueueCounts::ReadyForEnrollment)
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->admissions()[AdmissionQueueCounts::ReadyForEnrollment]) > 0 ? (string) $count : null,
                    'success',
                ),
            NavigationItem::make('Closed & expired')
                ->icon(Heroicon::OutlinedArchiveBox)
                ->url(ListAdmissionApplications::getUrl(['tab' => AdmissionQueueCounts::ClosedArchive]))
                ->isActiveWhen(fn (): bool => in_array($selectedQueue, [
                    AdmissionQueueCounts::ClosedArchive,
                    AdmissionQueueCounts::Expired,
                    AdmissionQueueCounts::Closed,
                ], true)),
        ];

        return array_map(
            fn (NavigationItem $item): NavigationItem => $this->helpers->expandableItem(
                $item
                    ->url(ListAdmissionApplications::getUrl(['tab' => AdmissionQueueCounts::NeedsReview]))
                    ->badge(fn (): ?string => ($count = $badgeCounts->admissions()['action']) > 0 ? (string) $count : null, 'warning'),
                $children,
                fn (): bool => $inside,
            ),
            $items,
        );
    }
}
