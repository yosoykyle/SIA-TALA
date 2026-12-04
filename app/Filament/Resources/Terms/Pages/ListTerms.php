<?php

namespace App\Filament\Resources\Terms\Pages;

use App\Filament\Pages\TermOverview;
use App\Filament\Resources\Terms\TermResource;
use App\Support\ReturnsToTermPlanning;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Facades\FilamentView;

class ListTerms extends ListRecords
{
    use ReturnsToTermPlanning {
        getPageClasses as protected getTermPlanningPageClasses;
    }

    protected static string $resource = TermResource::class;

    public function mount(): void
    {
        parent::mount();

        $url = TermOverview::getUrl();
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [...$this->getTermPlanningPageClasses(), 'tala-terms-list'];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add Term')->icon('heroicon-o-plus'),
        ];
    }
}
