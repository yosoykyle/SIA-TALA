<?php

namespace App\Filament\Resources\SchedulingDemands\Pages;

use App\Filament\Resources\SchedulingDemands\SchedulingDemandResource;
use App\Support\HasTermPlanningContext;
use Filament\Resources\Pages\ViewRecord;

class ViewSchedulingDemand extends ViewRecord
{
    use HasTermPlanningContext {
        getPageClasses as protected getTermPlanningPageClasses;
    }

    protected static string $resource = SchedulingDemandResource::class;

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [...$this->getTermPlanningPageClasses(), 'tala-planning-source-detail'];
    }

    public function getBreadcrumb(): string
    {
        if (! $this->isAcademicHeadPlanningReader()) {
            return parent::getBreadcrumb();
        }

        $classCode = $this->getRecord()->sectionDeliveryGroup?->section?->code;

        return filled($classCode) ? $classCode.' · Weekly meeting requirement' : 'Weekly meeting requirement';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
