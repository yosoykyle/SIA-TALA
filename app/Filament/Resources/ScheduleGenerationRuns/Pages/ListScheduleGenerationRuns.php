<?php

namespace App\Filament\Resources\ScheduleGenerationRuns\Pages;

use App\Filament\Pages\TermTimetable;
use App\Filament\Resources\ScheduleGenerationRuns\ScheduleGenerationRunResource;
use App\Models\ScheduleGenerationRun;
use App\Support\HasTermPlanningContext;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListScheduleGenerationRuns extends ListRecords
{
    use HasTermPlanningContext {
        getPageClasses as protected getTermPlanningPageClasses;
    }

    protected static string $resource = ScheduleGenerationRunResource::class;

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [...$this->getTermPlanningPageClasses(), 'tala-planning-source-list'];
    }

    public function getTitle(): string
    {
        return 'Timetable generation history';
    }

    public function getSubheading(): string
    {
        return $this->termPlanningContextDescription().'Review every generation request and open its assignments, validation evidence, solution quality, and publication controls.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openTimetable')->label('Open timetable')->icon(Heroicon::OutlinedCalendarDays)->color('gray')
                ->visible(fn (): bool => ! (auth()->user()?->can('create', ScheduleGenerationRun::class) ?? false))
                ->url(fn (): string => TermTimetable::getUrl(['termId' => $this->termId])),
            Action::make('dispatchSolverRun')
                ->label('Open timetable')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('create', ScheduleGenerationRun::class) ?? false)
                ->url(fn (): string => TermTimetable::getUrl(['termId' => $this->termId])),
        ];
    }
}
