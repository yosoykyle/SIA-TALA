<?php

namespace App\Filament\Resources\CampusPhotos;

use App\Filament\Clusters\PublicContent;
use App\Filament\Resources\CampusPhotos\Pages\ListCampusPhotos;
use App\Filament\Resources\CampusPhotos\Schemas\CampusPhotoForm;
use App\Filament\Resources\CampusPhotos\Tables\CampusPhotosTable;
use App\Models\CampusPhoto;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class CampusPhotoResource extends Resource
{
    protected static ?string $model = CampusPhoto::class;

    protected static ?string $cluster = PublicContent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static ?string $navigationLabel = 'Campus photos';

    protected static ?string $modelLabel = 'Campus photo';

    protected static ?string $pluralModelLabel = 'Campus photos';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return CampusPhotoForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CampusPhotosTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListCampusPhotos::route('/')];
    }
}
