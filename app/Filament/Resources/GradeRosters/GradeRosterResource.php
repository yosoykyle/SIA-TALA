<?php

namespace App\Filament\Resources\GradeRosters;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Filament\Resources\GradeRosters\Pages\ListGradeRosters;
use App\Filament\Resources\GradeRosters\Pages\ViewGradeRoster;
use App\Filament\Resources\GradeRosters\RelationManagers\RowsRelationManager;
use App\Filament\Resources\GradeRosters\Schemas\GradeRosterInfolist;
use App\Filament\Resources\GradeRosters\Tables\GradeRostersTable;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\GradeRoster;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class GradeRosterResource extends Resource
{
    protected static ?string $model = GradeRoster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Grade Rosters';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        $user = auth()->user();

        return $user instanceof User && app(WorkspaceContextResolver::class)->isAcademicHeadWorkspace($user)
            ? 'Academic Head'
            : 'Registrar';
    }

    public static function table(Table $table): Table
    {
        return GradeRostersTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return GradeRosterInfolist::configure($schema);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user?->hasRole(User::StaffRoleFaculty)
            && ! $user->hasAnyRole([User::StaffRoleRegistrar, User::StaffRoleAcademicHead])) {
            $query->whereIn('section_id', ClassOfferingTeachingAssignment::query()
                ->select('section_id')
                ->where('faculty_user_id', $user->id)
                ->where('state', ClassOfferingTeachingAssignment::StateActive));
        }

        return $query;
    }

    /**
     * Faculty without a Registrar or Academic Head workspace use Class list & grades instead.
     */
    public static function isFacultyOnlyActor(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->hasRole(User::StaffRoleFaculty)) {
            return false;
        }

        if (! $user->hasAnyRole([User::StaffRoleRegistrar, User::StaffRoleAcademicHead])) {
            return true;
        }

        return app(WorkspaceContextResolver::class)->selected($user) === User::StaffRoleFaculty;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return auth()->user()?->hasAnyRole([User::StaffRoleRegistrar, User::StaffRoleAcademicHead]) ?? false;
    }

    public static function getRelations(): array
    {
        return [
            RowsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGradeRosters::route('/'),
            'view' => ViewGradeRoster::route('/{record}'),
        ];
    }
}
