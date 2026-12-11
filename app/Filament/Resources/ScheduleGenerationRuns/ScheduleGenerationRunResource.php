<?php

namespace App\Filament\Resources\ScheduleGenerationRuns;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Clusters\TermPlanning\TermPlanningCluster;
use App\Filament\Resources\ScheduleGenerationRuns\Pages\ListScheduleGenerationRuns;
use App\Filament\Resources\ScheduleGenerationRuns\Pages\ViewScheduleGenerationRun;
use App\Filament\Resources\ScheduleGenerationRuns\RelationManagers\CandidateRowsRelationManager;
use App\Filament\Resources\ScheduleGenerationRuns\RelationManagers\RevisionEventsRelationManager;
use App\Filament\Resources\ScheduleGenerationRuns\Schemas\ScheduleGenerationRunInfolist;
use App\Filament\Resources\ScheduleGenerationRuns\Tables\ScheduleGenerationRunsTable;
use App\Models\ScheduleGenerationRun;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class ScheduleGenerationRunResource extends Resource
{
    protected static ?string $cluster = TermPlanningCluster::class;

    protected static ?string $model = ScheduleGenerationRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static string|UnitEnum|null $navigationGroup = 'Registrar';

    protected static ?string $navigationLabel = 'Generated Timetables';

    protected static ?int $navigationSort = 30;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        $user = auth()->user();

        if ($user instanceof User && app(WorkspaceContextResolver::class)->isAcademicHeadWorkspace($user)) {
            return 'Academic Head';
        }

        return 'Registrar';
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return ScheduleGenerationRunInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ScheduleGenerationRunsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            CandidateRowsRelationManager::class,
            RevisionEventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListScheduleGenerationRuns::route('/'),
            'view' => ViewScheduleGenerationRun::route('/{record}'),
        ];
    }
}
