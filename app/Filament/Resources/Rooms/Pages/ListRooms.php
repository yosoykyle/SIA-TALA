<?php

namespace App\Filament\Resources\Rooms\Pages;

use App\Filament\Pages\SchoolResources;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\Rooms\RoomResource;
use App\Models\User;
use App\Support\HasTermPlanningContext;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListRooms extends ListRecords
{
    use HasTermPlanningContext {
        getPageClasses as protected getTermPlanningPageClasses;
    }

    protected static string $resource = RoomResource::class;

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [...$this->getTermPlanningPageClasses(), 'tala-rooms-list'];
    }

    public function getSubheading(): string
    {
        return 'Room records apply across Terms. Canonical campus room management lives in School Resources.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openSchoolResources')
                ->label('Open School Resources')
                ->icon(Heroicon::OutlinedSquares2x2)
                ->color('gray')
                ->url(fn (): string => SchoolResources::getUrl(array_filter([
                    'tab' => 'rooms',
                    'termId' => $this->termId,
                ], fn (mixed $value): bool => $value !== null)))
                ->visible(fn (): bool => SchoolResources::canAccess()),
            CreateAction::make()->label('Add room')->icon('heroicon-o-plus')->authorize('create'),
            Action::make('weeklyUnavailableTimes')
                ->label('Weekly unavailable times')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->url(fn (): string => CalendarEventResource::getUrl('index', [
                    ...($this->termId !== null ? ['termId' => $this->termId] : []),
                    'resourceView' => 'rooms',
                ]))
                ->visible(fn (): bool => CalendarEventResource::canViewAny()
                    && (auth()->user()?->hasRole(User::StaffRoleRegistrar) ?? false)),
        ];
    }
}
