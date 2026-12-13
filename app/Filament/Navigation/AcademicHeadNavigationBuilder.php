<?php

namespace App\Filament\Navigation;

use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\SchoolResources;
use App\Models\Term;
use App\Models\TermCalendarPackage;
use Filament\Navigation\NavigationItem;

class AcademicHeadNavigationBuilder
{
    public function __construct(private readonly AdminNavigationHelpers $helpers) {}

    /**
     * @param  array{termId: ?int, active: string, invalidTerm: bool}|null  $termPlanningContext
     * @return list<NavigationItem>
     */
    public function build(?array $termPlanningContext): array
    {
        $items = $this->helpers->labeledItems([
            'Academic Oversight' => AcademicApprovals::class,
            'School Resources' => SchoolResources::class,
        ]);

        if ($termPlanningContext !== null) {
            return $this->helpers->planningWithChildren($items, $termPlanningContext);
        }

        if ($this->helpers->isInsideCatalogCurricula()) {
            return $this->catalogNavigation($items);
        }

        $oversightTermId = $this->resolveOversightTermId();

        if ($oversightTermId === null) {
            return $items;
        }

        $children = $this->helpers->focusedTermPlanningNavigation([
            'termId' => $oversightTermId,
            'active' => 'none',
        ]);

        return array_map(function (NavigationItem $item) use ($children, $oversightTermId): NavigationItem {
            if ($item->getLabel() !== 'Academic Oversight') {
                return $item;
            }

            $item->url(AcademicApprovals::getUrl(['termId' => $oversightTermId]));

            return $this->helpers->expandableItem(
                $item,
                $children,
                fn (): bool => \Filament\Support\original_request()->routeIs(AcademicApprovals::getRouteName()),
            );
        }, $items);
    }

    /**
     * When Academic Head drills into Programs & Curricula, keep Academic Oversight active
     * and expand the 3 badge-free read-only sub-items while inside any of the 3 child resource routes.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function catalogNavigation(array $items): array
    {
        if (! $this->helpers->isInsideCatalogCurricula()) {
            return $items;
        }

        $oversightTermId = $this->resolveOversightTermId();
        $children = $this->helpers->isInsideCatalogPillar()
            ? $this->helpers->catalogChildItems(includeBadges: false, oversightTermId: $oversightTermId)
            : [];

        return array_map(function (NavigationItem $item) use ($children, $oversightTermId): NavigationItem {
            if ($item->getLabel() !== 'Academic Oversight') {
                return $item;
            }

            if ($oversightTermId !== null) {
                $item->url(AcademicApprovals::getUrl(['termId' => $oversightTermId]));
            }

            return $this->helpers->expandableItem(
                $item,
                $children,
                fn (): bool => true,
            );
        }, $items);
    }

    private function resolveOversightTermId(): ?int
    {
        $component = app('livewire')->current();

        if ($component instanceof AcademicApprovals
            && is_int($component->termId)
            && $component->termId > 0) {
            return $component->termId;
        }

        if (is_object($component)
            && property_exists($component, 'oversightTermId')
            && is_int($component->oversightTermId)
            && $component->oversightTermId > 0) {
            return $component->oversightTermId;
        }

        $request = \Filament\Support\original_request();
        $attributeTermId = $request->attributes->get('tala.selected_term_id');

        if (is_int($attributeTermId) && $attributeTermId > 0) {
            return $attributeTermId;
        }

        $requested = $request->integer('oversightTermId') ?: $request->integer('termId');

        if ($requested > 0 && Term::query()->whereKey($requested)->exists()) {
            return $requested;
        }

        if ($request->routeIs(AcademicApprovals::getRouteName())) {
            $activeCalendarTermIds = TermCalendarPackage::query()
                ->where('state', TermCalendarPackage::StateActive)
                ->whereHas('term', fn ($query) => $query->where('state', '!=', Term::StateClosed))
                ->distinct()
                ->pluck('term_id');

            if ($activeCalendarTermIds->count() === 1) {
                return (int) $activeCalendarTermIds->sole();
            }
        }

        return null;
    }
}
