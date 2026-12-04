<?php

namespace App\Filament\Resources\Programs\Pages;

use App\Filament\Concerns\HasAcademicOversightReturn;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Resources\Programs\ProgramResource;
use Filament\Resources\Pages\ListRecords;

class ListPrograms extends ListRecords
{
    use HasAcademicOversightReturn;

    protected static string $resource = ProgramResource::class;

    public function getTitle(): string
    {
        return 'Programs';
    }

    public function getSubheading(): string
    {
        if ($this->isAcademicHeadReader()) {
            return 'Read-only oversight view · Select a program to view its study plans.';
        }

        return 'Select a program to prepare its study plans.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            ...($this->isAcademicHeadReader() ? $this->academicOversightBreadcrumb() : []),
            CatalogCurriculaWorkbench::getUrl($this->oversightQueryParameters()) => 'Programs & Curricula',
            'Programs',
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
