<?php

namespace App\Filament\Resources\CurriculumVersions\Pages;

use App\Filament\Concerns\HasAcademicOversightReturn;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Resources\CurriculumVersions\CurriculumVersionResource;
use Filament\Resources\Pages\ListRecords;

class ListCurriculumVersions extends ListRecords
{
    use HasAcademicOversightReturn;

    protected static string $resource = CurriculumVersionResource::class;

    public function getTitle(): string
    {
        return 'Curricula';
    }

    public function getSubheading(): string
    {
        if ($this->isAcademicHeadReader()) {
            return 'Read-only oversight view · Study plans grouped by program and student intake.';
        }

        return 'Study plans grouped by program and student intake.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            ...($this->isAcademicHeadReader() ? $this->academicOversightBreadcrumb() : []),
            CatalogCurriculaWorkbench::getUrl($this->oversightQueryParameters()) => 'Programs & Curricula',
            'Curricula',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->returnToOversightAction('Academic Oversight')
                ->visible(fn (): bool => $this->isAcademicHeadReader()),
        ];
    }
}
