<?php

namespace App\Filament\Resources\CurriculumVersions\Pages;

use App\Filament\Concerns\HasAcademicOversightReturn;
use App\Filament\Pages\AcademicApprovals;
use App\Filament\Pages\CatalogCurriculaWorkbench;
use App\Filament\Resources\CurriculumVersions\CurriculumVersionResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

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
        $oversightParameters = array_filter([
            'termId' => $this->oversightTermId,
        ], fn (mixed $value): bool => $value !== null);

        return [
            Action::make('returnToOversight')
                ->label('Return to Academic Oversight')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(AcademicApprovals::getUrl($oversightParameters))
                ->visible(fn (): bool => auth()->user()?->hasRole(User::StaffRoleAcademicHead) ?? false),
        ];
    }
}
