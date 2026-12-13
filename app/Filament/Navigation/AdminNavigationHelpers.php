<?php

namespace App\Filament\Navigation;

use App\Filament\Clusters\TermPlanning\TermPlanningCluster;
use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Pages\TermCalendar;
use App\Filament\Pages\TermClasses;
use App\Filament\Pages\TermOverview;
use App\Filament\Pages\TermPlanningWorkbench;
use App\Filament\Pages\TermResources;
use App\Filament\Pages\TermTimetable;
use App\Filament\Resources\Courses\CourseResource;
use App\Filament\Resources\CurriculumVersions\CurriculumVersionResource;
use App\Filament\Resources\Programs\ProgramResource;
use App\Filament\Resources\Sections\Pages\CreateSection;
use App\Filament\Resources\Sections\Pages\EditSection;
use App\Filament\Resources\Sections\Pages\ListSections;
use App\Filament\Resources\Sections\Pages\ViewSection;
use App\Filament\Resources\Terms\Pages\CreateTerm;
use App\Filament\Resources\Terms\Pages\EditTerm;
use App\Filament\Resources\Terms\Pages\ListTerms;
use App\Filament\Resources\Terms\Pages\ViewTerm;
use App\Models\Section;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use App\Support\NavigationBadgeCounts;
use Closure;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Arrayable;

class AdminNavigationHelpers
{
    /**
     * Apply the shared expand-on-active sidebar pattern to any parent navigation item
     * that owns sub-options. Filament natively expands `childItems()` whenever the parent
     * or any child item is active, and keeps them collapsed otherwise.
     *
     * @param  list<NavigationItem>|Arrayable<int, NavigationItem>  $children
     */
    public function expandableItem(
        NavigationItem $item,
        array|Arrayable $children,
        ?Closure $isActiveWhen = null,
    ): NavigationItem {
        if ($isActiveWhen !== null) {
            $item->isActiveWhen($isActiveWhen);
        }

        if ($children instanceof Arrayable || $children !== []) {
            $item->childItems($children);
        }

        return $item;
    }

    /**
     * @param  array<string, class-string>  $components
     * @return list<NavigationItem>
     */
    public function labeledItems(array $components): array
    {
        return collect($components)->flatMap(function (string $component, string $label): array {
            if (! $component::canAccess()) {
                return [];
            }

            return collect($component::getNavigationItems())
                ->map(fn (NavigationItem $item): NavigationItem => $item->label($label))
                ->all();
        })->values()->all();
    }

    public function isInsideCatalogCurricula(): bool
    {
        $request = \Filament\Support\original_request();

        return $request->routeIs(CatalogCurriculaWorkbench::getRouteName())
            || $this->isInsideCatalogPillar();
    }

    public function isInsideCatalogPillar(): bool
    {
        $request = \Filament\Support\original_request();

        return $request->routeIs(
            'filament.admin.resources.programs.*',
            'filament.admin.resources.courses.*',
            'filament.admin.resources.curriculum-versions.*',
        );
    }

    /** @return list<NavigationItem> */
    public function catalogChildItems(bool $includeBadges, ?int $oversightTermId = null, ?NavigationBadgeCounts $badgeCounts = null): array
    {
        $request = \Filament\Support\original_request();
        $query = $oversightTermId !== null ? ['oversightTermId' => $oversightTermId] : [];
        $resolvedBadgeCounts = $includeBadges ? ($badgeCounts ?? app(NavigationBadgeCounts::class)) : null;

        $programsItem = NavigationItem::make('Programs')
            ->icon(Heroicon::OutlinedAcademicCap)
            ->url(ProgramResource::getUrl('index', $query))
            ->isActiveWhen(fn (): bool => $request->routeIs('filament.admin.resources.programs.*'));

        $coursesItem = NavigationItem::make('Subject catalog')
            ->icon(Heroicon::OutlinedBookOpen)
            ->url(CourseResource::getUrl('index', $query))
            ->isActiveWhen(fn (): bool => $request->routeIs('filament.admin.resources.courses.*'));

        if ($resolvedBadgeCounts instanceof NavigationBadgeCounts) {
            $coursesItem->badge(
                fn (): ?string => ($count = $resolvedBadgeCounts->catalogSidebarBadges()['courses_with_drafts']) > 0 ? (string) $count : null,
                'info',
            );
        }

        $curriculaItem = NavigationItem::make('Curricula')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->url(CurriculumVersionResource::getUrl('index', $query))
            ->isActiveWhen(fn (): bool => $request->routeIs('filament.admin.resources.curriculum-versions.*'));

        if ($resolvedBadgeCounts instanceof NavigationBadgeCounts) {
            $curriculaItem->badge(
                fn (): ?string => ($count = $resolvedBadgeCounts->catalogSidebarBadges()['curricula_pending']) > 0 ? (string) $count : null,
                'info',
            );
        }

        return [
            $programsItem,
            $coursesItem,
            $curriculaItem,
        ];
    }

    /**
     * @param  list<NavigationItem>  $items
     * @param  array{termId: ?int, active: string, invalidTerm?: bool}|null  $context
     * @return list<NavigationItem>
     */
    public function planningWithChildren(array $items, ?array $context): array
    {
        return array_map(function (NavigationItem $item) use ($context): NavigationItem {
            if (! in_array($item->getLabel(), ['Term Planning', 'Academic Oversight'], true)) {
                return $item;
            }

            if ($context === null) {
                return $item->getLabel() === 'Term Planning'
                    ? $item->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(
                        'filament.admin.term-planning',
                        'filament.admin.term-planning.*',
                        'filament.admin.resources.academic-years.*',
                    ))
                    : $item;
            }

            $resolvedTermId = $context['termId'];

            if ($item->getLabel() === 'Academic Oversight' && $resolvedTermId !== null) {
                $item->url(AcademicApprovals::getUrl(['termId' => $resolvedTermId]));
            } elseif ($item->getLabel() === 'Term Planning') {
                $item->url(TermOverview::getUrl());
            }

            $children = $resolvedTermId !== null
                ? $this->focusedTermPlanningNavigation(['termId' => $resolvedTermId, 'active' => $context['active']])
                : [];

            return $this->expandableItem(
                $item,
                $children,
                fn (): bool => true,
            );
        }, $items);
    }

    /** @return array{termId: ?int, active: string, invalidTerm: bool}|null */
    public function focusedTermPlanningContext(): ?array
    {
        $request = \Filament\Support\original_request();
        $routeName = $request->route()?->getName();
        $component = app('livewire')->current();
        $termIdResolvedFromComponent = false;

        $planningPages = [TermOverview::class, TermCalendar::class, TermClasses::class, TermResources::class, TermTimetable::class];
        $isPlanningPage = collect($planningPages)->contains(fn (string $page): bool => $routeName === $page::getRouteName());

        $termSourcePages = [ListTerms::class, CreateTerm::class, ViewTerm::class, EditTerm::class];
        $sectionSourcePages = [ListSections::class, CreateSection::class, ViewSection::class, EditSection::class];
        $isTermSource = collect($termSourcePages)->contains(fn (string $page): bool => $routeName === $page::getRouteName());
        $isSectionSource = collect($sectionSourcePages)->contains(fn (string $page): bool => $routeName === $page::getRouteName());
        $isPlanningSource = is_string($routeName) && str_starts_with($routeName, 'filament.admin.term-planning.resources.');

        if ($component instanceof TermPlanningWorkbench) {
            $isPlanningPage = true;
        } elseif ($component instanceof ViewTerm || $component instanceof EditTerm || $component instanceof ListTerms || $component instanceof CreateTerm) {
            $isTermSource = true;
        } elseif ($component instanceof ListSections || $component instanceof CreateSection || $component instanceof ViewSection || $component instanceof EditSection) {
            $isSectionSource = true;
        }

        if (! $isPlanningPage && ! $isTermSource && ! $isSectionSource && ! $isPlanningSource) {
            return null;
        }

        $termId = null;
        $invalidTerm = false;
        if ($component instanceof TermPlanningWorkbench) {
            $termId = $component->termId;
            $termIdResolvedFromComponent = $termId !== null;
        } elseif ($component instanceof ViewTerm || $component instanceof EditTerm) {
            $termId = (int) $component->getRecord()->getKey();
            $termIdResolvedFromComponent = true;
        } elseif ($component instanceof ViewSection || $component instanceof EditSection) {
            $sectionRecord = $component->getRecord();
            $termId = $sectionRecord instanceof Section ? (int) $sectionRecord->getAttribute('term_id') : null;
            $termIdResolvedFromComponent = true;
        } elseif ($component instanceof ListSections || $component instanceof CreateSection) {
            $termId = $component->termId;
            $termIdResolvedFromComponent = $termId !== null;
        } else {
            $requestedTermId = $request->integer('termId');
            $termId = $requestedTermId > 0 ? $requestedTermId : null;
            if ($termId === null && $request->filled('termId')) {
                $invalidTerm = true;
            }
            if ($termId === null && ($routeName === ViewTerm::getRouteName() || $routeName === EditTerm::getRouteName())) {
                $recordId = $request->route('record');
                $termId = is_numeric($recordId) && (int) $recordId > 0 ? (int) $recordId : null;
            }
        }

        if (! $termIdResolvedFromComponent && $termId !== null && ! Term::query()->whereKey($termId)->exists()) {
            $termId = null;
            $invalidTerm = true;
        }

        if ($termId === null && ! $invalidTerm && $isPlanningPage) {
            $termId = $this->resolveDefaultPlanningTermId();
        }

        $active = match (true) {
            $isSectionSource || str_contains((string) $routeName, '.resources.term-offerings.') || str_contains((string) $routeName, '.resources.scheduling-demands.') => 'classes',
            str_contains((string) $routeName, '.resources.faculty-qualifications.'), str_contains((string) $routeName, '.resources.faculty-term-load-overrides.'), str_contains((string) $routeName, '.resources.rooms.') => 'resources',
            str_contains((string) $routeName, '.resources.calendar-events.') => in_array($request->query('resourceView'), ['faculty', 'rooms', 'unavailable'], true) ? 'resources' : 'overview',
            str_contains((string) $routeName, '.resources.schedule-generation-runs.') => 'generate',
            $routeName === TermCalendar::getRouteName() => 'overview',
            $routeName === TermClasses::getRouteName() => 'classes',
            $routeName === TermResources::getRouteName() => 'resources',
            $routeName === TermTimetable::getRouteName() => 'generate',
            default => match ($request->query('viewTab')) {
                'overview' => 'overview',
                'classes' => 'classes',
                'resources' => 'resources',
                'generate', 'published' => 'generate',
                default => 'plan',
            },
        };

        return ['termId' => $termId, 'active' => $active, 'invalidTerm' => $invalidTerm];
    }

    /**
     * @param  array{termId: ?int, active: string}  $context
     * @return list<NavigationItem>
     */
    public function focusedTermPlanningNavigation(array $context): array
    {
        return TermPlanningCluster::workspaceNavigation($context['termId'], $context['active']);
    }

    private function resolveDefaultPlanningTermId(): ?int
    {
        $activeCalendarTermIds = TermCalendarPackage::query()
            ->where('state', TermCalendarPackage::StateActive)
            ->whereHas('term', fn ($query) => $query->where('state', '!=', Term::StateClosed))
            ->distinct()
            ->pluck('term_id');

        if ($activeCalendarTermIds->count() === 1) {
            return (int) $activeCalendarTermIds->sole();
        }

        $activeId = Term::query()
            ->where('state', Term::StateActive)
            ->latest('starts_on')
            ->value('id');

        if ($activeId !== null) {
            return (int) $activeId;
        }

        $draftId = Term::query()
            ->where('state', Term::StateDraft)
            ->latest('starts_on')
            ->value('id');

        if ($draftId !== null) {
            return (int) $draftId;
        }

        $latestId = Term::query()->latest('starts_on')->value('id');

        return $latestId !== null ? (int) $latestId : null;
    }
}
